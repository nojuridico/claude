<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Le o conteudo de uma minuta como HTML, venha ela de conteudo_html ou de um
 * .docx no disco.
 *
 * Existe porque "pre-visualizar" precisa funcionar nos dois tipos de modelo. O
 * conteudo_html so e preenchido quando o modelo e do tipo 'html'; nos modelos
 * .docx ele fica nulo de proposito, e quem so lia esse campo mostrava a tela de
 * "pre-visualizacao indisponivel" justamente nas minutas curadas da biblioteca,
 * que sao .docx.
 */
class DocxHtmlService
{
    /**
     * HTML do corpo da minuta, ou string vazia quando nao ha o que mostrar.
     *
     * @param string|null $tipoTemplate 'html' ou 'docx'
     * @param string|null $conteudoHtml Conteudo salvo, usado quando o tipo e 'html'
     * @param string|null $arquivoDocx  Path relativo no disco 'public'
     */
    public static function conteudo(?string $tipoTemplate, ?string $conteudoHtml, ?string $arquivoDocx): string
    {
        if ($tipoTemplate === 'html') {
            return $conteudoHtml ?: '';
        }

        // Um modelo pode ter sido salvo como 'docx' e ainda carregar o HTML de
        // quando era 'html' — se o arquivo sumiu, esse resto ainda serve.
        $doArquivo = self::doArquivo($arquivoDocx);

        return $doArquivo !== '' ? $doArquivo : ($conteudoHtml ?: '');
    }

    /**
     * Converte o .docx salvo em HTML via PhpWord. Devolve string vazia quando o
     * arquivo nao existe ou a conversao falha — pre-visualizacao e acessorio, e
     * derrubar a tela por causa dela seria pior que nao mostrar nada.
     */
    public static function doArquivo(?string $arquivoDocx): string
    {
        if (!$arquivoDocx) {
            return '';
        }

        try {
            $fullPath = Storage::disk('public')->path($arquivoDocx);
            if (!is_file($fullPath)) {
                return '';
            }

            $phpWord = \PhpOffice\PhpWord\IOFactory::load($fullPath);
            $htmlWriter = \PhpOffice\PhpWord\IOFactory::createWriter($phpWord, 'HTML');
            ob_start();
            $htmlWriter->save('php://output');
            $htmlCompleto = ob_get_clean() ?: '';

            // O writer HTML do PhpWord devolve o documento inteiro (html/head/
            // body) — extrai so o conteudo do body, que e o formato que o resto
            // do sistema (conteudo_html, editor, IA) espera.
            if (preg_match('/<body[^>]*>(.*)<\/body>/is', $htmlCompleto, $m)) {
                return trim($m[1]);
            }

            return '';
        } catch (\Throwable $e) {
            Log::error('Falha ao converter .docx em HTML: ' . $e->getMessage(), ['arquivo' => $arquivoDocx]);

            return '';
        }
    }
}
