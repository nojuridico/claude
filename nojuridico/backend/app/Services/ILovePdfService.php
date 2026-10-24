<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;

/**
 * Wrapper para a API do iLovePDF — usado para conversao DOCX -> PDF e merge de PDFs.
 *
 * Configuracao via .env:
 *   ILOVEPDF_PUBLIC_KEY=project_public_xxx
 *   ILOVEPDF_SECRET_KEY=secret_key_xxx
 *
 * Se as chaves nao estiverem configuradas, isConfigured() devolve false e os
 * chamadores devem usar o fallback local (LibreOffice + FPDI).
 */
class ILovePdfService
{
    protected ?string $publicKey;
    protected ?string $secretKey;

    public function __construct()
    {
        $this->publicKey = env('ILOVEPDF_PUBLIC_KEY') ?: null;
        $this->secretKey = env('ILOVEPDF_SECRET_KEY') ?: null;
    }

    public function isConfigured(): bool
    {
        return !empty($this->publicKey) && !empty($this->secretKey);
    }

    /**
     * Converte um DOCX (bytes ou caminho absoluto) em PDF.
     * Devolve os bytes do PDF ou null em caso de falha.
     */
    public function convertDocxToPdf(string $absolutePath): ?string
    {
        if (!$this->isConfigured()) return null;
        if (!file_exists($absolutePath)) return null;

        try {
            $task = new \Ilovepdf\OfficepdfTask($this->publicKey, $this->secretKey);
            $task->addFile($absolutePath);
            $task->execute();
            return $task->blob();
        } catch (\Throwable $e) {
            Log::error('iLovePDF: erro ao converter DOCX em PDF', [
                'error' => $e->getMessage(),
                'arquivo' => basename($absolutePath),
            ]);
            return null;
        }
    }

    /**
     * Renderiza HTML em PDF usando o tool htmlpdf do iLovePDF.
     * Devolve os bytes do PDF ou null em caso de falha.
     */
    public function convertHtmlToPdf(string $html): ?string
    {
        if (!$this->isConfigured()) return null;

        $tmp = null;
        try {
            $tmp = tempnam(sys_get_temp_dir(), 'ilove_html_') . '.html';
            file_put_contents($tmp, $html);

            $task = new \Ilovepdf\HtmlpdfTask($this->publicKey, $this->secretKey);
            $task->setPageSize('A4');
            $task->setPageOrientation('portrait');
            $task->addFile($tmp);
            $task->execute();
            return $task->blob();
        } catch (\Throwable $e) {
            Log::error('iLovePDF: erro ao converter HTML em PDF', ['error' => $e->getMessage()]);
            return null;
        } finally {
            if ($tmp && file_exists($tmp)) @unlink($tmp);
        }
    }

    /**
     * Mescla varios PDFs em 1 unico.
     *
     * @param string[] $absolutePaths Caminhos absolutos dos PDFs a serem mesclados (na ordem desejada)
     * @return string|null Bytes do PDF resultante, ou null em caso de falha
     */
    public function mergePdfs(array $absolutePaths): ?string
    {
        if (!$this->isConfigured()) return null;
        if (count($absolutePaths) < 2) return null;

        try {
            $ilovepdf = new \Ilovepdf\Ilovepdf($this->publicKey, $this->secretKey);
            $task = $ilovepdf->newTask('merge');
            foreach ($absolutePaths as $path) {
                if (!file_exists($path)) {
                    Log::warning('iLovePDF: arquivo nao encontrado para merge', ['path' => $path]);
                    return null;
                }
                $task->addFile($path);
            }
            $task->execute();
            return $task->blob();
        } catch (\Throwable $e) {
            Log::error('iLovePDF: erro ao mesclar PDFs', [
                'error' => $e->getMessage(),
                'arquivos' => count($absolutePaths),
            ]);
            return null;
        }
    }
}
