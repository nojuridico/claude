<?php

namespace App\Services\Documentos;

use Illuminate\Support\Facades\Log;
use Smalot\PdfParser\Document;
use Smalot\PdfParser\Parser as PdfParser;

/**
 * Extracao LOCAL de texto de DOCX/PDF/HTML -- nao gasta IA, so le o arquivo.
 *
 * Nasceu dentro de `Societario\ContextoSocietarioService` (a extracao que a
 * geracao de minuta usa para ler o "documento-base" da versao vigente) e foi
 * movida para aqui, sem mudar comportamento, para ser a MESMA extracao que
 * `App\Services\Documentos\TextoDocumentoService` usa na Camada 0 da IA que
 * le e busca dentro dos documentos comuns. `ContextoSocietarioService`
 * passou a delegar para esta classe -- os 407 testes de
 * `tests/Feature/Societario` protegem que a delegacao nao mudou nada.
 *
 * A garantia que importa no PDF nao e "texto parece bom", e "o PDF da
 * garantia FORMAL de como decodificar" -- ver `temFonteCidSemToUnicode()`.
 */
class ExtratorDeTexto
{
    /**
     * DOCX pelo PhpWord: converte para HTML e tira as tags preservando
     * fronteira de bloco (paragrafo, celula, quebra de linha) como quebra de
     * linha -- as fronteiras de paragrafo sao onde comeca e termina cada
     * CLAUSULA de um contrato.
     */
    public function textoDeDocx(string $absoluto): ?string
    {
        // O nivel de buffer e guardado ANTES do ob_start: se o writer estourar
        // no meio, o unwind fecha so o que este metodo abriu -- fechar um a
        // mais engoliria a saida de quem chamou.
        $nivel = ob_get_level();

        try {
            $phpWord = \PhpOffice\PhpWord\IOFactory::load($absoluto);
            $writer = \PhpOffice\PhpWord\IOFactory::createWriter($phpWord, 'HTML');
            ob_start();
            $writer->save('php://output');
            $html = ob_get_clean() ?: '';
        } catch (\Throwable $e) {
            while (ob_get_level() > $nivel) {
                ob_end_clean();
            }

            Log::warning('ExtratorDeTexto: falha ao ler DOCX', [
                'arquivo' => basename($absoluto),
                'error' => $e->getMessage(),
            ]);

            return null;
        }

        return $this->textoDeHtml($html);
    }

