<?php

namespace App\Services\Ia\Ferramentas;

use App\Models\Documento;
use App\Models\DocumentoTexto;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Normalizer;

/**
 * Ferramenta 4 (Camada 2, spec `2026-09-22-ia-busca-em-documentos.md`, parte D):
 * busca por palavra DENTRO do conteudo de varios documentos.
 *
 * Decisao central da spec -- "localizar, depois ler" -- e o que esta classe
 * faz: MATCH() AGAINST() em `documento_textos` so acha CANDIDATOS (por
 * palavra-chave, nao por sentido). Uma busca que devolve um trecho NAO e
 * prova de que a clausula/informacao existe, e uma busca vazia NAO e prova
 * de que ela nao existe -- so significa "essas palavras nao apareceram". A
 * ferramenta `ler_documento` e quem confirma. Ambas as observacoes do
 * retorno abaixo existem para o modelo nao ultrapassar essa fronteira.
 *
 * ## Isolamento por empresa e sigilo de pasta
 *
 * `documento_textos` NAO tem o global scope de pasta sigilosa -- so
 * `Documento` tem (`PastaSigilosaScope`, via a trait `RespeitaPastaSigilosa`).
 * Por isso o filtro de sigilo aqui e um `whereHas('documento', ...)`: o
 * `Documento::query()` que essa subquery builda por baixo dos panos JA
 * carrega o scope (mesma mecanica documentada em
 * `ConsultaPrazosFerramenta`), entao um documento em pasta sigilosa sem
 * liberacao para o usuario simplesmente nao entra no EXISTS e nunca aparece
 * como candidato -- nem o titulo, nem um trecho do texto. `empresa_id` entra
 * direto no `where()` do `documento_textos` (coluna desnormalizada, ver a
 * migration), nunca em `$argumentos`.
 */
class BuscarEmDocumentosFerramenta implements IaFerramentaContrato
{
    /**
     * Maximo de documentos candidatos devolvidos por chamada. Poucos o
     * bastante para o modelo comparar e decidir quais ler com
     * `ler_documento` sem estourar o orcamento da troca (a mesma resposta
     * pode envolver mais de uma chamada de ferramenta); grande o bastante
     * para nao esconder candidato relevante numa empresa com muitos
     * documentos.
     */
    private const LIMITE_CANDIDATOS = 8;

    /** Caracteres de contexto ANTES e DEPOIS da ocorrencia, no trecho devolvido. */
    private const CONTEXTO_ANTES = 160;
    private const CONTEXTO_DEPOIS = 340;

    /**
     * innodb_ft_min_token_size do servidor (confirmado em `SHOW VARIABLES`
     * no banco de teste deste projeto: 3, o padrao do InnoDB). Token mais
     * curto que isso NUNCA entra no indice FULLTEXT -- exigi-lo numa busca
     * BOOLEAN MODE so faria a busca falhar sem motivo aparente. Termos
     * assim (ex.: sigla de 2 letras) caem no fallback por LIKE.
     */
    private const TAMANHO_MINIMO_TOKEN_FULLTEXT = 3;

    public function nome(): string
    {
        return 'buscar_em_documentos';
    }

    public function habilidade(): string
    {
        return 'arquivos.visualizar';
    }

