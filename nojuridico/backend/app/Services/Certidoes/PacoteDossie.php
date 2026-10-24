<?php

namespace App\Services\Certidoes;

use Illuminate\Support\Facades\Storage;
use setasign\Fpdi\Fpdi;

/**
 * O "Baixar dossiê" da spec de certidoes v3 (T2): UM PDF so, com o relatorio
 * na frente e as certidoes VIGENTES anexadas depois, na ordem do catalogo
 * (esfera, depois `ordem` do tipo) -- via FPDI.
 *
 * Uma certidao que o FPDI nao consiga importar (ex.: PDF com filtro de
 * compressao que o parser nao suporta) NAO derruba o pacote inteiro: no
 * lugar dela entra uma pagina de aviso, e o resto continua.
 */
class PacoteDossie
{
    /**
     * @param  array<string, mixed>  $dossie  o retorno de `DossieService::dossie()`
     * @param  string  $relatorioPdfBytes  o PDF do relatorio (`RelatorioDossie::gerarPdf()`), ja gerado
     * @return string  o PDF final, em bytes
     */
    public function gerar(array $dossie, string $relatorioPdfBytes): string
    {
        $pdf = new Fpdi();
        $pdf->SetAutoPageBreak(false);
        $pdf->SetMargins(0, 0, 0);

        $tmpRelatorio = tempnam(sys_get_temp_dir(), 'dossie_relatorio_');
        file_put_contents($tmpRelatorio, $relatorioPdfBytes);

        try {
            $this->importarPdf($pdf, $tmpRelatorio);
        } finally {
            @unlink($tmpRelatorio);
        }

        foreach ($this->certidoesEmOrdem($dossie) as $item) {
            $this->anexarCertidao($pdf, $item);
        }

        return $pdf->Output('S');
    }

    /** @return array<int, array<string, mixed>> os itens de `esferas[].itens`, na ordem em que ja vem do DossieService (esfera, ordem do tipo). */
    private function certidoesEmOrdem(array $dossie): array
    {
        $itens = [];
        foreach ($dossie['esferas'] as $bloco) {
            foreach ($bloco['itens'] as $item) {
                $itens[] = $item;
            }
        }

        return $itens;
    }

    private function anexarCertidao(Fpdi $pdf, array $item): void
    {
        $certidao = $item['certidao'] ?? null;
        $nomeTipo = $item['tipo']['nome'] ?? 'Certidão';

        if ($certidao === null || empty($certidao['anexo'])) {
            return; // vigente sem arquivo -- nada a anexar, nao e uma falha.
        }

        $path = $this->pathFisico($certidao['anexo']);

        if ($path === null) {
            $this->anexarAviso($pdf, $nomeTipo, 'o arquivo não foi encontrado no servidor');
            return;
        }

        $extensao = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        if (in_array($extensao, ['jpg', 'jpeg', 'png'], true)) {
            try {
                $this->anexarImagem($pdf, $path, $extensao);
            } catch (\Throwable $e) {
                $this->anexarAviso($pdf, $nomeTipo, 'não foi possível anexar este arquivo, baixe separadamente');
            }
            return;
        }

        try {
            $this->importarPdf($pdf, $path);
        } catch (\Throwable $e) {
            $this->anexarAviso($pdf, $nomeTipo, 'não foi possível anexar este arquivo, baixe separadamente');
        }
    }

    /** Importa TODAS as paginas de um PDF existente, uma AddPage por pagina, no tamanho original. */
    private function importarPdf(Fpdi $pdf, string $path): void
    {
        $totalPaginas = $pdf->setSourceFile($path);

        for ($pagina = 1; $pagina <= $totalPaginas; $pagina++) {
            $tplId = $pdf->importPage($pagina);
            $tamanho = $pdf->getTemplateSize($tplId);

            $orientacao = $tamanho['width'] > $tamanho['height'] ? 'L' : 'P';
            $pdf->AddPage($orientacao, [$tamanho['width'], $tamanho['height']]);
            $pdf->useTemplate($tplId);
        }
    }

    /** Uma imagem (jpg/png) vira UMA pagina A4, centralizada e proporcional. */
    private function anexarImagem(Fpdi $pdf, string $path, string $extensao): void
    {
        $info = @getimagesize($path);
        if ($info === false) {
            throw new \RuntimeException('Não foi possível ler as dimensões da imagem.');
        }

        [$larguraPx, $alturaPx] = $info;
        $razao = $alturaPx > 0 ? $larguraPx / $alturaPx : 1;

        $larguraMaxMm = 190.0;
        $alturaMaxMm = 277.0;

        $largura = $larguraMaxMm;
        $altura = $razao > 0 ? $largura / $razao : $alturaMaxMm;

        if ($altura > $alturaMaxMm) {
            $altura = $alturaMaxMm;
            $largura = $altura * $razao;
        }

        $pdf->AddPage('P', 'A4');
        $x = (210 - $largura) / 2;
        $y = (297 - $altura) / 2;

        $formato = $extensao === 'jpg' ? 'JPEG' : strtoupper($extensao);
        $pdf->Image($path, $x, $y, $largura, $altura, $formato);
    }

    /** A pagina de aviso que substitui uma certidao que nao pode ser anexada. */
    private function anexarAviso(Fpdi $pdf, string $nomeTipo, string $motivo): void
    {
        $pdf->AddPage('P', 'A4');
        $pdf->SetFont('Helvetica', 'B', 14);
        $pdf->SetXY(20, 30);
        $pdf->Cell(0, 10, $this->paraLatin1("Não foi possível anexar: {$nomeTipo}"));

        $pdf->SetFont('Helvetica', '', 11);
        $pdf->SetXY(20, 45);
        $pdf->MultiCell(170, 7, $this->paraLatin1(
            ucfirst($motivo) . '. Baixe esta certidão separadamente pelo sistema.'
        ));
    }

    /** FPDF (fonte core) so entende Latin-1 -- cp1252/ISO-8859-1 cobre acentuacao do portugues. */
    private function paraLatin1(string $texto): string
    {
        $convertido = @iconv('UTF-8', 'ISO-8859-1//TRANSLIT', $texto);

        return $convertido !== false ? $convertido : $texto;
    }

    /** O path fisico (disco `public`) a partir da URL guardada em `anexo` -- mesma logica de `CertidaoController::pathRelativoDoAnexo`, sem travessia de diretorio. */
    private function pathFisico(?string $anexoUrl): ?string
    {
        if (!$anexoUrl) {
            return null;
        }

        $posicao = strpos($anexoUrl, 'storage/');
        if ($posicao === false) {
            return null;
        }

        $relativo = ltrim(substr($anexoUrl, $posicao + strlen('storage/')), '/');
        if ($relativo === '') {
            return null;
        }

        $segmentos = explode('/', $relativo);
        if (in_array('..', $segmentos, true) || in_array('.', $segmentos, true)) {
            return null;
        }

        if (!Storage::disk('public')->exists($relativo)) {
            return null;
        }

        return Storage::disk('public')->path($relativo);
    }
}
