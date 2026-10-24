<?php

namespace App\Services\Certidoes;

use App\Models\Empresa;

/**
 * O relatorio PDF do dossie de uma empresa (T2 da spec de certidoes v3) --
 * dompdf, mesmo padrao do `CertidaoController::relatorioPdf` (Blade +
 * `Barryvdh\DomPDF`). So DESENHA: os dados chegam prontos de
 * `DossieService::dossie()`.
 */
class RelatorioDossie
{
    /**
     * @param  array<string, mixed>  $dossie  o retorno de `DossieService::dossie()`
     */
    public function gerarPdf(array $dossie, Empresa $empresa): string
    {
        $geradoEm = now()->format('d/m/Y H:i');

        $html = view('pdf.certidoes.dossie-relatorio', [
            'dossie' => $dossie,
            'empresa' => $empresa,
            'geradoEm' => $geradoEm,
        ])->render();

        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadHTML($html)->setPaper('a4', 'portrait');
        $pdf->render();

        $this->numerarPaginas($pdf, $geradoEm);

        return $pdf->output();
    }

    /**
     * Rodapé "Emitido em <data>" + "Página X de Y" em TODA pagina -- via
     * `Canvas::page_text` (mesmo mecanismo do `<script type="text/php">` da
     * documentacao do dompdf, so que chamado direto em PHP: nao precisa da
     * opcao `isPhpEnabled`, que este app mantem desligada por seguranca).
     * Chamado DEPOIS de `$pdf->render()` -- so nesse ponto o canvas conhece
     * o total de paginas -- e ANTES de `$pdf->output()`.
     */
    private function numerarPaginas(\Barryvdh\DomPDF\PDF $pdf, string $geradoEm): void
    {
        $canvas = $pdf->getCanvas();
        $fonte = $pdf->getDomPDF()->getFontMetrics()->getFont('Helvetica');
        $cor = [0.61, 0.64, 0.69]; // #9ca3af

        $y = $canvas->get_height() - 24;

        $canvas->page_text(30, $y, 'Emitido em ' . $geradoEm, $fonte, 8, $cor);
        $canvas->page_text($canvas->get_width() - 130, $y, 'Página {PAGE_NUM} de {PAGE_COUNT}', $fonte, 8, $cor);
    }

    /** Nome de arquivo sanitizado -- "Dossie - <RAZAO> - <CNPJ> - <data>.pdf". */
    public function nomeArquivo(string $razaoSocial, ?string $documento): string
    {
        $partes = array_filter(['Dossie', $razaoSocial, $documento, now()->format('Y-m-d')]);
        $nome = implode(' - ', $partes);

        $nome = \Illuminate\Support\Str::ascii($nome);
        $nome = preg_replace('/[\\\\\/:*?"<>|]+/', ' ', $nome);
        $nome = trim((string) preg_replace('/\s+/', ' ', $nome));

        return $nome . '.pdf';
    }
}
