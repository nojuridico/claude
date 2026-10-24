<?php

namespace App\Services\Certidoes;

use App\Models\CertidaoCategoria;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Classifica o NOME de uma certidao (o que a IA extraiu, ou o `nome` digitado
 * no legado) num tipo do catalogo -- SEM IA, so por palavras-chave. Usado
 * (a) como fallback quando a IA nao sabe/erra o `tipo_id`, e (b) pelo comando
 * `certidoes:organizar`, que classifica o legado inteiro sem gastar credito.
 *
 * `palavras_chave` de cada tipo e uma lista de GRUPOS; cada grupo e uma lista
 * de substrings que precisam aparecer TODAS (AND) no nome normalizado para o
 * grupo "bater". Um tipo bate se QUALQUER grupo seu bate (OR entre grupos).
 *
 * Por que grupos com AND, e nao só uma lista plana de palavras: duas
 * certidoes reais de producao compartilham a MESMA frase-base --
 * "Certidão Estadual de Distribuições Cíveis" (1º grau) e a mesma frase
 * + "– Segundo Grau" (2º grau). Um grupo de 1 condicao ("DISTRIBUICOES
 * CIVEIS") bate nas duas; o grupo de 2 condicoes do 2º grau
 * ("DISTRIBUICOES CIVEIS" + "SEGUNDO GRAU") só bate na segunda. Quando mais
 * de um tipo bate no mesmo nome, ganha o grupo mais ESPECIFICO (mais
 * condicoes, depois mais caracteres) -- e o mesmo desempate que separa
 * "Dívida Ativa Estadual" (1 condicao: "DIVIDA ATIVA") de "CND Estadual —
 * Débitos Tributários" (2 condicoes: "DEBITOS TRIBUTARIOS" + "DIVIDA
 * ATIVA"), que tambem menciona "dívida ativa" no nome real.
 *
 * ## O texto do documento (v3.1)
 *
 * Um problema real de producao: certidoes de Distribuicao Civel de 1º e 2º
 * grau do TJSP -- e ate certidoes CRIMINAIS -- foram salvas no passado com o
 * MESMO nome generico "Certidão Estadual de Distribuições Cíveis". Classificar
 * SO pelo nome faz todas carem no mesmo tipo (1º grau), e a regra C3 (vigente
 * x substituida) enxerga a de 2º grau como "substituindo" a de 1º grau --
 * perdendo certidao no dossie.
 *
 * `$textoDocumento` (o texto extraido do PDF do anexo, quando existe) resolve
 * isso, mas com um papel estritamente SECUNDARIO ao nome:
 *
 * (a) REFINAMENTO -- quando o nome ja bateu num tipo, o texto so pode trocar
 *     esse resultado por um tipo MAIS ESPECIFICO cujo grupo de palavras-chave
 *     ESTENDE o grupo que bateu no nome (mesmas condicoes + mais alguma), e
 *     mesmo assim so quando a condicao extra e confirmada por um marcador
 *     FORTE do texto (nunca uma mencao qualquer no meio do corpo -- ver
 *     `pareceSegundoGrau()`), ou pelo caso especial de uma certidao "civel"
 *     que na verdade e CRIMINAL (nome errado no legado).
 * (b) CABECALHO -- quando o nome NAO bate em nada, tenta casar o mesmo
 *     catalogo contra o CABECALHO do texto (primeiros ~1500 caracteres, onde
 *     fica o titulo da certidao), com o MESMO algoritmo de grupos/OR/AND.
 *
 * O corpo LONGO do texto nunca pode, por si so, sobrepor um nome que ja
 * bateu um tipo sem nenhum dos refinamentos acima -- e o que garante que um
 * CRF cujo texto mencione "dívida ativa" (comum: o FGTS tambem fala de
 * inscricao em divida ativa em caso de inadimplencia) nunca vire "Dívida
 * Ativa Estadual".
 */
class ClassificadorTipo
{
    /** Tamanho do "cabecalho" do texto do documento -- onde o titulo da certidao costuma estar. */
    private const TAMANHO_CABECALHO = 1500;

    /**
     * @param  Collection<int, CertidaoCategoria>  $tipos  tipos candidatos (normalmente todos os da empresa)
     * @param  string|null  $textoDocumento  texto extraido do PDF do anexo (quando existir) -- ver o comentario da classe.
     */
    public function classificar(?string $nomeCertidao, Collection $tipos, ?string $textoDocumento = null): ?CertidaoCategoria
    {
        $normalizado = self::normalizar((string) $nomeCertidao);

        if ($normalizado === '') {
            return $this->classificarPeloCabecalho($tipos, $textoDocumento);
        }

        $melhor = $this->melhorPorTexto($normalizado, $tipos);

        if ($melhor === null) {
            return $this->classificarPeloCabecalho($tipos, $textoDocumento);
        }

        return $this->refinarComTexto($melhor['tipo'], $melhor['grupo'], $tipos, $normalizado, $textoDocumento);
    }

    /** (b) da spec: nome nao bateu em nada -- tenta o mesmo catalogo contra o CABECALHO do texto. */
    private function classificarPeloCabecalho(Collection $tipos, ?string $textoDocumento): ?CertidaoCategoria
    {
        if ($textoDocumento === null || trim($textoDocumento) === '') {
            return null;
        }

        $cabecalho = self::normalizar(mb_substr($textoDocumento, 0, self::TAMANHO_CABECALHO, 'UTF-8'));

        return $this->melhorPorTexto($cabecalho, $tipos)['tipo'] ?? null;
    }

    /**
     * O motor de casamento por grupos (AND dentro do grupo, OR entre grupos,
     * mais especifico ganha) -- compartilhado entre o casamento por NOME e
     * por CABECALHO. Devolve o tipo vencedor E o grupo (lista de substrings
     * ja normalizados) que bateu, para quem chama poder decidir se algum
     * outro tipo tem um grupo que ESTENDE esse.
     *
     * @return array{tipo: CertidaoCategoria, grupo: array<int, string>}|null
     */
    private function melhorPorTexto(string $normalizado, Collection $tipos): ?array
    {
        if ($normalizado === '') {
            return null;
        }

        $melhorTipo = null;
        $melhorGrupo = [];
        $melhorScore = [-1, -1];

        foreach ($tipos as $tipo) {
            $grupos = is_array($tipo->palavras_chave) ? $tipo->palavras_chave : [];

            foreach ($grupos as $grupo) {
                $grupo = is_array($grupo) ? $grupo : [$grupo];
                $condicoes = 0;
                $caracteres = 0;
                $bateu = true;
                $grupoNormalizado = [];

                foreach ($grupo as $substring) {
                    $substringNormalizado = self::normalizar((string) $substring);

                    if ($substringNormalizado === '' || !str_contains($normalizado, $substringNormalizado)) {
                        $bateu = false;
                        break;
                    }

                    $grupoNormalizado[] = $substringNormalizado;
                    $condicoes++;
                    $caracteres += mb_strlen($substringNormalizado, 'UTF-8');
                }

                if (!$bateu || $condicoes === 0) {
                    continue;
                }

                $score = [$condicoes, $caracteres];
                if ($score > $melhorScore) {
                    $melhorScore = $score;
                    $melhorTipo = $tipo;
                    $melhorGrupo = $grupoNormalizado;
                }
            }
        }

        return $melhorTipo === null ? null : ['tipo' => $melhorTipo, 'grupo' => $melhorGrupo];
    }

    /**
     * (a) da spec: tenta refinar o tipo que o NOME ja escolheu, usando o
     * texto do documento -- nunca o contrario (o texto nao pode DERRUBAR um
     * nome que bateu, so ESPECIALIZAR).
     *
     * @param  array<int, string>  $grupoVencedor  o grupo (ja normalizado) que bateu no nome, para achar quem o ESTENDE.
     */
    private function refinarComTexto(
        CertidaoCategoria $tipoDoNome,
        array $grupoVencedor,
        Collection $tipos,
        string $nomeNormalizado,
        ?string $textoDocumento
    ): CertidaoCategoria {
        if ($textoDocumento === null || trim($textoDocumento) === '') {
            return $tipoDoNome;
        }

        $textoNormalizado = self::normalizar($textoDocumento);

        if ($textoNormalizado === '') {
            return $tipoDoNome;
        }

        $cabecalhoNormalizado = self::normalizar(mb_substr($textoDocumento, 0, self::TAMANHO_CABECALHO, 'UTF-8'));

        // Caso especial: uma certidao "de Distribuicoes" com nome de CIVEL,
        // mas cujo texto (ou o proprio nome) fala de matéria CRIMINAL -- o
        // legado guardou o nome errado (o mesmo genérico usado para cível e
        // criminal). Isso NAO e uma extensao do grupo (o catalogo criminal
        // nao compartilha "DISTRIBUICOES CIVEIS"), por isso e tratado à
        // parte, e so entra em jogo quando o nome bateu na familia
        // "distribuicoes" -- nunca para um CRF, CND etc.
        if ($this->pareceFamiliaDistribuicoes($grupoVencedor)
            && $this->contemMarcadorCriminal($nomeNormalizado . ' ' . $textoNormalizado)
        ) {
            $criminal = $this->primeiroTipoComCondicao($tipos, 'CRIMINA', excetoId: $tipoDoNome->id);
            if ($criminal !== null) {
                return $criminal;
            }
        }

        // Regra geral: so refina para um tipo cujo grupo ESTENDE (superset
        // estrito) o grupo que bateu no nome -- e so quando a(s) condicao(oes)
        // extra(s) sao confirmadas por um marcador forte do texto.
        foreach ($tipos as $candidato) {
            if ($candidato->id === $tipoDoNome->id) {
                continue;
            }

            foreach ((array) ($candidato->palavras_chave ?? []) as $grupo) {
                $grupo = is_array($grupo) ? $grupo : [$grupo];
                $grupoCandidato = array_values(array_unique(array_map(
                    fn ($c) => self::normalizar((string) $c),
                    $grupo
                )));

                if (!$this->estende($grupoCandidato, $grupoVencedor)) {
                    continue;
                }

                $extras = array_values(array_diff($grupoCandidato, $grupoVencedor));

                // Unico "extra" com marcador forte conhecido, hoje: a
                // distincao 1º/2º grau do TJSP -- ver `pareceSegundoGrau()`.
                if ($extras === ['SEGUNDO GRAU'] && $this->pareceSegundoGrau($cabecalhoNormalizado, $textoNormalizado)) {
                    return $candidato;
                }

                // Mesma mecanica para a distincao SAJ/eproc do 1º grau: so
                // refina para eproc quando o texto confirma "SISTEMA EPROC"/
                // "eproc" -- e NUNCA quando os marcadores de 2º grau tambem
                // estao presentes (uma certidao de 2º grau que cite eproc
                // continua sendo 2º grau, checado acima; aqui e so uma
                // segunda garantia, independente da ordem dos tipos).
                if ($extras === ['EPROC']
                    && $this->pareceEproc($textoNormalizado)
                    && !$this->pareceSegundoGrau($cabecalhoNormalizado, $textoNormalizado)
                ) {
                    return $candidato;
                }
            }
        }

        return $tipoDoNome;
    }

    /** O grupo vencedor bateu por causa da familia "Distribuicoes" (a base compartilhada por civel e criminal no legado). */
    private function pareceFamiliaDistribuicoes(array $grupoVencedor): bool
    {
        foreach ($grupoVencedor as $condicao) {
            if (str_contains($condicao, 'DISTRIBUICOES') || str_contains($condicao, 'DISTRIBUICAO')) {
                return true;
            }
        }

        return false;
    }

    /** Menção a materia CRIMINAL -- com borda de palavra, pra nao confundir com "discriminatório" etc. */
    private function contemMarcadorCriminal(string $textoNormalizado): bool
    {
        return (bool) preg_match('/(^|\s)CRIMINA/', $textoNormalizado);
    }

    /** `$grupoCandidato` estende `$grupoVencedor` quando e um SUPERCONJUNTO ESTRITO (mesmas condicoes + pelo menos uma a mais). */
    private function estende(array $grupoCandidato, array $grupoVencedor): bool
    {
        if (count($grupoCandidato) <= count($grupoVencedor)) {
            return false;
        }

        return count(array_diff($grupoVencedor, $grupoCandidato)) === 0;
    }

    /**
     * O primeiro tipo (que nao seja `$excetoId`) que tem, em algum grupo,
     * uma condicao contendo `$marcador` -- usado so para achar o tipo
     * "criminal" do catalogo sem depender do nome exato dele.
     */
    private function primeiroTipoComCondicao(Collection $tipos, string $marcador, int $excetoId): ?CertidaoCategoria
    {
        foreach ($tipos as $tipo) {
            if ($tipo->id === $excetoId) {
                continue;
            }

            foreach ((array) ($tipo->palavras_chave ?? []) as $grupo) {
                $grupo = is_array($grupo) ? $grupo : [$grupo];
                foreach ($grupo as $condicao) {
                    if (str_contains(self::normalizar((string) $condicao), $marcador)) {
                        return $tipo;
                    }
                }
            }
        }

        return null;
    }

    /**
     * Distingue 2º grau de 1º grau do TJSP SEM confiar em "SEGUNDO GRAU"
     * cru: o texto de uma certidao de 1º grau tambem pode citar esse termo
     * (ex.: "esta certidão abrange somente o Primeiro Grau ...  necessário
     * complementar com a certidão do Tribunal de Justiça (Segundo Grau),
     * pois esta não abrange a Segunda Instância") -- so citando o OUTRO
     * grau como ressalva, nunca no papel de titulo do PROPRIO documento.
     *
     * Marcadores FORTES (aparecem no texto real do 2º grau e nao no do
     * 1º grau, segundo a doc da certidao do TJSP):
     * - "2ª Instância" (forma numerica) em qualquer parte do texto -- o
     *   1º grau, quando cita o outro grau, usa a forma por extenso
     *   ("Segunda Instância"), nunca a numerica.
     * - "Seções de Direito Privado, Direito Público, Câmara Especial e
     *   Órgão Especial" -- a descricao da propria competencia do 2º grau,
     *   que nao aparece no texto do 1º grau.
     *
     * Marcador de TITULO (mais fraco, so no CABECALHO): "Tribunal de
     * Justiça (Segundo Grau)" -- mas SO conta se o cabecalho nao tiver
     * tambem os marcadores do 1º grau (que aparecem quando essa frase e so
     * a ressalva de uma certidao que é, ela mesma, de 1º grau).
     */
    private function pareceSegundoGrau(string $cabecalhoNormalizado, string $textoNormalizado): bool
    {
        if (str_contains($textoNormalizado, '2A INSTANCIA') || str_contains($textoNormalizado, 'SECOES DE DIREITO PRIVADO')) {
            return true;
        }

        $tituloSegundoGrau = str_contains($cabecalhoNormalizado, 'TRIBUNAL DE JUSTICA')
            && str_contains($cabecalhoNormalizado, 'SEGUNDO GRAU');

        if (!$tituloSegundoGrau) {
            return false;
        }

        $marcadorPrimeiroGrau = str_contains($cabecalhoNormalizado, 'PRIMEIRO GRAU')
            || str_contains($cabecalhoNormalizado, 'COMARCAS E TURMAS RECURSAIS')
            || str_contains($cabecalhoNormalizado, '1A INSTANCIA');

        return !$marcadorPrimeiroGrau;
    }

    /**
     * Marcador do sistema eproc do TJSP -- "no sistema eproc" ou "SISTEMA
     * EPROC" no texto (com borda de palavra, pra nao casar um "eprocesso"
     * qualquer que nao seja o nome do sistema).
     */
    private function pareceEproc(string $textoNormalizado): bool
    {
        return (bool) preg_match('/\bEPROC\b/', $textoNormalizado);
    }

    /** Sem acento, maiusculo, sem pontuacao, espacos colapsados -- mesmo padrao de `TitularResolver::normalizarNome`. */
    public static function normalizar(string $texto): string
    {
        $limpo = Str::ascii($texto);
        $limpo = mb_strtoupper($limpo, 'UTF-8');
        $limpo = preg_replace('/[^A-Z0-9 ]+/', ' ', $limpo);

        return trim((string) preg_replace('/\s+/', ' ', $limpo));
    }
}
