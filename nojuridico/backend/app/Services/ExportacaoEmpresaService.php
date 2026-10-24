<?php

namespace App\Services;

use App\Http\Controllers\Empresa\DocumentoController;
use App\Models\Certidao;
use App\Models\Documento;
use App\Models\DocumentoAssinatura;
use App\Models\Modelo;
use App\Models\Pasta;
use App\Models\Procuracao;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use ZipArchive;

/**
 * Exporta todos os dados de uma empresa (dump SQL com apenas os registros
 * dela + arquivos anexados organizados em pastas) num unico ZIP.
 */
class ExportacaoEmpresaService
{
    public function gerarZip(int $empresaId): string
    {
        $tmpDir = storage_path('app/temp/export_empresa_' . $empresaId . '_' . time());
        mkdir($tmpDir, 0755, true);

        $this->gerarDumpSql($empresaId, $tmpDir . '/dados.sql');
        $this->copiarArquivos($empresaId, $tmpDir);

        $zipPath = storage_path('app/temp/empresa_' . $empresaId . '_' . date('Ymd_His') . '.zip');
        $this->compactarDiretorio($tmpDir, $zipPath);

        $this->removerDiretorio($tmpDir);

        return $zipPath;
    }

    /**
     * Gera um dump em SQL (INSERT INTO ...) apenas com as linhas da empresa,
     * em todas as tabelas que possuem coluna empresa_id.
     */
    private function gerarDumpSql(int $empresaId, string $destino): void
    {
        $handle = fopen($destino, 'w');
        fwrite($handle, "-- Exportacao de dados da empresa #{$empresaId}\n");
        fwrite($handle, "-- Gerado em " . now()->toDateTimeString() . "\n\n");
        fwrite($handle, "SET FOREIGN_KEY_CHECKS=0;\n\n");

        foreach ($this->tabelasComEmpresaId() as $tabela) {
            $rows = DB::table($tabela)->where('empresa_id', $empresaId)->get();
            if ($rows->isEmpty()) {
                continue;
            }

            fwrite($handle, "-- Tabela: {$tabela} ({$rows->count()} registro(s))\n");

            foreach ($rows as $row) {
                $dados = (array) $row;
                $colunas = array_keys($dados);
                $valores = array_map([$this, 'formatarValorSql'], array_values($dados));

                $sql = sprintf(
                    "INSERT INTO `%s` (`%s`) VALUES (%s);\n",
                    $tabela,
                    implode('`, `', $colunas),
                    implode(', ', $valores)
                );
                fwrite($handle, $sql);
            }
            fwrite($handle, "\n");
        }

        fwrite($handle, "SET FOREIGN_KEY_CHECKS=1;\n");
        fclose($handle);
    }

    private function formatarValorSql($valor): string
    {
        if ($valor === null) {
            return 'NULL';
        }
        if (is_int($valor) || is_float($valor) || (is_string($valor) && is_numeric($valor) && !preg_match('/^0[0-9]/', $valor))) {
            return (string) $valor;
        }
        return DB::getPdo()->quote((string) $valor);
    }

    /**
     * Todas as tabelas do banco que tem uma coluna empresa_id (descoberta
     * dinamica via information_schema — nao precisa manter lista manual).
     */
    private function tabelasComEmpresaId(): array
    {
        $dbName = DB::getDatabaseName();

        return DB::table('information_schema.columns')
            ->select(DB::raw('table_name as table_name'))
            ->where('table_schema', $dbName)
            ->where('column_name', 'empresa_id')
            ->orderBy('table_name')
            ->pluck('table_name')
            ->all();
    }

    private function copiarArquivos(int $empresaId, string $tmpDir): void
    {
        $this->copiarDocumentos($empresaId, $tmpDir . '/documentos');
        $this->copiarComPastaFixa(
            Modelo::where('empresa_id', $empresaId)->get(),
            'arquivo_docx',
            'nome',
            $tmpDir . '/modelos'
        );
        $this->copiarComPastaFixa(
            Certidao::where('empresa_id', $empresaId)->get(),
            'anexo',
            'nome',
            $tmpDir . '/certidoes',
            true
        );
        $this->copiarComPastaFixa(
            Procuracao::where('empresa_id', $empresaId)->get(),
            'anexo',
            'codigo_controle',
            $tmpDir . '/procuracoes',
            true
        );
    }

    /**
     * Documentos sao organizados respeitando a arvore de pastas da empresa.
     */
    private function copiarDocumentos(int $empresaId, string $destinoBase): void
    {
        $documentos = Documento::where('empresa_id', $empresaId)->with(['pasta', 'assinaturaAtual', 'assinatura'])->get();
        if ($documentos->isEmpty()) {
            return;
        }

        $caminhoPastaCache = [];
        $documentoController = new DocumentoController();

        foreach ($documentos as $documento) {
            $pastaId = $documento->pasta_id;
            if (!isset($caminhoPastaCache[$pastaId ?? 'raiz'])) {
                $caminhoPastaCache[$pastaId ?? 'raiz'] = $pastaId
                    ? $this->caminhoCompletoPasta($pastaId)
                    : 'Sem pasta';
            }

            $destDir = $destinoBase . '/' . $caminhoPastaCache[$pastaId ?? 'raiz'];
            if (!is_dir($destDir)) {
                mkdir($destDir, 0755, true);
            }

            if ($documento->arquivo_path) {
                $fullPath = Storage::disk('public')->path($documento->arquivo_path);
                if (file_exists($fullPath)) {
                    $extensao = pathinfo($documento->arquivo_path, PATHINFO_EXTENSION) ?: ($documento->tipo_arquivo ?: 'bin');
                    $nomeArquivo = $this->sanitizarNome($documento->titulo) . '_' . $documento->id . '.' . $extensao;
                    copy($fullPath, $destDir . '/' . $nomeArquivo);
                }
            }

            $this->copiarPdfAssinadoSeExistir($documentoController, $documento, $empresaId, $destDir);
        }
    }