    /**
     * Tira as tags de um HTML preservando quebra de paragrafo -- usado tanto
     * para o HTML que o PhpWord gera a partir de um DOCX quanto para o
     * `conteudo_html` de um documento editado no editor da casa.
     */
    public function textoDeHtml(string $html): string
    {
        $html = preg_replace('#</t[dh]\s*>#i', ' ', $html) ?? $html;
        $html = preg_replace('#<(?:br\s*/?|/p|/h[1-6]|/tr|/li|/div|/blockquote)\s*>#i', "\n", $html) ?? $html;

        return trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    /**
     * PDF via `smalot/pdfparser`: interpreta o modelo de objetos de verdade
     * (paginas na ordem do `/Pages`, `/Length` dos streams, FlateDecode,
     * fonte Type0/CID via `/ToUnicode`), em vez de vasculhar os bytes crus do
     * arquivo com regex -- o que resolve de origem os casos comuns de PDF
     * gerado por Word, LibreOffice e dompdf, que usam fonte embutida em
     * subconjunto (Type0/CID).
     *
     * **A garantia que importa aqui nao e "texto parece bom", e "o PDF da
     * garantia formal de como decodificar"**: uma fonte Type0/CID SEM
     * `/ToUnicode` nao tem, no proprio arquivo, a informacao necessaria para
     * traduzir os codigos de glifo do subconjunto de volta a caracteres --
     * nem esta biblioteca, nem `pdftotext`, nem qualquer outra ferramenta
     * conseguem fazer isso de forma confiavel nesse caso (o `ToUnicode` E o
     * unico canal formal do PDF para essa traducao). O fallback dessas
     * ferramentas nessa situacao e reinterpretar os bytes crus do codigo do
     * glifo como se fossem outra codificacao qualquer -- o que produz texto
     * com cara de texto e conteudo errado, exatamente o risco que motivou
     * este metodo a existir. Por isso a verificacao explicita em
     * `temFonteCidSemToUnicode()` ANTES de confiar no texto -- ela nao e um
     * filtro estatistico de "parece legivel", e sim uma checagem estrutural:
     * essa fonte tem, ou nao tem, o dado formal para ser decodificada
     * direito. PDF digitalizado sem NENHUMA camada de texto cai em
     * `getText() === ''` e tambem volta null, pelo motivo de sempre.
     *
     * `$comMarcadoresDePagina`: quando true, prefixa o texto de cada pagina
     * com `[[PAGINA n]]` (Camada 0 da IA que le e busca dentro dos
     * documentos -- o societario NUNCA passa true aqui, e por isso continua
     * recebendo exatamente o mesmo texto de sempre).
     */
    public function textoDePdf(string $absoluto, bool $comMarcadoresDePagina = false): ?string
    {
        try {
            // `Parser::parseFile()` emite E_WARNING do PHP (nao excecao) se o
            // arquivo nao existir -- inofensivo aqui porque quem chama ja
            // checou a existencia do arquivo antes de montar este caminho
            // absoluto.
            $documento = (new PdfParser())->parseFile($absoluto);

            if ($this->temFonteCidSemToUnicode($documento)) {
                return null;
            }

            if ($comMarcadoresDePagina) {
                $texto = $this->textoComMarcadoresDePagina($documento);
            } else {
                $texto = $documento->getText();
            }
        } catch (\Throwable $e) {
            Log::warning('ExtratorDeTexto: falha ao ler PDF', [
                'arquivo' => basename($absoluto),
                'error' => $e->getMessage(),
            ]);

            return null;
        }

        $texto = trim((string) $texto);

        return $texto === '' ? null : $texto;
    }

    /** Concatena o texto de cada pagina prefixado por `[[PAGINA n]]`. */
    private function textoComMarcadoresDePagina(Document $documento): string
    {
        $partes = [];

        foreach ($documento->getPages() as $indice => $pagina) {
            $textoPagina = trim((string) $pagina->getText());

            if ($textoPagina === '') {
                continue;
            }

            $partes[] = '[[PÁGINA ' . ($indice + 1) . "]]\n" . $textoPagina;
        }

        return implode("\n\n", $partes);
    }

    /**
     * Quantas paginas o PDF tem -- estrutural, funciona mesmo quando o
     * documento nao tem camada de texto confiavel (PDF digitalizado ou
     * Type0/CID sem `/ToUnicode`), porque `getPages()` nao depende de
     * decodificar glifo nenhum.
     */
    public function paginasDoPdf(string $absoluto): ?int
    {
        try {
            $documento = (new PdfParser())->parseFile($absoluto);

            return count($documento->getPages());
        } catch (\Throwable $e) {
            Log::warning('ExtratorDeTexto: falha ao contar paginas do PDF', [
                'arquivo' => basename($absoluto),
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Verdadeiro quando alguma fonte Type0 (a que carrega fonte CID, com
     * `DescendantFonts` `CIDFontType0`/`CIDFontType2`) do documento nao tem
     * `/ToUnicode` -- ou seja, os codigos de glifo do content stream nao tem,
     * no proprio arquivo, como ser traduzidos de volta a caracteres.
     *
     * So a fonte Type0 (o "wrapper" CID) carrega `/ToUnicode` no PDF -- a
     * `CIDFontType0`/`CIDFontType2` descendente nunca tem essa chave, entao
     * checar so o wrapper e certo, nao uma simplificacao.
     *
     * **Decisao por DOCUMENTO, nao por fonte**: e um OR entre todas as
     * fontes Type0 do PDF -- uma unica fonte sem `/ToUnicode` reprova o
     * documento inteiro, mesmo que o texto das clausulas venha de outra
     * fonte perfeitamente traduzivel e a fonte sem `ToUnicode` seja
     * periferica (um icone, um logo, um carimbo). Isso e deliberado: o
     * `getText()` da biblioteca concatena o conteudo de TODAS as fontes da
     * pagina sem marcar de qual fonte cada trecho veio, entao nao ha como
     * este metodo confiar so no texto das fontes boas e descartar so o das
     * ruins -- a unica escolha que da pra fazer sem arriscar misturar lixo
     * no meio do contrato e aceitar o documento inteiro ou recusar o
     * documento inteiro.
     */
    private function temFonteCidSemToUnicode(Document $documento): bool
    {
        foreach ($documento->getFonts() as $fonte) {
            if ($fonte->getType() === 'Type0' && !$fonte->has('ToUnicode')) {
                return true;
            }
        }

        return false;
    }
}
