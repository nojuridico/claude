<?php

namespace App\Services\Certidoes;

use Illuminate\Support\Str;

/**
 * `--revalidar-titular` de `certidoes:organizar`: acha o documento
 * (CNPJ/raiz) do TITULAR DE VERDADE dentro do texto do PDF -- corrige o
 * problema real de produção em que a IA antiga vinculou duas "Certidão
 * Simplificada" (empresas DIFERENTES, cada uma com seu próprio NIRE e CNPJ)
 * ao MESMO titular.
 *
 * Prioridade (ver a spec):
 * (1) CNPJ/raiz logo depois de um rótulo típico ("Raiz do CNPJ:", "CNPJ:",
 *     "CNPJ nº", "inscrit[ao] no CNPJ(/MF)? sob o nº", "CNPJ/MF") -- no
 *     CABEÇALHO (primeiros ~2500 caracteres, onde fica a identificação do
 *     titular da certidão);
 * (2) sem rótulo no cabeçalho: o primeiro CNPJ com DV válido do cabeçalho;
 * (3) sem CNPJ nenhum no cabeçalho (ex.: a Simplificada da JUCESP traz o
 *     NIRE no topo e o CNPJ só mais abaixo): procura em todo o resto do
 *     texto, mas CORTADO no primeiro marcador de seção societária ("SÓCIO",
 *     "QUADRO SOCIETÁRIO", "ADMINISTRADOR", "CAPITAL") -- um CNPJ de sócio
 *     ou de capital social não é o titular.
 *
 * Sem nenhum documento em nenhuma dessas buscas, devolve null -- quem chama
 * NÃO deve mexer no titular (ver `OrganizarCertidoes`).
 */
class ExtratorDocumentoTitular
{
    private const TAMANHO_CABECALHO = 2500;

    /** Onde uma seção de sócios/quadro societário/capital social começa -- um documento ali não é o titular. */
    private const MARCADORES_SECAO_SOCIETARIA = ['SOCIO', 'QUADRO SOCIETARIO', 'ADMINISTRADOR', 'CAPITAL'];

    /**
     * Rótulos que introduzem o documento do TITULAR, na ordem de prioridade
     * dada pela spec. Cada regex casa só o RÓTULO (sem capturar o número);
     * o número é procurado logo depois, por `capturarDocumentoApos()`.
     */
    private const ROTULOS = [
        '/RAIZ\s+DO\s+CNPJ/iu',
        '/CNPJ\s*[:\-]/iu',
        '/CNPJ\s*N[ºO°]/iu',
        '/INSCRIT[OA]\s+NO\s+CNPJ(?:\s*\/\s*MF)?\s+SOB\s+O\s+N[ºO°]/iu',
        '/CNPJ\s*\/\s*MF/iu',
    ];

    /**
     * @return string|null os dígitos do documento (8 = raiz, 14 = CNPJ completo), ou null se nada foi encontrado.
     *
     * O texto é CORTADO antes do primeiro marcador de seção societária logo
     * de cara -- pra nenhuma das buscas abaixo (nem a do cabeçalho, nem a do
     * resto do texto) poder achar o CNPJ de um SÓCIO em vez do titular,
     * mesmo num documento curto o bastante pra essa seção cair dentro da
     * janela de "cabeçalho".
     */
    public function extrair(string $textoDocumento): ?string
    {
        $textoUtil = $this->cortarAntesDeSecaoSocietaria($textoDocumento);
        $cabecalho = mb_substr($textoUtil, 0, self::TAMANHO_CABECALHO, 'UTF-8');

        $porRotulo = $this->porRotulo($cabecalho);
        if ($porRotulo !== null) {
            return $porRotulo;
        }

        $primeiroValido = $this->primeiroCnpjValido($cabecalho);
        if ($primeiroValido !== null) {
            return $primeiroValido;
        }

        $porRotuloNoResto = $this->porRotulo($textoUtil);
        if ($porRotuloNoResto !== null) {
            return $porRotuloNoResto;
        }

        return $this->primeiroCnpjValido($textoUtil);
    }

    /** Primeiro rótulo (na ordem de prioridade) que aparece no texto, com um documento logo depois. */
    private function porRotulo(string $texto): ?string
    {
        foreach (self::ROTULOS as $rotuloRegex) {
            if (!preg_match($rotuloRegex, $texto, $m, PREG_OFFSET_CAPTURE)) {
                continue;
            }

            $inicioResto = $m[0][1] + strlen($m[0][0]);
            $resto = substr($texto, $inicioResto, 40);

            $documento = $this->capturarDocumentoApos($resto);
            if ($documento !== null) {
                return $documento;
            }
        }

        return null;
    }

    /** O primeiro "token" com cara de CNPJ/raiz logo no início de `$resto` (o rótulo já foi consumido). */
    private function capturarDocumentoApos(string $resto): ?string
    {
        if (!preg_match('/^\s*[:\-]?\s*(\d[\d.\-\/\s]{5,25}\d)/u', $resto, $m)) {
            return null;
        }

        $digitos = preg_replace('/\D/', '', $m[1]) ?? '';

        return $this->normalizarComprimento($digitos);
    }

    /** O primeiro CNPJ (14 dígitos) com DV válido no texto -- sem rótulo nenhum, achado "a olho" pelo formato. */
    private function primeiroCnpjValido(string $texto): ?string
    {
        if (!preg_match_all('/\d{2}\.?\d{3}\.?\d{3}\/?\d{4}-?\d{2}/u', $texto, $matches)) {
            return null;
        }

        foreach ($matches[0] as $candidato) {
            $digitos = preg_replace('/\D/', '', $candidato) ?? '';
            if (strlen($digitos) === 14 && TitularResolver::cnpjValido($digitos)) {
                return $digitos;
            }
        }

        return null;
    }

    /** O texto até (exclusive) o primeiro marcador de seção societária -- ou o texto inteiro, se nenhum aparecer. */
    private function cortarAntesDeSecaoSocietaria(string $texto): string
    {
        $normalizadoParaBusca = mb_strtoupper(Str::ascii($texto), 'UTF-8');

        $menorPosicao = null;
        foreach (self::MARCADORES_SECAO_SOCIETARIA as $marcador) {
            $pos = mb_strpos($normalizadoParaBusca, $marcador, 0, 'UTF-8');
            if ($pos !== false && ($menorPosicao === null || $pos < $menorPosicao)) {
                $menorPosicao = $pos;
            }
        }

        return $menorPosicao === null ? $texto : mb_substr($texto, 0, $menorPosicao, 'UTF-8');
    }

    /** 14 dígitos = CNPJ completo, 8 = raiz; mais que 14 trunca pro CNPJ; entre 9 e 13, melhor esforço: os 8 primeiros (raiz). */
    private function normalizarComprimento(string $digitos): ?string
    {
        $tamanho = strlen($digitos);

        if ($tamanho === 14 || $tamanho === 8) {
            return $digitos;
        }
        if ($tamanho > 14) {
            return substr($digitos, 0, 14);
        }
        if ($tamanho >= 8) {
            return substr($digitos, 0, 8);
        }

        return null;
    }
}
