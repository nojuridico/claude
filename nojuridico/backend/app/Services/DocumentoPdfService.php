<?php

namespace App\Services;

use App\Models\Documento;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Resolve um Documento (PDF puro, DOCX uploadado ou modelo HTML) para bytes PDF.
 * Tenta iLovePDF primeiro; cai pra DomPDF (HTML) e LibreOffice (DOCX) como fallback.
 *
 * Compartilhado entre ZapSign, ClickSign e DocuSign — todos os provedores de assinatura
 * precisam dos documentos em PDF para envio confiavel.
 */
class DocumentoPdfService
{
    /**
     * Devolve os bytes de um Documento JA EM PDF, convertendo se necessario.
     * Retorna null se nao foi possivel obter um PDF.
     */
    public function obterPdfBytes(Documento $doc): ?string
    {
        $iLove = new ILovePdfService();

        // 1) Modelo manual com conteudo_html — iLovePDF htmlpdf, fallback DomPDF
        if (!empty($doc->conteudo_html)) {
            $html = '<!DOCTYPE html><html lang="pt-BR"><head><meta charset="UTF-8"><style>'
                . 'body{font-family: DejaVu Sans, Arial, sans-serif; font-size: 12pt; line-height: 1.5; color: #000;}'
                . 'h1,h2,h3,h4{margin: 0.6em 0 0.3em; font-weight: bold;}'
                . 'p{margin: 0 0 0.6em;} table{border-collapse: collapse; width: 100%;} td,th{border:1px solid #999; padding:6px;}'
                . 'ul,ol{margin: 0 0 0.6em 1.2em;}'
                . '</style></head><body>' . $doc->conteudo_html . '</body></html>';

            if ($iLove->isConfigured()) {
                $pdf = $iLove->convertHtmlToPdf($html);
                if ($pdf) return $pdf;
                Log::warning('DocumentoPdf: iLovePDF falhou em HTML->PDF, caindo no DomPDF', ['doc' => $doc->id]);
            }
            try {
                return \Barryvdh\DomPDF\Facade\Pdf::loadHTML($html)->setPaper('A4', 'portrait')->output();
            } catch (\Throwable $e) {
                Log::error('DocumentoPdf: erro ao renderizar HTML em PDF', ['doc' => $doc->id, 'error' => $e->getMessage()]);
                return null;
            }
        }

        // 2) Arquivo fisico
        if (!$doc->arquivo_path) return null;

        try {
            $bytes = Storage::disk('public')->get($doc->arquivo_path);
        } catch (\Throwable $e) {
            Log::error('DocumentoPdf: erro ao ler arquivo', ['doc' => $doc->id, 'error' => $e->getMessage()]);
            return null;
        }
        if (!$bytes) return null;

        // PDF: ja eh PDF, retorna direto
        if (substr($bytes, 0, 5) === '%PDF-') return $bytes;

        // DOCX/DOC: tenta OnlyOffice > iLovePDF > LibreOffice
        $ext = strtolower((string) $doc->tipo_arquivo);
        $ehDocx = substr($bytes, 0, 2) === 'PK' || in_array($ext, ['doc', 'docx'], true);
        if ($ehDocx) {
            $absPath = Storage::disk('public')->path($doc->arquivo_path);

            // 1) OnlyOffice (mesma qualidade do editor)
            try {
                $converter = new PdfConverterService();
                $pdfRel = $converter->convertWordToPdfViaOnlyOffice($doc->arquivo_path);
                if ($pdfRel) return Storage::disk('public')->get($pdfRel);
            } catch (\Throwable $e) {
                Log::warning('DocumentoPdf: OnlyOffice falhou, tentando fallback', ['doc' => $doc->id, 'error' => $e->getMessage()]);
            }

            // 2) iLovePDF
            if ($iLove->isConfigured()) {
                $pdf = $iLove->convertDocxToPdf($absPath);
                if ($pdf) return $pdf;
                Log::warning('DocumentoPdf: iLovePDF falhou em DOCX->PDF, tentando LibreOffice', ['doc' => $doc->id]);
            }

            // 3) LibreOffice
            try {
                $converter = new PdfConverterService();
                $pdfRel = $converter->convertWordToPdf($doc->arquivo_path);
                if (!$pdfRel) return null;
                return Storage::disk('public')->get($pdfRel);
            } catch (\Throwable $e) {
                Log::error('DocumentoPdf: erro ao converter DOCX em PDF', ['doc' => $doc->id, 'error' => $e->getMessage()]);
                return null;
            }
        }

        return null;
    }

    /**
     * Sugere uma mensagem clara de erro para o usuario quando obterPdfBytes() falha.
     */
    public function dicaErroConversao(Documento $doc): string
    {
        if (!empty($doc->conteudo_html)) {
            return 'Falha ao renderizar o modelo em PDF.';
        }
        $ext = strtolower((string) $doc->tipo_arquivo);
        if ($ext === 'docx' || $ext === 'doc') {
            return 'Falha ao converter DOCX em PDF. Configure ILOVEPDF_PUBLIC_KEY/ILOVEPDF_SECRET_KEY no .env ou instale LibreOffice no servidor.';
        }
        return 'Faca upload do PDF ou DOCX antes de enviar para assinatura.';
    }
}