    public function definicao(): array
    {
        return [
            'name' => $this->nome(),
            'description' => 'Busca um termo ou frase DENTRO do conteúdo de VÁRIOS documentos da empresa (contratos, '
                . 'atas, procurações etc. com texto já extraído) e devolve os candidatos mais relevantes, cada um com '
                . 'um TRECHO de contexto (e a página, quando o documento tem páginas). Use para perguntas como '
                . '"quais contratos têm cláusula de não concorrência", "em qual documento aparece o CNPJ '
                . '18.130.445/0001-51" ou "procure nos contratos alguma multa por rescisão". '
                . 'IMPORTANTE: isto é uma busca por PALAVRA-CHAVE, não uma leitura -- ela só acha candidatos. '
                . 'Passe um termo ou frase CURTA e específica (ex.: "cláusula de não concorrência", não a pergunta '
                . 'inteira do usuário). Para uma frase exata, coloque-a entre aspas duplas. Números com pontuação '
                . '(CNPJ, CPF, número de processo) funcionam melhor escritos exatamente como esperado no documento '
                . '(ex.: "18.130.445/0001-51"). Depois de achar candidatos, SEMPRE use a ferramenta ler_documento '
                . 'para confirmar o que está no trecho antes de responder -- um trecho encontrado não prova que a '
                . 'cláusula existe, e nenhum trecho encontrado não prova que ela não existe.',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'termos' => [
                        'type' => 'string',
                        'description' => 'Termo ou frase a procurar no conteúdo dos documentos. Curto e específico '
                            . '(palavras-chave, não a pergunta inteira). Use aspas duplas para frase exata.',
                    ],
                    'status' => [
                        'type' => 'string',
                        'enum' => array_keys(Documento::getStatusOptions()),
                        'description' => 'Filtra apenas documentos com este status. Omita para buscar em qualquer status.',
                    ],
                    'tag' => [
                        'type' => 'string',
                        'description' => 'Filtra apenas documentos marcados com esta tag (nome ou parte do nome, ex.: '
                            . 'o nome de um cliente/contraparte cadastrado como tag). Omita para não filtrar por tag.',
                    ],
                    'data_inicio' => [
                        'type' => 'string',
                        'description' => 'Data inicial (AAAA-MM-DD) do período de CRIAÇÃO do documento a considerar. Omita para não limitar o início.',
                    ],
                    'data_fim' => [
                        'type' => 'string',
                        'description' => 'Data final (AAAA-MM-DD) do período de CRIAÇÃO do documento a considerar. Omita para não limitar o fim.',
                    ],
                ],
                'required' => ['termos'],
            ],
        ];
    }

    public function executar(int $empresaId, User $usuario, array $argumentos): array
    {
        $termos = is_string($argumentos['termos'] ?? null) ? trim($argumentos['termos']) : '';

        if ($termos === '') {
            return ['erro' => 'termos_obrigatorios', 'mensagem' => 'Informe um termo ou frase para buscar no conteúdo dos documentos.'];
        }

        $baseQuery = DocumentoTexto::where('empresa_id', $empresaId)
            ->where('status', DocumentoTexto::STATUS_PRONTO)
            ->whereHas('documento', function (Builder $q) use ($argumentos) {
                $this->aplicarFiltrosDeDocumento($q, $argumentos);
            })
            ->with(['documento:id,titulo,status']);

        [$candidatos, $estrategia] = $this->buscarCandidatos($baseQuery, $termos);

        if ($candidatos->isEmpty()) {
            return [
                'total_candidatos' => 0,
                'candidatos' => [],
                'observacao' => 'Nenhum trecho encontrado para esses termos nos documentos pesquisados. Isso NÃO '
                    . 'significa que a informação não existe no acervo -- apenas que a busca por essas palavras não '
                    . 'encontrou nada; ao responder, diga que não encontrou nos documentos pesquisados (sem afirmar '
                    . 'que a informação não existe).',
            ];
        }

        $palavras = $this->extrairPalavras($termos);
        if ($palavras === []) {
            // fraseExata()/numero-com-pontuacao caem aqui: usa os termos
            // crus (sem o filtro de tamanho) so para achar a posicao do
            // trecho -- a query ja rodou por LIKE/frase exata acima.
            $palavras = [$this->fraseExata($termos) ?? $termos];
        }

        $itens = $candidatos->map(function (DocumentoTexto $registro) use ($palavras) {
            $trecho = $this->trechoDeContexto((string) $registro->texto, $palavras);

            return [
                'documento_id' => $registro->documento_id,
                'titulo' => $registro->documento?->titulo,
                'status_documento' => $registro->documento?->status,
                'pagina' => $trecho['pagina'],
                'trecho' => $trecho['texto'],
            ];
        })->values();

        return [
            'total_candidatos' => $itens->count(),
            'candidatos' => $itens->all(),
            // Metadado consumido pelo IaChatController (nao pelo modelo) so
            // para o frontend poder linkar direto para o documento -- ver
            // AiAssistantPanel. Sao os MESMOS documentos que ja passaram
            // pelo crivo de sigilo acima; nao adiciona nem remove nada.
            'documentos_referenciados' => $itens
                ->map(fn (array $c) => ['id' => $c['documento_id'], 'titulo' => $c['titulo']])
                ->unique('id')
                ->values()
                ->all(),
            'estrategia_de_busca' => $estrategia,
            'observacao' => 'Estes são CANDIDATOS encontrados por palavra-chave, não confirmação. Use a ferramenta '
                . 'ler_documento no documento_id de cada candidato relevante para confirmar o trecho antes de '
                . 'responder, e cite o título do documento, a página (quando houver) e o trecho literal.',
        ];
    }

    /**
     * Aplica os filtros de dominio do PROPRIO Documento (status, tag,
     * periodo) -- roda DENTRO do whereHas('documento', ...) do chamador,
     * entao herda o global scope de sigilo automaticamente junto com estes
     * filtros extras.
     */
    private function aplicarFiltrosDeDocumento(Builder $q, array $argumentos): void
    {
        $status = is_string($argumentos['status'] ?? null) ? trim($argumentos['status']) : '';
        if ($status !== '' && array_key_exists($status, Documento::getStatusOptions())) {
            $q->where('status', $status);
        }

        $tag = is_string($argumentos['tag'] ?? null) ? trim($argumentos['tag']) : '';
        if ($tag !== '') {
            $q->whereHas('tags', fn (Builder $qt) => $qt->where('nome', 'like', '%' . $this->escaparLike($tag) . '%'));
        }

        $dataInicio = $this->dataOuNull($argumentos['data_inicio'] ?? null);
        if ($dataInicio !== null) {
            $q->whereDate('created_at', '>=', $dataInicio->toDateString());
        }

        $dataFim = $this->dataOuNull($argumentos['data_fim'] ?? null);
        if ($dataFim !== null) {
            $q->whereDate('created_at', '<=', $dataFim->toDateString());
        }
    }

    /**
     * Decide COMO buscar e roda a busca. Devolve [Collection<DocumentoTexto>, string $estrategia] --
     * a estrategia e so diagnostico (aparece no retorno da ferramenta), nunca afeta o resultado.
     *
     * Ordem de decisao, do mais especifico para o mais generico:
     *
     * 1) Frase entre aspas -> BOOLEAN MODE com frase exata; se nao achar
     *    nada (a frase tinha pontuacao que quebrou o tokenizador), LIKE
     *    literal como reforco.
     * 2) Termos com "cara" de numero pontuado (CNPJ/CPF/processo) -> direto
     *    para LIKE: o parser padrao do FULLTEXT quebra em qualquer caractere
     *    que nao seja letra/numero, entao "18.130.445/0001-51" vira tokens
     *    como "18"/"51" (2 chars), descartados pelo innodb_ft_min_token_size
     *    (3) -- a busca por palavra NUNCA encontraria isso.
     * 3) Todas as palavras da consulta sao curtas demais para o indice
     *    (nenhuma sobra depois do filtro de tamanho) -> LIKE literal: o
     *    FULLTEXT nunca teria indexado nenhuma delas.
     * 4) Caso padrao -> BOOLEAN MODE exigindo TODAS as palavras (`+termo*`,
     *    o `*` pega flexao/plural sem stemmer em portugues). Se vier vazio,
     *    relaxa para "qualquer uma" (sem `+`) -- um candidato que bate so
     *    parte dos termos ainda vale ser lido (a decisao "localizar, depois
     *    ler" da spec trata falso negativo aqui como mais caro que um falso
     *    positivo, que o ler_documento descarta). Se AINDA vier vazio, LIKE
     *    da frase inteira como ultimo recurso.
     *
     * @return array{0: Collection<int, DocumentoTexto>, 1: string}
     */
    private function buscarCandidatos(Builder $baseQuery, string $termos): array
    {
        $frase = $this->fraseExata($termos);
        if ($frase !== null) {
            $consultaBooleana = '"' . str_replace('"', '', $frase) . '"';
            $porFulltext = $this->porFulltextBooleano((clone $baseQuery), $consultaBooleana);
            if ($porFulltext->isNotEmpty()) {
                return [$porFulltext, 'frase_exata_fulltext'];
            }

            return [$this->porLike((clone $baseQuery), $frase), 'frase_exata_like'];
        }

        if ($this->pareceNumeroComPontuacao($termos)) {
            return [$this->porLike((clone $baseQuery), $termos), 'numero_com_pontuacao_like'];
        }

        $palavras = $this->extrairPalavras($termos);
        if ($palavras === []) {
            return [$this->porLike((clone $baseQuery), $termos), 'termo_curto_like'];
        }

        $exigindoTodas = implode(' ', array_map(fn (string $p) => '+' . $p . '*', $palavras));
        $comTodas = $this->porFulltextBooleano((clone $baseQuery), $exigindoTodas);
        if ($comTodas->isNotEmpty()) {
            return [$comTodas, 'fulltext_boolean_todas_as_palavras'];
        }

        $qualquerUma = implode(' ', array_map(fn (string $p) => $p . '*', $palavras));
        $comQualquer = $this->porFulltextBooleano((clone $baseQuery), $qualquerUma);
        if ($comQualquer->isNotEmpty()) {
            return [$comQualquer, 'fulltext_boolean_qualquer_palavra'];
        }

        return [$this->porLike((clone $baseQuery), $termos), 'fulltext_sem_resultado_like_ultimo_recurso'];
    }

    /** @return Collection<int, DocumentoTexto> */
    private function porFulltextBooleano(Builder $query, string $consultaBooleana): Collection
    {
        return $query
            ->whereRaw('MATCH(texto) AGAINST (? IN BOOLEAN MODE)', [$consultaBooleana])
            ->orderByRaw('MATCH(texto) AGAINST (? IN BOOLEAN MODE) DESC', [$consultaBooleana])
            ->limit(self::LIMITE_CANDIDATOS)
            ->get();
    }

    /**
     * Fallback por LIKE -- nao usa indice (varredura da coluna LONGTEXT),
     * por isso so e acionado nos casos em que o FULLTEXT estruturalmente
     * nao serve (frase exata com pontuação, número com pontuação, termo
     * mais curto que o índice) ou nao achou nada, e sempre com o mesmo
     * LIMIT e os mesmos filtros de empresa/status/sigilo da query base.
     *
     * @return Collection<int, DocumentoTexto>
     */
    private function porLike(Builder $query, string $termos): Collection
    {
        return $query
            ->where('texto', 'like', '%' . $this->escaparLike($termos) . '%')
            ->limit(self::LIMITE_CANDIDATOS)
            ->get();
    }

    private function escaparLike(string $valor): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $valor);
    }

    /** Termos entre aspas duplas -> frase exata (sem as aspas). Null quando não está entre aspas. */
    private function fraseExata(string $termos): ?string
    {
        if (mb_strlen($termos) < 2 || mb_substr($termos, 0, 1) !== '"' || mb_substr($termos, -1) !== '"') {
            return null;
        }

        $frase = trim(mb_substr($termos, 1, mb_strlen($termos) - 2));

        return $frase !== '' ? $frase : null;
    }

    /**
     * CNPJ/CPF/número de processo: dois ou mais grupos de dígitos separados
     * por ponto, barra ou hífen. É o formato que quebra o tokenizador
     * padrão do FULLTEXT (ver docblock de `buscarCandidatos`).
     */
    private function pareceNumeroComPontuacao(string $termos): bool
    {
        return (bool) preg_match('/\d+[.\-\/]\d+(?:[.\-\/]\d+)+/', $termos);
    }

    /**
     * Palavras (letras/números unicode) com pelo menos
     * TAMANHO_MINIMO_TOKEN_FULLTEXT caracteres -- as únicas que o índice
     * FULLTEXT de fato guarda.
     *
     * @return array<int, string>
     */
    private function extrairPalavras(string $termos): array
    {
        preg_match_all('/[\p{L}\p{N}]+/u', $termos, $encontradas);

        return array_values(array_unique(array_filter(
            $encontradas[0],
            fn (string $p) => mb_strlen($p) >= self::TAMANHO_MINIMO_TOKEN_FULLTEXT
        )));
    }

    /**
     * Acha a posição (em caracteres) da primeira palavra da busca dentro do
     * texto, e recorta um trecho de contexto ao redor -- com a página mais
     * recente antes dela, se houver marcador `[[PÁGINA n]]`.
     *
     * @param  array<int, string>  $palavras
     * @return array{texto: string, pagina: ?int}
     */
    private function trechoDeContexto(string $texto, array $palavras): array
    {
        $posicao = $this->localizarPosicao($texto, $palavras);
        $inicioDoRecorte = $posicao ?? 0;

        $inicio = max(0, $inicioDoRecorte - self::CONTEXTO_ANTES);
        $tamanho = self::CONTEXTO_ANTES + self::CONTEXTO_DEPOIS;
        $trecho = mb_substr($texto, $inicio, $tamanho);

        if ($inicio > 0) {
            $trecho = '(...) ' . $trecho;
        }
        if ($inicio + $tamanho < mb_strlen($texto)) {
            $trecho .= ' (...)';
        }

        return [
            'texto' => $trecho,
            'pagina' => $posicao !== null ? $this->paginaAntesDe($texto, $posicao) : null,
        ];
    }

    /**
     * Posição (em caracteres) da primeira ocorrência de qualquer palavra da
     * busca. Tenta primeiro uma comparação literal (case-insensitive); só
     * recorre à comparação SEM ACENTO se nenhuma bater assim -- o caso de
     * "clausula" (busca) batendo em "cláusula" (texto) ou vice-versa, que o
     * MATCH() já resolveu pra decidir SE o documento é candidato, mas o
     * `mb_stripos` do PHP não resolve por si só ao decidir ONDE recortar o
     * trecho.
     */
    private function localizarPosicao(string $texto, array $palavras): ?int
    {
        foreach ($palavras as $palavra) {
            $posicao = mb_stripos($texto, $palavra);
            if ($posicao !== false) {
                return $posicao;
            }
        }

        $textoSemAcento = $this->semAcentos($texto);
        foreach ($palavras as $palavra) {
            $posicao = mb_stripos($textoSemAcento, $this->semAcentos($palavra));
            if ($posicao !== false) {
                return $posicao;
            }
        }

        return null;
    }

    /**
     * Remove marcas de acento preservando 1 caractere por caractere
     * original: decompõe em NFD (letra base + marca separada) e descarta as
     * marcas. Ao contrário de `iconv(..., 'ASCII//TRANSLIT', ...)` (que
     * depende da biblioteca do sistema e pode mudar o número de
     * caracteres), isto garante que a posição encontrada no texto "sem
     * acento" corresponde ao MESMO índice no texto original -- essencial
     * para o `mb_substr` do recorte usar a posição certa.
     */
    private function semAcentos(string $valor): string
    {
        $decomposto = Normalizer::normalize($valor, Normalizer::FORM_D);

        return preg_replace('/\p{M}/u', '', $decomposto) ?? $valor;
    }

    /** Número da última página (`[[PÁGINA n]]`) que aparece ANTES da posição dada, ou null se não houver. */
    private function paginaAntesDe(string $texto, int $posicao): ?int
    {
        $antes = mb_substr($texto, 0, $posicao);

        if (!preg_match_all('/\[\[PÁGINA\s+(\d+)\]\]/u', $antes, $encontradas) || $encontradas[1] === []) {
            return null;
        }

        return (int) end($encontradas[1]);
    }

    private function dataOuNull(mixed $valor): ?Carbon
    {
        if (!is_string($valor) || trim($valor) === '') {
            return null;
        }

        try {
            return Carbon::parse($valor)->startOfDay();
        } catch (\Throwable) {
            return null;
        }
    }
}