    /**
     * O PDF assinado nao fica salvo localmente — e' buscado ao vivo na API
     * do provedor (ClickSign/ZapSign/DocuSign). Por isso a exportacao
     * precisa baixar ele na hora, separado do arquivo original.
     */
    private function copiarPdfAssinadoSeExistir(DocumentoController $documentoController, Documento $documento, int $empresaId, string $destDir): void
    {
        $resolvido = $documentoController->resolverAssinaturaAtual($documento);
        if (!$resolvido) {
            return;
        }

        /** @var DocumentoAssinatura $assinatura */
        [$assinatura, $providerId, $envelopeId, $documentId] = $resolvido;
        if ($assinatura->status !== DocumentoAssinatura::STATUS_ASSINADO) {
            return;
        }

        try {
            $resultado = $documentoController->obterPdfAssinado($empresaId, $providerId, $envelopeId, $documentId);
            if ($resultado['status'] !== 200) {
                Log::warning('Exportacao: nao foi possivel obter PDF assinado', ['documento_id' => $documento->id, 'motivo' => $resultado['mensagem'] ?? null]);
                return;
            }

            $bytes = null;
            if (isset($resultado['bytes'])) {
                $bytes = $resultado['bytes'];
            } elseif (isset($resultado['url'])) {
                $resp = Http::timeout(60)->get($resultado['url']);
                if ($resp->ok()) {
                    $bytes = $resp->body();
                }
            }

            if (!$bytes) {
                return;
            }

            $nomeArquivo = $this->sanitizarNome($documento->titulo) . '_' . $documento->id . '-assinado.pdf';
            file_put_contents($destDir . '/' . $nomeArquivo, $bytes);
        } catch (\Throwable $e) {
            Log::warning('Exportacao: erro ao baixar PDF assinado', ['documento_id' => $documento->id, 'erro' => $e->getMessage()]);
        }
    }

    /**
     * Monta o caminho relativo completo de uma pasta subindo a arvore
     * (pasta_pai_id), ex: "Contratos/Fornecedores".
     */
    private function caminhoCompletoPasta(int $pastaId): string
    {
        $partes = [];
        $atual = Pasta::find($pastaId);
        $seguranca = 0;

        while ($atual && $seguranca < 20) {
            array_unshift($partes, $this->sanitizarNome($atual->nome));
            $atual = $atual->pasta_pai_id ? Pasta::find($atual->pasta_pai_id) : null;
            $seguranca++;
        }

        return $partes ? implode('/', $partes) : 'Sem pasta';
    }

    /**
     * Copia arquivos de modelos/certidoes/procuracoes — todos numa unica
     * pasta (sem hierarquia), pois nao tem conceito de "pasta" pra eles.
     *
     * @param \Illuminate\Support\Collection $registros
     */
    private function copiarComPastaFixa($registros, string $campoArquivo, string $campoNome, string $destDir, bool $anexoEhUrl = false): void
    {
        if ($registros->isEmpty()) {
            return;
        }
        if (!is_dir($destDir)) {
            mkdir($destDir, 0755, true);
        }

        foreach ($registros as $registro) {
            $valor = $registro->{$campoArquivo};
            if (!$valor) {
                continue;
            }

            $pathRelativo = $anexoEhUrl ? str_replace(asset('storage/'), '', $valor) : $valor;
            $fullPath = Storage::disk('public')->path($pathRelativo);
            if (!file_exists($fullPath)) {
                continue;
            }

            $extensao = pathinfo($pathRelativo, PATHINFO_EXTENSION) ?: 'bin';
            $nomeArquivo = $this->sanitizarNome((string) ($registro->{$campoNome} ?? 'arquivo')) . '_' . $registro->id . '.' . $extensao;

            copy($fullPath, $destDir . '/' . $nomeArquivo);
        }
    }

    private function sanitizarNome(string $nome): string
    {
        $nome = preg_replace('/[\/\\\\:\*\?"<>\|]/', '-', $nome) ?? $nome;
        $nome = trim($nome);
        return mb_substr($nome, 0, 100) ?: 'sem-nome';
    }

    private function compactarDiretorio(string $dir, string $zipPath): void
    {
        $zip = new ZipArchive();
        $zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \RecursiveDirectoryIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if ($file->isDir()) {
                continue;
            }
            $localName = substr($file->getPathname(), strlen($dir) + 1);
            $zip->addFile($file->getPathname(), $localName);
        }

        $zip->close();
    }

    private function removerDiretorio(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($dir);
    }
}
