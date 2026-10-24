<?php

namespace App\Http\Controllers\Empresa;

use App\Http\Controllers\Controller;
use App\Models\Certidao;
use App\Models\CertidaoApontamento;
use App\Models\UserEmpresa;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use App\Models\ConfiguracaoSaas;
use App\Models\Parte;
use App\Services\PermissaoService;
use App\Services\AiService;
use App\Services\Certidoes\CatalogoTipos;
use App\Services\Certidoes\ClassificadorTipo;
use App\Services\Certidoes\ExtracaoCertidaoIa;
use App\Services\Certidoes\ResultadoTitular;
use App\Services\Certidoes\TitularResolver;
use App\Services\Certidoes\VigenciaCertidoes;
use App\Services\Ia\IaExecutor;

class CertidaoController extends Controller
{
    /**
     * Teto de linhas do relatorio. O PDF antigo levava a empresa inteira sem
     * limite nenhum: uma base grande derrubava o dompdf no meio da geracao e
     * o usuario so via "erro ao gerar relatorio".
     */
    private const RELATORIO_LIMITE_LINHAS = 500;

    /**
     * Teto da lista de envolvidos distintos. `nome_envolvidos` e texto livre:
     * numa base suja a lista poderia ter uma entrada por certidao, e o
     * seletor viraria outra parede de texto.
     */
    private const ENVOLVIDOS_LIMITE = 500;

    /** As colunas do relatorio, definidas UMA vez -- PDF e JSON nao discordam. */
    private const COLUNAS_RELATORIO = [
        'Nome', 'Categoria', 'Órgão Emissor', 'Envolvidos',
        'Emissão', 'Vencimento', 'Apontamentos', 'Gravidade', 'Status',
    ];

    /**
     * Verificar se o usuário tem permissão (is_owner ou tem habilidade)
     */
    /**
     * Obter empresa_id da sessão/request
     */
    /**
     * Empresa do contexto, ja validada pelo middleware `empresa.contexto`.
     *
     * Antes cada controller relia o header `X-Empresa-Id` por conta propria e
     * confiava nele. A resolucao e a checagem de vinculo agora acontecem uma
     * vez so, antes do controller rodar.
     */
    private function getEmpresaId(Request $request): ?int
    {
        return $request->attributes->get('empresa_id');
    }


    /**
     * Gera um nome legível e seguro para arquivos dentro do ZIP.
     */
    private function nomeArquivoZip(string $valor, string $fallback = 'arquivo', int $maxLength = 90): string
    {
        $nome = trim(Str::ascii($valor));
        $nome = preg_replace('/[\\\\\/:*?"<>|]+/', ' ', $nome);
        $nome = preg_replace('/[^A-Za-z0-9._ -]+/', ' ', $nome);
        $nome = preg_replace('/[\s_-]+/', '_', $nome);
        $nome = trim($nome, '._- ');

        if ($nome === '') {
            $nome = $fallback;
        }

        return Str::limit($nome, $maxLength, '');
    }

    /**
     * Listar certidões da empresa -- filtradas NO SERVIDOR e paginadas.
     *
     * A tela mandava só `empresa_id` e `page` e refazia busca, categoria,
     * faixa de vencimento e os chips em JavaScript sobre as 20 linhas da
     * página carregada: da página 2 em diante, filtrar era ilusão. Todo
     * recorte agora acontece aqui, antes da paginação.
     */
    public function index(Request $request)
    {
        try {
            $empresaId = $this->getEmpresaId($request);

            if (!$empresaId) {
                return response()->json(['message' => 'Empresa não identificada'], 400);
            }

            if (!PermissaoService::pode($request->user(), $empresaId, 'certidoes.visualizar')) {
                return response()->json(['message' => 'Sem permissão para visualizar certidões'], 403);
            }

            $perPage = min(100, max(1, (int) $request->query('per_page', 20)));

            return response()->json(
                $this->consultaDaListagem($request, $empresaId)->paginate($perPage)
            );
        } catch (\Exception $e) {
            Log::error('Erro ao listar certidões: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao carregar certidões'], 500);
        }
    }

    /**
     * A listagem de certidões -- filtrada e ordenada, SEM paginação. Fonte
     * única do `index` (que recorta a página pedida), do `stats` (cards) e do
     * `relatorioPdf` (que leva a lista até o teto): filtro que existisse só
     * num deles faria o relatório discordar da tela que o gerou.
     *
     * `apontamentos_count` vem junto de propósito. O selo da lista tinha DUAS
     * fontes -- aparecia pela flag `possui_apontamentos_pendencias` e contava
     * `apontamentos.length` -- e uma certidão marcada pela IA sem apontamento
     * filho exibia "0 APONTAM.". A contagem de filhos reais é a fonte única.
     */
    private function consultaDaListagem(Request $request, int $empresaId): Builder
    {
        $query = Certidao::with(['apontamentos', 'parte', 'categoriaRelation'])
            ->withCount('apontamentos')
            ->where('empresa_id', $empresaId);

        if ($request->filled('categoria')) {
            $query->where('categoria', $request->query('categoria'));
        }

        if ($request->filled('ativa')) {
            $query->where('ativa', $request->boolean('ativa'));
        }

        if ($request->filled('obrigatoria')) {
            $query->where('certidao_obrigatoria', $request->boolean('obrigatoria'));
        }

        if ($request->filled('monitoramento')) {
            $query->where('certidao_ativa_monitoramento', $request->boolean('monitoramento'));
        }

        if ($request->filled('vencidas')) {
            if ($request->boolean('vencidas')) {
                $query->whereDate('data_vencimento', '<', now());
            } else {
                $query->where(function ($q) {
                    $q->whereNull('data_vencimento')
                        ->orWhereDate('data_vencimento', '>=', now());
                });
            }
        }

        // Faixa de vencimento: os dois campos de data do painel "Filtros".
        // Sem vencimento não entra em faixa nenhuma -- quem pede um intervalo
        // está olhando prazo, e "sem prazo" não é um prazo dentro dele.
        if ($request->filled('vencimento_inicio')) {
            $query->whereDate('data_vencimento', '>=', $this->parametroTexto($request, 'vencimento_inicio'));
        }
        if ($request->filled('vencimento_fim')) {
            $query->whereDate('data_vencimento', '<=', $this->parametroTexto($request, 'vencimento_fim'));
        }

        // "Onde tem apontamento": a MESMA contagem do selo, não a flag.
        if ($request->filled('com_apontamentos')) {
            $request->boolean('com_apontamentos')
                ? $query->has('apontamentos')
                : $query->doesntHave('apontamentos');
        }

        // Filtro por envolvido: `nome_envolvidos` é texto livre (vários nomes
        // convivem numa string separados por " | "), então a correspondência é
        // parcial -- é o que permite achar uma PJ do grupo dentro da linha em
        // que ela aparece junto com as outras.
        //
        // Continua funcionando (D5: "não quebrar links"), mas sai da tela --
        // quem filtra por pessoa agora usa `parte_id`, abaixo.
        $envolvido = $this->parametroTexto($request, 'envolvido');
        if ($envolvido !== '') {
            $query->where('nome_envolvidos', 'like', '%' . $this->escaparLike($envolvido) . '%');
        }

        // Filtro por TITULAR estruturado (D5) -- substitui o filtro por texto
        // na tela. `parte_id=sem_titular` é o valor especial para "nenhum
        // titular vinculado ainda", não um id de fato.
        $parteIdFiltro = $this->parametroTexto($request, 'parte_id');
        if ($parteIdFiltro !== '') {
            if ($parteIdFiltro === 'sem_titular') {
                $query->whereNull('parte_id');
            } elseif (ctype_digit($parteIdFiltro)) {
                $query->where('parte_id', (int) $parteIdFiltro);
            }
        }

        // C3 da spec de certidoes v3: por padrao a lista mostra TUDO
        // (vigentes e substituidas, com `substituida_por_id` no item pra
        // tela decidir como exibir); `?vigentes=1` recorta so as vigentes --
        // o que entra nos totais/situacao.
        if ($request->filled('vigentes') && $request->boolean('vigentes')) {
            $query->whereNull('substituida_por_id');
        }

        // A busca do servidor alcança os envolvidos. A do front já alcançava
        // (só que na página carregada); a do backend não, e trocar uma pela
        // outra teria ENCOLHIDO o que a busca achava.
        $busca = $this->parametroTexto($request, 'search') ?: $this->parametroTexto($request, 'busca');
        if ($busca !== '') {
            $termo = '%' . $this->escaparLike($busca) . '%';
            $query->where(function ($q) use ($termo) {
                $q->where('nome', 'like', $termo)
                    ->orWhere('categoria', 'like', $termo)
                    ->orWhere('orgao_emissor', 'like', $termo)
                    ->orWhere('nome_envolvidos', 'like', $termo);
            });
        }

        // Nulo por ÚLTIMO. O `ORDER BY data_vencimento ASC` puro põe NULL
        // primeiro no MySQL: a página 1 virava uma parede de "-" e as
        // certidões que de fato vencem caíam para a página 2 -- exatamente o
        // que o cliente descreveu como "ruim de visualizar".
        //
        // `id` como desempate: sem ele duas linhas do mesmo dia trocam de
        // lugar entre uma página e outra e alguma some da paginação.
        return $query
            ->orderByRaw('data_vencimento IS NULL ASC')
            ->orderBy('data_vencimento', 'asc')
            ->orderBy('created_at', 'desc')
            ->orderBy('id', 'desc');
    }

    /**
     * Um parâmetro de query como texto simples. `?envolvido[]=x` chega como
     * array e o cast direto viraria "Array to string conversion" no meio da
     * listagem; valor não-texto some e o filtro cai no default.
     */
    private function parametroTexto(Request $request, string $chave): string
    {
        $valor = $request->query($chave);

        return is_string($valor) ? trim($valor) : '';
    }

    /**
     * Escapa os curingas do LIKE. Sem isto, um `%` digitado na busca casa com
     * tudo e um `_` casa com qualquer caractere -- o usuário digita um nome e
     * recebe a base inteira de volta.
     */
    private function escaparLike(string $valor): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $valor);
    }

    /** A parte informada existe e é da MESMA empresa -- nunca vincula titular de outra empresa. */
    /**
     * Categoria pelo nome, criando quando ainda nao existe. A IA sugere a
     * categoria no lote e, em empresa sem categorias cadastradas (as duas de
     * producao que usam o modulo), o nome sugerido ficava so no texto
     * `categoria` -- fora da tela de Categorias e do filtro por categoria_id.
     * Casamento sem diferenciar maiusculas, para "Certidao Trabalhista" e
     * "certidao trabalhista" serem a mesma.
     */
    private function categoriaIdPorNome(int $empresaId, ?string $nome): ?int
    {
        $nome = trim((string) $nome);
        if ($nome === '') {
            return null;
        }

        $existente = \App\Models\CertidaoCategoria::where('empresa_id', $empresaId)
            ->whereRaw('LOWER(nome) = ?', [mb_strtolower($nome)])
            ->value('id');

        return $existente ?? \App\Models\CertidaoCategoria::create([
            'empresa_id' => $empresaId,
            'nome' => $nome,
            'ativa' => true,
        ])->id;
    }

    private function parteDaEmpresa(int $parteId, int $empresaId): bool
    {
        return Parte::where('id', $parteId)->where('empresa_id', $empresaId)->exists();
    }

    /** O tipo (`categoria_id`) informado existe e e da MESMA empresa -- C1/v3, mesmo cuidado do `parteDaEmpresa`. */
    private function categoriaDaEmpresa(int $categoriaId, int $empresaId): bool
    {
        return \App\Models\CertidaoCategoria::where('id', $categoriaId)->where('empresa_id', $empresaId)->exists();
    }

    /**
     * C2 da spec de certidoes v3: `resultado` padrao quando ninguem
     * informou -- `possui_apontamentos_pendencias = true` vira 'positiva',
     * senao 'indeterminado' (a certidao ainda nao foi lida/confirmada).
     *
     * Mesmo gate de `aplicarVencimentoEstimado`: numa CRIACAO ($sempre =
     * true) sempre decide; numa ATUALIZACAO PARCIAL, so entra quando o
     * payload de fato manda a chave `resultado` (mesmo vazia) -- editar
     * outro campo qualquer nao pode reescrever um resultado que o usuario ja
     * tinha confirmado antes.
     *
     * @param  array<string, mixed>  $dados
     * @return array<string, mixed>
     */
    private function aplicarResultadoPadrao(array $dados, bool $sempre = false): array
    {
        if (!$sempre && !array_key_exists('resultado', $dados)) {
            return $dados;
        }

        if (!empty($dados['resultado'])) {
            return $dados;
        }

        $dados['resultado'] = !empty($dados['possui_apontamentos_pendencias']) ? 'positiva' : 'indeterminado';

        return $dados;
    }

    /**
     * D4 da spec de certidoes v2: sem vencimento informado/lido, a certidão
     * vence `config('certidoes.validade_padrao_dias')` dias após a emissão,
     * e fica marcada como `vencimento_estimado` -- a tela mostra "estimado"
     * ao lado da data em vez de deixar parecer que veio do documento.
     *
     * Numa ATUALIZAÇÃO PARCIAL (`$sempre = false`, o default), só age quando
     * o payload de fato TOCA numa das duas datas -- editar só `ativa`, por
     * exemplo, não pode reescrever `vencimento_estimado` para `false` por
     * reflexo (apagaria a marca de uma certidão que já estava estimada).
     *
     * Numa CRIAÇÃO ou numa pré-visualização de análise por IA (`$sempre =
     * true`), não há valor anterior a proteger -- e o response precisa
     * SEMPRE trazer as duas chaves (mesmo `null`/`false`), para o front não
     * lidar com um campo que às vezes existe e às vezes não.
     *
     * @param  array<string, mixed>  $dados
     * @return array<string, mixed>
     */
    private function aplicarVencimentoEstimado(array $dados, bool $sempre = false): array
    {
        if (!$sempre && !array_key_exists('data_emissao', $dados) && !array_key_exists('data_vencimento', $dados)) {
            return $dados;
        }

        // Garante as duas chaves no resultado mesmo quando nenhuma das duas
        // veio no payload (criação sem datas, análise sem datas na IA).
        $dados['data_vencimento'] = $dados['data_vencimento'] ?? null;

        $vencimento = $dados['data_vencimento'] ?? null;
        $emissao = $dados['data_emissao'] ?? null;

        if (!empty($vencimento)) {
            $dados['vencimento_estimado'] = false;
            return $dados;
        }

        if (!empty($emissao)) {
            $dias = (int) config('certidoes.validade_padrao_dias', 30);
            $dados['data_vencimento'] = \Carbon\Carbon::parse($emissao)->addDays($dias)->toDateString();
            $dados['vencimento_estimado'] = true;
            return $dados;
        }

        $dados['vencimento_estimado'] = false;

        return $dados;
    }

    /**
     * Os envolvidos distintos da empresa, para virar seletor na tela.
     *
     * `nome_envolvidos` é texto livre, e a convenção " | " (espaço pipe
     * espaço) para separar vários nomes só existia no prompt da IA -- nenhum
     * código fazia o split. É ele que acontece aqui. Nome digitado à mão fora
     * da convenção entra na lista como veio: a lista é um atalho para o
     * filtro por correspondência parcial, não um cadastro.
     */
    public function envolvidos(Request $request)
    {
        try {
            $empresaId = $this->getEmpresaId($request);

            if (!$empresaId) {
                return response()->json(['message' => 'Empresa não identificada'], 400);
            }

            if (!PermissaoService::pode($request->user(), $empresaId, 'certidoes.visualizar')) {
                return response()->json(['message' => 'Sem permissão para visualizar certidões'], 403);
            }

            $distintos = [];
            Certidao::where('empresa_id', $empresaId)
                ->whereNotNull('nome_envolvidos')
                ->where('nome_envolvidos', '!=', '')
                ->orderBy('id')
                ->pluck('nome_envolvidos')
                ->each(function ($texto) use (&$distintos) {
                    foreach (preg_split('/\s*\|\s*/u', (string) $texto) as $parte) {
                        $nome = trim((string) preg_replace('/\s+/u', ' ', $parte));
                        if ($nome === '') {
                            continue;
                        }
                        // Dedup insensível a caixa: o mesmo CNPJ digitado em
                        // maiúsculas numa certidão e em minúsculas na outra é
                        // um envolvido só para quem lê o seletor.
                        $chave = mb_strtolower($nome, 'UTF-8');
                        if (!array_key_exists($chave, $distintos)) {
                            $distintos[$chave] = $nome;
                        }
                    }
                });

            ksort($distintos, SORT_NATURAL | SORT_FLAG_CASE);

            return response()->json(array_slice(array_values($distintos), 0, self::ENVOLVIDOS_LIMITE));
        } catch (\Exception $e) {
            Log::error('Erro ao listar envolvidos de certidões: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao carregar envolvidos'], 500);
        }
    }

    /**
     * Os titulares (Partes) que têm ao menos uma certidão, com a contagem --
     * D5. Substitui `envolvidos` (texto livre) como seletor da tela; o
     * endpoint antigo continua existindo (D5: "não quebrar links").
     */
    public function titulares(Request $request)
    {
        try {
            $empresaId = $this->getEmpresaId($request);

            if (!$empresaId) {
                return response()->json(['message' => 'Empresa não identificada'], 400);
            }

            if (!PermissaoService::pode($request->user(), $empresaId, 'certidoes.visualizar')) {
                return response()->json(['message' => 'Sem permissão para visualizar certidões'], 403);
            }

            $contagens = Certidao::where('empresa_id', $empresaId)
                ->whereNotNull('parte_id')
                ->selectRaw('parte_id, COUNT(*) as total')
                ->groupBy('parte_id')
                ->get();

            $partes = Parte::whereIn('id', $contagens->pluck('parte_id'))->get()->keyBy('id');

            $titulares = $contagens
                ->map(function ($linha) use ($partes) {
                    $parte = $partes->get($linha->parte_id);

                    return [
                        'id' => $linha->parte_id,
                        'nome' => $parte?->nomeExibicao() ?? 'Parte removida',
                        'documento' => $parte?->documento,
                        'tipo' => $parte?->tipo,
                        'total' => (int) $linha->total,
                    ];
                })
                ->sortBy('nome', SORT_NATURAL | SORT_FLAG_CASE)
                ->values();

            $semTitular = Certidao::where('empresa_id', $empresaId)->whereNull('parte_id')->count();

            return response()->json([
                'titulares' => $titulares,
                'sem_titular' => $semTitular,
            ]);
        } catch (\Exception $e) {
            Log::error('Erro ao listar titulares de certidões: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao carregar titulares'], 500);
        }
    }

    /**
     * Cria (ou reaproveita) a Parte de um titular lido pela IA -- D2/D5.
     * A tela oferece isso quando o titular extraído não casou com nenhuma
     * Parte existente; body: `{nome, tipo, documento}`.
     */
    public function criarTitular(Request $request)
    {
        try {
            $empresaId = $this->getEmpresaId($request);

            if (!$empresaId) {
                return response()->json(['message' => 'Empresa não identificada'], 400);
            }

            if (!PermissaoService::pode($request->user(), $empresaId, 'certidoes.editar')) {
                return response()->json(['message' => 'Sem permissão para criar titular'], 403);
            }

            $validated = $request->validate([
                'nome' => 'nullable|string|max:255',
                'tipo' => 'required|in:pf,pj',
                'documento' => 'nullable|string|max:32',
            ]);

            $resolver = new TitularResolver();
            $resolvido = $resolver->resolver(
                $empresaId,
                $validated['nome'] ?? null,
                $validated['documento'] ?? null,
                $validated['tipo']
            );

            if ($resolvido->parte) {
                return response()->json([
                    'parte' => $this->serializarParteTitular($resolvido->parte),
                    'criada' => false,
                ]);
            }

            // O documento pode não ter decidido o tipo (ex.: sem nenhum
            // dígito válido) -- o tipo do BODY, que o usuário escolheu na
            // tela, é quem manda na criação.
            $paraGravar = $resolvido->tipo
                ? $resolvido
                : new ResultadoTitular(null, $resolvido->documentoNormalizado, $validated['tipo'], $resolvido->nomeLimpo, null);

            $parte = $resolver->criarParte($empresaId, $paraGravar);

            return response()->json([
                'parte' => $this->serializarParteTitular($parte),
                'criada' => true,
            ], 201);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json(['message' => 'Dados inválidos', 'errors' => $e->errors()], 422);
        } catch (\Exception $e) {
            Log::error('Erro ao criar titular de certidão: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao criar titular. Tente novamente.'], 500);
        }
    }

    /** O formato `{id, nome, documento, tipo}` que a API de titulares promete. */
    private function serializarParteTitular(Parte $parte): array
    {
        return [
            'id' => $parte->id,
            'nome' => $parte->nomeExibicao(),
            'documento' => $parte->documento,
            'tipo' => $parte->tipo,
        ];
    }

    /**
     * O arquivo da certidão, INLINE (D6) -- para a tela mostrar num painel
     * sem forçar download. Escopado à empresa do contexto: uma certidão de
     * OUTRA empresa nem aparece (404), mesmo pra quem está autenticado --
     * mesmo padrão que os demais endpoints de certidões, só que aqui a
     * checagem de empresa acontece ANTES de decidir entre 403 (sem
     * permissão) e 404 (não existe pra você), pra não revelar que o id
     * existe em outra empresa.
     */
    public function arquivo(Request $request, $id)
    {
        try {
            $empresaId = $this->getEmpresaId($request);

            if (!$empresaId) {
                return response()->json(['message' => 'Empresa não identificada'], 400);
            }

            $certidao = Certidao::where('empresa_id', $empresaId)->find($id);

            if (!$certidao) {
                return response()->json(['message' => 'Certidão não encontrada'], 404);
            }

            if (!PermissaoService::pode($request->user(), $empresaId, 'certidoes.visualizar')) {
                return response()->json(['message' => 'Sem permissão para visualizar esta certidão'], 403);
            }

            if (!$certidao->anexo) {
                return response()->json(['message' => 'Certidão não possui anexo'], 404);
            }

            $path = $this->pathRelativoDoAnexo($certidao->anexo);

            if ($path === null || !Storage::disk('public')->exists($path)) {
                return response()->json(['message' => 'Arquivo não encontrado no servidor'], 404);
            }

            $mime = Storage::disk('public')->mimeType($path) ?: 'application/octet-stream';

            return response()->file(Storage::disk('public')->path($path), [
                'Content-Type' => $mime,
                'Content-Disposition' => 'inline; filename="' . basename($path) . '"',
            ]);
        } catch (\Exception $e) {
            Log::error('Erro ao exibir arquivo de certidão: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao carregar arquivo'], 500);
        }
    }

    /**
     * O path relativo do disco `public` a partir da URL guardada em `anexo`
     * (sempre `asset('storage/...')`, ver `uploadAnexo`) -- SEM travessia de
     * diretório. Extrai o que vem depois de "storage/" (não depende do host
     * bater com o APP_URL atual) e recusa qualquer segmento "." ou "..".
     */
    private function pathRelativoDoAnexo(string $anexoUrl): ?string
    {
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

        return $relativo;
    }

    /**
     * Os cards do topo -- totais do MESMO recorte que a lista mostra, sem
     * paginação. Repetir os filtros aqui a mão era o que fazia o card
     * discordar da tela no primeiro filtro novo; agora os dois saem de
     * `consultaDaListagem`.
     */
    public function stats(Request $request)
    {
        try {
            $empresaId = $this->getEmpresaId($request);
            if (!$empresaId) {
                return response()->json(['message' => 'Empresa não identificada'], 400);
            }
            if (!PermissaoService::pode($request->user(), $empresaId, 'certidoes.visualizar')) {
                return response()->json(['message' => 'Sem permissão'], 403);
            }

            $base = $this->consultaDaListagem($request, $empresaId);

            $hoje = now()->toDateString();
            $em30Dias = now()->addDays(30)->toDateString();

            return response()->json([
                'total' => (clone $base)->count(),
                'ativas' => (clone $base)->where('ativa', true)->count(),
                'inativas' => (clone $base)->where('ativa', false)->count(),
                'vencidas' => (clone $base)->whereDate('data_vencimento', '<', $hoje)->count(),
                'proximas_vencimento' => (clone $base)
                    ->whereDate('data_vencimento', '>=', $hoje)
                    ->whereDate('data_vencimento', '<=', $em30Dias)
                    ->count(),
                // A MESMA contagem do selo da lista (apontamento filho de
                // verdade), não a flag `possui_apontamentos_pendencias`: o
                // card contava uma coisa e o selo mostrava outra.
                'com_apontamentos' => (clone $base)->has('apontamentos')->count(),
            ]);
        } catch (\Exception $e) {
            Log::error('Erro ao calcular stats de certidões: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao calcular estatísticas'], 500);
        }
    }

    /**
     * Criar nova certidão
     */
    public function store(Request $request)
    {
        $empresaId = $this->getEmpresaId($request);

        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        if (!PermissaoService::pode($request->user(), $empresaId, 'certidoes.cadastrar')) {
            return response()->json(['message' => 'Sem permissão para criar certidões'], 403);
        }

        $validated = $request->validate([
            'nome' => 'required|string|max:255',
            'categoria' => 'nullable|string|max:255',
            'categoria_id' => 'nullable|integer|exists:certidao_categorias,id',
            'orgao_emissor' => 'nullable|string|max:255',
            'nome_envolvidos' => 'nullable|string|max:5000',
            'parte_id' => 'nullable|integer|exists:partes,id',
            'data_emissao' => 'nullable|date',
            'data_vencimento' => 'nullable|date|after_or_equal:data_emissao',
            'certidao_ativa_monitoramento' => 'boolean',
            'possui_apontamentos_pendencias' => 'boolean',
            'resultado' => 'nullable|in:negativa,positiva,positiva_efeito_negativa,indeterminado',
            'ativa' => 'boolean',
        ]);

        if (!empty($validated['parte_id']) && !$this->parteDaEmpresa($validated['parte_id'], $empresaId)) {
            return response()->json(['message' => 'A parte informada não pertence a esta empresa.'], 422);
        }

        if (!empty($validated['categoria_id']) && !$this->categoriaDaEmpresa($validated['categoria_id'], $empresaId)) {
            return response()->json(['message' => 'O tipo informado não pertence a esta empresa.'], 422);
        }

        // Criação: sempre, sem gate -- não há valor anterior a proteger.
        $validated = $this->aplicarVencimentoEstimado($validated, sempre: true);
        $validated = $this->aplicarResultadoPadrao($validated, sempre: true);

        try {
            $certidao = DB::transaction(function () use ($validated, $empresaId) {
                // C1 da spec v3: `categoria_id` (o tipo, quando o front ja
                // manda o id do catalogo) tem prioridade; sem ele, cai no
                // casamento por NOME do legado (v2), que cria a categoria se
                // precisar.
                $categoriaId = $validated['categoria_id']
                    ?? $this->categoriaIdPorNome($empresaId, $validated['categoria'] ?? null);

                $certidao = Certidao::create([
                    ...$validated,
                    'empresa_id' => $empresaId,
                    'categoria_id' => $categoriaId,
                    'certidao_ativa_monitoramento' => $validated['certidao_ativa_monitoramento'] ?? false,
                    'possui_apontamentos_pendencias' => $validated['possui_apontamentos_pendencias'] ?? false,
                    'ativa' => $validated['ativa'] ?? true,
                ]);

                // C3: a nova certidao pode substituir a vigente do mesmo
                // titular+tipo.
                (new VigenciaCertidoes())->aplicarSubstituicao($certidao);

                return $certidao;
            });

            return response()->json([
                'message' => 'Certidão criada com sucesso!',
                'certidao' => $certidao->fresh(['apontamentos', 'parte', 'categoriaRelation'])
            ], 201);
        } catch (\Exception $e) {
            Log::error('Erro ao criar certidão: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao criar certidão. Tente novamente.'], 500);
        }
    }

    /**
     * Exibir uma certidão
     */
    public function show(Request $request, $id)
    {
        try {
            $certidao = Certidao::with(['apontamentos', 'parte', 'categoriaRelation'])->findOrFail($id);

            if (!PermissaoService::pode($request->user(), $certidao->empresa_id, 'certidoes.visualizar')) {
                return response()->json(['message' => 'Sem permissão para visualizar esta certidão'], 403);
            }

            return response()->json($certidao);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['message' => 'Certidão não encontrada'], 404);
        } catch (\Exception $e) {
            Log::error('Erro ao buscar certidão: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao buscar certidão'], 500);
        }
    }

    /**
     * Atualizar certidão
     */
    public function update(Request $request, $id)
    {
        try {
            $certidao = Certidao::findOrFail($id);

            if (!PermissaoService::pode($request->user(), $certidao->empresa_id, 'certidoes.editar')) {
                return response()->json(['message' => 'Sem permissão para editar esta certidão'], 403);
            }

            $validated = $request->validate([
                'nome' => 'required|string|max:255',
                'categoria' => 'nullable|string|max:255',
                'categoria_id' => 'nullable|integer|exists:certidao_categorias,id',
                'orgao_emissor' => 'nullable|string|max:255',
                'nome_envolvidos' => 'nullable|string|max:5000',
                'parte_id' => 'nullable|integer|exists:partes,id',
                'data_emissao' => 'nullable|date',
                'data_vencimento' => 'nullable|date|after_or_equal:data_emissao',
                'certidao_ativa_monitoramento' => 'boolean',
                'possui_apontamentos_pendencias' => 'boolean',
                'resultado' => 'nullable|in:negativa,positiva,positiva_efeito_negativa,indeterminado',
                'ativa' => 'boolean',
            ]);

            if (!empty($validated['parte_id']) && !$this->parteDaEmpresa($validated['parte_id'], $certidao->empresa_id)) {
                return response()->json(['message' => 'A parte informada não pertence a esta empresa.'], 422);
            }

            if (!empty($validated['categoria_id']) && !$this->categoriaDaEmpresa($validated['categoria_id'], $certidao->empresa_id)) {
                return response()->json(['message' => 'O tipo informado não pertence a esta empresa.'], 422);
            }

            $validated = $this->aplicarVencimentoEstimado($validated);
            $validated = $this->aplicarResultadoPadrao($validated);

            DB::transaction(function () use ($certidao, $validated) {
                // C1 v3: `categoria_id` explicito manda; sem ele, so toca a
                // categoria quando o payload de fato manda `categoria`
                // (texto) -- editar outro campo qualquer nao pode apagar o
                // tipo que a certidao ja tinha.
                if (array_key_exists('categoria_id', $validated) && $validated['categoria_id'] !== null) {
                    // já validado acima.
                } elseif (array_key_exists('categoria', $validated)) {
                    $validated['categoria_id'] = $this->categoriaIdPorNome($certidao->empresa_id, $validated['categoria'] ?? null);
                }

                $certidao->update($validated);

                // C3: a atualizacao pode ter mudado titular/tipo/emissao --
                // reavalia se ela substitui a vigente atual.
                (new VigenciaCertidoes())->aplicarSubstituicao($certidao);
            });

            return response()->json([
                'message' => 'Certidão atualizada com sucesso!',
                'certidao' => $certidao->fresh(['apontamentos', 'parte', 'categoriaRelation'])
            ]);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['message' => 'Certidão não encontrada'], 404);
        } catch (\Exception $e) {
            Log::error('Erro ao atualizar certidão: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao atualizar certidão. Tente novamente.'], 500);
        }
    }

    /**
     * Excluir certidão
     */
    public function destroy(Request $request, $id)
    {
        try {
            $certidao = Certidao::findOrFail($id);

            if (!PermissaoService::pode($request->user(), $certidao->empresa_id, 'certidoes.excluir')) {
                return response()->json(['message' => 'Sem permissão para excluir esta certidão'], 403);
            }

            DB::transaction(function () use ($certidao) {
                // Remover anexo se existir
                if ($certidao->anexo) {
                    $path = str_replace(asset('storage/'), '', $certidao->anexo);
                    $fullPath = storage_path('app/public/' . $path);
                    if (file_exists($fullPath)) {
                        unlink($fullPath);
                    }
                }
                // Apontamentos são excluídos em cascata pelo banco
                $certidao->delete();
            });

            return response()->json(['message' => 'Certidão excluída com sucesso!']);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['message' => 'Certidão não encontrada'], 404);
        } catch (\Exception $e) {
            Log::error('Erro ao excluir certidão: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao excluir certidão. Tente novamente.'], 500);
        }
    }

    /**
     * Excluir certidões em massa
     */
    public function excluirEmMassa(Request $request)
    {
        try {
            $empresaId = $this->getEmpresaId($request);

            if (!$empresaId) {
                return response()->json(['message' => 'Empresa não identificada'], 400);
            }

            if (!PermissaoService::pode($request->user(), $empresaId, 'certidoes.excluir')) {
                return response()->json(['message' => 'Sem permissão para excluir certidões'], 403);
            }

            $validated = $request->validate([
                'ids' => 'required|array|min:1',
                'ids.*' => 'integer|exists:certidoes,id',
            ]);

            $certidoes = Certidao::where('empresa_id', $empresaId)
                ->whereIn('id', $validated['ids'])
                ->get();

            if ($certidoes->isEmpty()) {
                return response()->json(['message' => 'Nenhuma certidão encontrada para exclusão'], 404);
            }

            DB::transaction(function () use ($certidoes) {
                foreach ($certidoes as $certidao) {
                    if ($certidao->anexo) {
                        $path = str_replace(asset('storage/'), '', $certidao->anexo);
                        $fullPath = storage_path('app/public/' . $path);
                        if (file_exists($fullPath)) {
                            unlink($fullPath);
                        }
                    }

                    $certidao->delete();
                }
            });

            $count = $certidoes->count();

            return response()->json([
                'message' => $count . ' certidão(ões) excluída(s) com sucesso!',
                'excluidas' => $count,
            ]);
        } catch (\Exception $e) {
            Log::error('Erro ao excluir certidões em massa: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao excluir certidões. Tente novamente.'], 500);
        }
    }

    /**
     * Upload de anexo
     */
    public function uploadAnexo(Request $request, $id)
    {
        try {
            $certidao = Certidao::findOrFail($id);

            if (!PermissaoService::pode($request->user(), $certidao->empresa_id, 'certidoes.editar')) {
                return response()->json(['message' => 'Sem permissão para editar esta certidão'], 403);
            }

            $request->validate([
                'arquivo' => 'required|file|mimes:pdf,jpg,jpeg,png|max:102400', // 100MB
            ]);

            $arquivo = $request->file('arquivo');

            if (!$arquivo->isValid()) {
                return response()->json(['message' => 'Arquivo inválido ou corrompido'], 422);
            }

            $tamanhoLiquido = $arquivo->getSize() - (int) ($certidao->tamanho_bytes ?? 0);
            if ($tamanhoLiquido > 0) {
                $espaco = (new \App\Services\StorageQuotaService())->verificarEspacoDisponivel($certidao->empresa_id, $tamanhoLiquido);
                if (!$espaco['permitido']) {
                    return response()->json(['message' => $espaco['mensagem']], 422);
                }
            }

            // Remover anexo anterior se existir
            if ($certidao->anexo) {
                $oldPath = str_replace(asset('storage/'), '', $certidao->anexo);
                $fullPath = storage_path('app/public/' . $oldPath);
                if (file_exists($fullPath)) {
                    unlink($fullPath);
                }
            }

            // Gerar nome único
            $extensao = $arquivo->getClientOriginalExtension();
            $nomeArquivo = 'certidao_' . $certidao->id . '_' . time() . '.' . $extensao;

            // Diretório de destino
            $diretorio = 'certidoes/' . $certidao->empresa_id;

            // Salvar arquivo
            $path = $arquivo->storeAs($diretorio, $nomeArquivo, 'public');

            if (!$path) {
                return response()->json(['message' => 'Falha ao salvar arquivo'], 500);
            }

            // Gerar URL completa
            $url = asset('storage/' . $path);

            // C3 da revisão pós-staging: hash do CONTEUDO (sha256), pra
            // "arquivo já cadastrado" (`analisarArquivoComIa`) poder achar
            // esta certidão quando o mesmo PDF for reenviado depois.
            $hashArquivo = @hash_file('sha256', $arquivo->getRealPath()) ?: null;

            // Atualizar certidão
            $certidao->update([
                'anexo' => $url,
                'hash_arquivo' => $hashArquivo,
                'tamanho_bytes' => $arquivo->getSize(),
            ]);

            return response()->json([
                'message' => 'Anexo enviado com sucesso!',
                'url' => $url
            ]);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['message' => 'Certidão não encontrada'], 404);
        } catch (\Exception $e) {
            Log::error('Erro ao enviar anexo: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao enviar anexo. Tente novamente.'], 500);
        }
    }

    /**
     * Remover anexo
     */
    public function removeAnexo(Request $request, $id)
    {
        try {
            $certidao = Certidao::findOrFail($id);

            if (!PermissaoService::pode($request->user(), $certidao->empresa_id, 'certidoes.editar')) {
                return response()->json(['message' => 'Sem permissão para editar esta certidão'], 403);
            }

            if ($certidao->anexo) {
                $path = str_replace(asset('storage/'), '', $certidao->anexo);
                $fullPath = storage_path('app/public/' . $path);
                if (file_exists($fullPath)) {
                    unlink($fullPath);
                }
            }

            $certidao->update(['anexo' => null]);

            return response()->json(['message' => 'Anexo removido com sucesso!']);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['message' => 'Certidão não encontrada'], 404);
        } catch (\Exception $e) {
            Log::error('Erro ao remover anexo: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao remover anexo. Tente novamente.'], 500);
        }
    }

    /**
     * Analisar anexo com IA e extrair dados da certidão
     */
    public function analisarAnexoComIa(Request $request, $id)
    {
        try {
            $certidao = Certidao::findOrFail($id);

            if (!PermissaoService::pode($request->user(), $certidao->empresa_id, 'certidoes.editar')) {
                return response()->json(['message' => 'Sem permissão'], 403);
            }

            if (!$certidao->anexo) {
                return response()->json(['message' => 'Certidão não possui anexo para analisar'], 422);
            }

            // Localizar o arquivo físico
            $relativePath = str_replace(asset('storage/'), '', $certidao->anexo);
            $fullPath = storage_path('app/public/' . $relativePath);

            if (!file_exists($fullPath)) {
                return response()->json(['message' => 'Arquivo anexo não encontrado no servidor'], 404);
            }

            $extension = strtolower(pathinfo($fullPath, PATHINFO_EXTENSION));
            $mimeTypes = [
                'pdf' => 'application/pdf',
                'jpg' => 'image/jpeg',
                'jpeg' => 'image/jpeg',
                'png' => 'image/png',
            ];
            $mimeType = $mimeTypes[$extension] ?? 'application/octet-stream';

            $dados = $this->executarAnaliseIa($fullPath, $mimeType, (int) $certidao->empresa_id, $request->user(), (int) $certidao->id);

            return response()->json([
                'success' => true,
                'dados' => $dados,
            ]);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['message' => 'Certidão não encontrada'], 404);
        } catch (\App\Exceptions\CreditosIaEsgotadosException|\App\Exceptions\ProvedorIaLimiteException $e) {
            throw $e;
        } catch (\RuntimeException $e) {
            Log::warning('IA retornou JSON inválido na análise de certidão', ['erro' => $e->getMessage()]);
            return response()->json([
                'success' => false,
                'message' => 'A IA não conseguiu analisar o documento corretamente. Tente novamente.',
            ], 422);
        } catch (\Throwable $e) {
            Log::error('Erro ao analisar certidão com IA', ['error' => $e->getMessage()]);
            return response()->json([
                'success' => false,
                'message' => 'Erro ao analisar documento: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Analisar arquivo enviado diretamente (sem certidão salva)
     */
    public function analisarArquivoComIa(Request $request)
    {
        try {
            $empresaId = $this->getEmpresaId($request);
            if (!$empresaId) {
                return response()->json(['success' => false, 'message' => 'Empresa não identificada'], 400);
            }

            $request->validate([
                'arquivo' => 'required|file|mimes:pdf,jpg,jpeg,png|max:102400',
            ]);

            $arquivo = $request->file('arquivo');
            $fullPath = $arquivo->getRealPath();
            $mimeType = $arquivo->getMimeType();

            $dados = $this->executarAnaliseIa($fullPath, $mimeType, $empresaId, $request->user());

            return response()->json([
                'success' => true,
                'dados' => $dados,
            ]);
        } catch (\App\Exceptions\CreditosIaEsgotadosException|\App\Exceptions\ProvedorIaLimiteException $e) {
            throw $e;
        } catch (\RuntimeException $e) {
            Log::warning('IA retornou JSON inválido na análise de certidão', ['erro' => $e->getMessage()]);
            return response()->json([
                'success' => false,
                'message' => 'A IA não conseguiu analisar o documento corretamente. Tente novamente.',
            ], 422);
        } catch (\Throwable $e) {
            Log::error('Erro ao analisar arquivo com IA', ['error' => $e->getMessage()]);
            return response()->json([
                'success' => false,
                'message' => 'Erro ao analisar documento: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * O funil único de análise de certidão por IA -- D3. Monta o prompt (com
     * as categorias existentes da empresa), chama a IA através do
     * `IaExecutor` (créditos), decodifica a resposta e devolve os dados já
     * enriquecidos: titular resolvido, categoria casada por nome e o
     * vencimento padrão (D4) quando a certidão não declarar um.
     *
     * `$certidaoIdExcluir`: quando a analise e de um anexo que JA PERTENCE a
     * uma certidao salva (`analisarAnexoComIa`), o hash desse arquivo bate
     * com ele mesmo -- exclui essa certidao da checagem de "ja cadastrada"
     * (C3 da revisao pos-staging) pra nao acusar o proprio registro.
     *
     * @return array<string, mixed>
     */
    private function executarAnaliseIa(string $fullPath, string $mimeType, int $empresaId, $usuario, ?int $certidaoIdExcluir = null): array
    {
        // (b) da semeadura do catalogo (C1 v3): empresa sem NENHUM tipo
        // ganha o catalogo padrao aqui -- a IA precisa da lista pra
        // classificar.
        (new CatalogoTipos())->garantirSeVazio($empresaId);

        $categorias = \App\Models\CertidaoCategoria::where('empresa_id', $empresaId)
            ->where('ativa', true)
            ->orderBy('nome')
            ->pluck('nome')
            ->all();

        $tiposCatalogo = \App\Models\CertidaoCategoria::where('empresa_id', $empresaId)
            ->where('ativa', true)
            ->orderBy('esfera')
            ->orderBy('ordem')
            ->orderBy('nome')
            ->get(['id', 'nome', 'descricao'])
            ->map(fn ($t) => ['id' => $t->id, 'nome' => $t->nome, 'descricao' => (string) $t->descricao])
            ->all();

        $extrator = new ExtracaoCertidaoIa();
        $systemPrompt = $extrator->montarSystemPrompt($categorias, $tiposCatalogo);
        $prompt = $extrator->montarPromptUsuario();

        $resultado = IaExecutor::executar(
            $empresaId, $usuario, 'analisar_arquivo',
            fn (AiService $s) => $s->analisarDocumento($fullPath, $mimeType, $prompt, $systemPrompt)
        )->texto;

        $dados = $extrator->processarResposta($resultado);

        // C3 da revisao pos-staging: hash do CONTEUDO do arquivo enviado,
        // pra "ja cadastrada" (ver `enriquecerAnaliseComTitular`) comparar
        // contra o `hash_arquivo` dos anexos da mesma empresa. `false` (sem
        // conseguir ler o arquivo -- caso raro) vira null: sem hash, a
        // checagem so nao acha duplicata nenhuma, nunca quebra a analise.
        $hashArquivo = @hash_file('sha256', $fullPath) ?: null;

        return $this->enriquecerAnaliseComTitular($dados, $empresaId, $hashArquivo, $certidaoIdExcluir);
    }

    /**
     * Enriquece o JSON bruto da IA com o que a tabela de API promete
     * (`titular`, `categoria_id`, `vencimento_estimado`) -- ver D3/D4/D5.
     *
     * `nome_envolvidos` também sai preenchido aqui, com a MESMA convenção
     * "NOME CNPJ/CPF ... | outro envolvido" de antes (D1: "nome_envolvidos
     * continua existindo como texto lido do documento, bruto, só leitura").
     * Isso não está na tabela de API da spec -- é uma adição para o campo
     * de texto livre continuar populado sem o front ter que remontá-lo; se
     * o front não usar, não há problema em ignorar a chave.
     *
     * `$hashArquivo`/`$certidaoIdExcluir`: ver `executarAnaliseIa`.
     *
     * @param  array<string, mixed>  $dados
     * @return array<string, mixed>
     */
    private function enriquecerAnaliseComTitular(array $dados, int $empresaId, ?string $hashArquivo = null, ?int $certidaoIdExcluir = null): array
    {
        $titularBruto = is_array($dados['titular'] ?? null) ? $dados['titular'] : null;

        $resolver = new TitularResolver();
        $resolvido = $resolver->resolver(
            $empresaId,
            $titularBruto['nome'] ?? null,
            $titularBruto['documento'] ?? null,
            $titularBruto['tipo'] ?? null
        );

        // Quando o resolvedor casou uma Parte (por documento OU por nome --
        // ver `TitularResolver`), a resposta usa o que ESTA CADASTRADO nela
        // (nome de exibicao + documento completo), nao o que a IA leu bruto.
        // Sem isso, uma parte casada pela RAIZ do documento (ex.: certidao
        // estadual que so traz "12.081.176", sem o CNPJ inteiro) mas com
        // `titular.nome` vindo null da IA aparecia como "sem titular" na
        // tela, mesmo com `parte_id` preenchido. `documento_lido` preserva
        // o que a IA de fato leu no papel, sempre.
        if ($resolvido->parte !== null) {
            $nomeResposta = $resolvido->parte->nomeExibicao();
            $documentoResposta = $resolvido->parte->documento;
        } else {
            $nomeResposta = $resolvido->nomeLimpo !== '' ? $resolvido->nomeLimpo : ($titularBruto['nome'] ?? null);
            $documentoResposta = $resolvido->documentoNormalizado;
        }

        $titularResposta = [
            'nome' => $nomeResposta,
            'tipo' => $resolvido->tipo,
            'documento' => $documentoResposta,
            'documento_lido' => $titularBruto['documento'] ?? null,
            'parte_id' => $resolvido->parte?->id,
            'criterio' => $resolvido->criterio,
        ];
        $dados['titular'] = $titularResposta;

        $outros = is_array($dados['outros_envolvidos'] ?? null) ? $dados['outros_envolvidos'] : [];
        $dados['outros_envolvidos'] = array_values(array_filter(
            $outros,
            fn ($v) => is_string($v) && trim($v) !== ''
        ));

        $dados['categoria_sugerida'] = $dados['categoria_sugerida'] ?? null;
        $dados['categoria_id'] = $this->casarCategoriaPorNome($empresaId, $dados['categoria_sugerida']);

        // C1/v3: `tipo_id` -- a IA recebeu o catalogo e devolveu o id (ou
        // null); valida que e desta empresa, e sem isso (ou invalido) cai no
        // classificador por palavras-chave, sem gastar IA de novo.
        $tipoId = $this->resolverTipoId($dados, $empresaId);
        if ($tipoId !== null) {
            $dados['categoria_id'] = $tipoId; // mesma tabela/id do catalogo -- compatibilidade com o campo legado.
        }
        $dados['tipo_id'] = $tipoId;

        // C2/v3: resultado -- a IA devolve direto; invalido/ausente cai na
        // regra legada (possui_apontamentos).
        $dados['resultado'] = $this->resolverResultadoIa($dados);

        // C3/v3: a vigente do mesmo titular+tipo que esta certidao (se
        // salva) substituiria -- so quando ela REALMENTE substituiria (C4 da
        // revisao pos-staging: mesma regra de `VigenciaCertidoes::substitui()`,
        // nao so "existe uma vigente").
        $dados['substituira'] = $this->resolverSubstituira($empresaId, $resolvido->parte?->id, $tipoId, $dados['data_emissao'] ?? null);

        // C3 da revisao pos-staging: o MESMO arquivo (sha256) ja anexado a
        // outra certidao desta empresa -- reenvio por engano no lote. Quando
        // acha, `substituira` nao faz sentido (nao ha por que "substituir"
        // por ela mesma), entao zera.
        $dados['ja_cadastrada'] = $this->resolverJaCadastrada($empresaId, $hashArquivo, $certidaoIdExcluir);
        if ($dados['ja_cadastrada'] !== null) {
            $dados['substituira'] = null;
        }

        $dados['nome_envolvidos'] = $this->montarNomeEnvolvidosBruto($titularBruto, $titularResposta, $dados['outros_envolvidos']);

        // Pré-visualização (nada gravado ainda): sempre, sem gate.
        return $this->aplicarVencimentoEstimado($dados, sempre: true);
    }

    /**
     * O `tipo_id` do catalogo (C1/v3) para uma resposta de IA -- valida que o
     * id devolvido pertence à empresa; sem id valido, classifica pelo `nome`
     * extraido usando as palavras-chave do catalogo (sem IA).
     *
     * @param  array<string, mixed>  $dados
     */
    private function resolverTipoId(array $dados, int $empresaId): ?int
    {
        $tipoIdIa = $dados['tipo_id'] ?? null;
        if (is_numeric($tipoIdIa) && $this->categoriaDaEmpresa((int) $tipoIdIa, $empresaId)) {
            return (int) $tipoIdIa;
        }

        $tipos = \App\Models\CertidaoCategoria::where('empresa_id', $empresaId)->where('ativa', true)->get();

        return (new ClassificadorTipo())->classificar($dados['nome'] ?? null, $tipos)?->id;
    }

    /**
     * O `resultado` (C2/v3) de uma resposta de IA -- usa o valor devolvido
     * quando e um dos validos; senao cai na regra legada
     * (`possui_apontamentos` -> positiva/indeterminado).
     *
     * @param  array<string, mixed>  $dados
     */
    private function resolverResultadoIa(array $dados): string
    {
        $validos = ['negativa', 'positiva', 'positiva_efeito_negativa', 'indeterminado'];
        $resultado = $dados['resultado'] ?? null;

        if (is_string($resultado) && in_array($resultado, $validos, true)) {
            return $resultado;
        }

        return !empty($dados['possui_apontamentos']) ? 'positiva' : 'indeterminado';
    }

    /**
     * A certidao vigente do mesmo titular+tipo que esta certidao REALMENTE
     * substituiria (C3, alinhado com C4 da revisao pos-staging) -- null sem
     * titular resolvido, sem tipo, sem vigente nenhuma ainda, OU quando a
     * vigente encontrada nao seria de fato substituida por esta (mesma regra
     * de `VigenciaCertidoes::substitui()`: so quando a nova e mais recente,
     * data_emissao estritamente maior ou igual -- nunca quando e mais
     * antiga). Antes desta revisao, o metodo devolvia a vigente so por ela
     * EXISTIR, sem checar a data -- uma certidao mais antiga (ou o proprio
     * arquivo já cadastrado, reenviado no lote) aparecia como "vai
     * substituir a vigente" mesmo quando na verdade nao substituiria nada.
     *
     * @return array{certidao_id: int, data_emissao: ?string}|null
     */
    private function resolverSubstituira(int $empresaId, ?int $parteId, ?int $tipoId, ?string $novaDataEmissao): ?array
    {
        if ($parteId === null || $tipoId === null) {
            return null;
        }

        $vigente = Certidao::where('empresa_id', $empresaId)
            ->where('parte_id', $parteId)
            ->where('categoria_id', $tipoId)
            ->whereNull('substituida_por_id')
            ->first();

        if ($vigente === null) {
            return null;
        }

        $novaCandidata = new Certidao(['data_emissao' => $novaDataEmissao]);

        if (!(new VigenciaCertidoes())->substitui($novaCandidata, $vigente)) {
            return null;
        }

        return ['certidao_id' => $vigente->id, 'data_emissao' => $vigente->data_emissao?->toDateString()];
    }

    /**
     * O arquivo (mesmo sha256) ja anexado a OUTRA certidao desta empresa --
     * C3 da revisao pos-staging: no lote, o usuario pode reenviar por engano
     * um arquivo que ja existe (mesmo conteudo), e sem esta checagem isso
     * aparecia como "substituira a vigente" (substituir por ela mesma).
     * `$certidaoIdExcluir` tira a PROPRIA certidao da busca -- necessario
     * quando quem chama e `analisarAnexoComIa` (reanalisar o anexo de uma
     * certidao ja salva: o hash dela bate com ela mesma).
     *
     * @return array{certidao_id: int, nome: string, data_emissao: ?string, titular_nome: ?string}|null
     */
    private function resolverJaCadastrada(int $empresaId, ?string $hashArquivo, ?int $certidaoIdExcluir): ?array
    {
        if ($hashArquivo === null) {
            return null;
        }

        $existente = Certidao::where('empresa_id', $empresaId)
            ->where('hash_arquivo', $hashArquivo)
            ->when($certidaoIdExcluir !== null, fn ($q) => $q->where('id', '!=', $certidaoIdExcluir))
            ->orderByDesc('id')
            ->first();

        if ($existente === null) {
            return null;
        }

        return [
            'certidao_id' => $existente->id,
            'nome' => $existente->nome,
            'data_emissao' => $existente->data_emissao?->toDateString(),
            'titular_nome' => $existente->parte?->nomeExibicao(),
        ];
    }

    /** `categoria_sugerida` (texto livre da IA) casada por NOME, sem diferenciar caixa, com uma categoria ativa da empresa. */
    private function casarCategoriaPorNome(int $empresaId, ?string $nomeSugerido): ?int
    {
        if (!$nomeSugerido) {
            return null;
        }

        $alvo = mb_strtolower(trim($nomeSugerido), 'UTF-8');

        $categoria = \App\Models\CertidaoCategoria::where('empresa_id', $empresaId)
            ->where('ativa', true)
            ->get()
            ->first(fn ($c) => mb_strtolower(trim((string) $c->nome), 'UTF-8') === $alvo);

        return $categoria?->id;
    }

    /**
     * Reconstrói o texto bruto "NOME CNPJ/CPF ... | outro envolvido" a
     * partir do titular estruturado -- ver `enriquecerAnaliseComTitular`.
     *
     * @param  array<string, mixed>|null  $titularBruto  o que a IA devolveu, antes do resolvedor
     * @param  array<string, mixed>  $titularResolvido  depois do `TitularResolver`
     * @param  array<int, string>  $outros
     */
    private function montarNomeEnvolvidosBruto(?array $titularBruto, array $titularResolvido, array $outros): ?string
    {
        $segmentos = [];

        $nome = $titularBruto['nome'] ?? $titularResolvido['nome'] ?? null;
        if (is_string($nome) && trim($nome) !== '') {
            $segmento = trim($nome);
            $tipo = $titularBruto['tipo'] ?? $titularResolvido['tipo'] ?? null;
            $digitos = TitularResolver::normalizarDocumento($titularBruto['documento'] ?? null);

            if (strlen($digitos) === 11 && $tipo === 'pf') {
                $segmento .= ' CPF ' . TitularResolver::mascararCpf($digitos);
            } elseif (strlen($digitos) === 14) {
                $segmento .= ' CNPJ ' . TitularResolver::mascararCnpj($digitos);
            } elseif (strlen($digitos) === 8) {
                $segmento .= ' CNPJ ' . TitularResolver::mascararRaiz($digitos);
            }

            $segmentos[] = $segmento;
        }

        foreach ($outros as $envolvido) {
            if (is_string($envolvido) && trim($envolvido) !== '') {
                $segmentos[] = trim($envolvido);
            }
        }

        return count($segmentos) > 0 ? implode(' | ', $segmentos) : null;
    }

    // ========== APONTAMENTOS ==========

    /**
     * Listar apontamentos de uma certidão
     */
    public function listarApontamentos(Request $request, $certidaoId)
    {
        try {
            $certidao = Certidao::findOrFail($certidaoId);

            if (!PermissaoService::pode($request->user(), $certidao->empresa_id, 'certidoes.visualizar')) {
                return response()->json(['message' => 'Sem permissão para visualizar apontamentos'], 403);
            }

            $apontamentos = CertidaoApontamento::where('certidao_id', $certidaoId)
                ->orderBy('created_at', 'desc')
                ->get();

            return response()->json($apontamentos);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['message' => 'Certidão não encontrada'], 404);
        } catch (\Exception $e) {
            Log::error('Erro ao listar apontamentos: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao carregar apontamentos'], 500);
        }
    }

    /**
     * Criar apontamento
     */
    public function criarApontamento(Request $request, $certidaoId)
    {
        try {
            $certidao = Certidao::findOrFail($certidaoId);

            if (!PermissaoService::pode($request->user(), $certidao->empresa_id, 'certidoes.editar')) {
                return response()->json(['message' => 'Sem permissão para adicionar apontamentos'], 403);
            }

            $validated = $request->validate([
                'nome' => 'required|string|max:255',
                'descricao_apontamento' => 'nullable|string',
                'gravidade' => 'nullable|in:leve,medio,grave',
            ]);

            $apontamento = DB::transaction(function () use ($validated, $certidao) {
                $apontamento = CertidaoApontamento::create([
                    'empresa_id' => $certidao->empresa_id,
                    'certidao_id' => $certidao->id,
                    'nome' => $validated['nome'],
                    'descricao_apontamento' => $validated['descricao_apontamento'] ?? null,
                    'gravidade' => $validated['gravidade'] ?? 'leve',
                ]);

                // Atualizar flag na certidão
                $certidao->update(['possui_apontamentos_pendencias' => true]);

                return $apontamento;
            });

            return response()->json([
                'message' => 'Apontamento adicionado com sucesso!',
                'apontamento' => $apontamento
            ], 201);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['message' => 'Certidão não encontrada'], 404);
        } catch (\Exception $e) {
            Log::error('Erro ao criar apontamento: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao criar apontamento. Tente novamente.'], 500);
        }
    }

    /**
     * Atualizar apontamento
     */
    public function atualizarApontamento(Request $request, $certidaoId, $apontamentoId)
    {
        try {
            $certidao = Certidao::findOrFail($certidaoId);

            if (!PermissaoService::pode($request->user(), $certidao->empresa_id, 'certidoes.editar')) {
                return response()->json(['message' => 'Sem permissão para editar apontamentos'], 403);
            }

            $apontamento = CertidaoApontamento::where('certidao_id', $certidaoId)
                ->where('id', $apontamentoId)
                ->firstOrFail();

            $validated = $request->validate([
                'nome' => 'required|string|max:255',
                'descricao_apontamento' => 'nullable|string',
                'gravidade' => 'nullable|in:leve,medio,grave',
            ]);

            DB::transaction(function () use ($apontamento, $validated) {
                $apontamento->update($validated);
            });

            return response()->json([
                'message' => 'Apontamento atualizado com sucesso!',
                'apontamento' => $apontamento->fresh()
            ]);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['message' => 'Apontamento não encontrado'], 404);
        } catch (\Exception $e) {
            Log::error('Erro ao atualizar apontamento: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao atualizar apontamento. Tente novamente.'], 500);
        }
    }

    /**
     * Excluir apontamento
     */
    public function excluirApontamento(Request $request, $certidaoId, $apontamentoId)
    {
        try {
            $certidao = Certidao::findOrFail($certidaoId);

            if (!PermissaoService::pode($request->user(), $certidao->empresa_id, 'certidoes.editar')) {
                return response()->json(['message' => 'Sem permissão para excluir apontamentos'], 403);
            }

            $apontamento = CertidaoApontamento::where('certidao_id', $certidaoId)
                ->where('id', $apontamentoId)
                ->firstOrFail();

            DB::transaction(function () use ($apontamento, $certidao) {
                $apontamento->delete();

                // Verificar se ainda existem apontamentos
                $countApontamentos = CertidaoApontamento::where('certidao_id', $certidao->id)->count();
                if ($countApontamentos === 0) {
                    $certidao->update(['possui_apontamentos_pendencias' => false]);
                }
            });

            return response()->json(['message' => 'Apontamento excluído com sucesso!']);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['message' => 'Apontamento não encontrado'], 404);
        } catch (\Exception $e) {
            Log::error('Erro ao excluir apontamento: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao excluir apontamento. Tente novamente.'], 500);
        }
    }

    /**
     * Listar categorias distintas
     */
    public function categorias(Request $request)
    {
        try {
            $empresaId = $this->getEmpresaId($request);

            if (!$empresaId) {
                return response()->json(['message' => 'Empresa não identificada'], 400);
            }

            // Buscar categorias cadastradas na nova tabela
            $categorias = \App\Models\CertidaoCategoria::where('empresa_id', $empresaId)
                ->where('ativa', true)
                ->orderBy('nome')
                ->get(['id', 'nome']);

            return response()->json($categorias);
        } catch (\Exception $e) {
            Log::error('Erro ao listar categorias: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao carregar categorias'], 500);
        }
    }

    /**
     * Download em lote de anexos (ZIP)
     */
    public function downloadLote(Request $request)
    {
        try {
            $empresaId = $this->getEmpresaId($request);

            if (!$empresaId) {
                return response()->json(['message' => 'Empresa não identificada'], 400);
            }

            if (!PermissaoService::pode($request->user(), $empresaId, 'certidoes.visualizar')) {
                return response()->json(['message' => 'Sem permissão para baixar certidões'], 403);
            }

            $validated = $request->validate([
                'ids' => 'required|array|min:1',
                'ids.*' => 'integer|exists:certidoes,id',
            ]);

            // Buscar certidões com anexo da empresa
            $certidoes = Certidao::where('empresa_id', $empresaId)
                ->whereIn('id', $validated['ids'])
                ->whereNotNull('anexo')
                ->where('anexo', '!=', '')
                ->get();

            if ($certidoes->isEmpty()) {
                return response()->json(['message' => 'Nenhuma certidão com anexo encontrada'], 404);
            }

            // Criar arquivo ZIP temporário
            $zipFileName = 'certidoes_' . date('Y-m-d_H-i-s') . '.zip';
            $zipPath = storage_path('app/temp/' . $zipFileName);

            // Garantir que o diretório temp existe
            if (!file_exists(storage_path('app/temp'))) {
                mkdir(storage_path('app/temp'), 0755, true);
            }

            $zip = new \ZipArchive();
            if ($zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
                return response()->json(['message' => 'Erro ao criar arquivo ZIP'], 500);
            }

            $arquivosAdicionados = 0;
            foreach ($certidoes as $certidao) {
                // Extrair caminho do arquivo a partir da URL
                $anexoUrl = $certidao->anexo;

                // Remover a parte da URL base para obter o caminho relativo
                $relativePath = preg_replace('/^https?:\/\/[^\/]+\/storage\//', '', $anexoUrl);
                $fullPath = storage_path('app/public/' . $relativePath);

                if (file_exists($fullPath)) {
                    // Nome do arquivo no ZIP: categoria_nome_id.ext
                    $extensao = pathinfo($fullPath, PATHINFO_EXTENSION);
                    $categoria = $this->nomeArquivoZip($certidao->categoria ?: 'Sem categoria', 'SemCategoria', 45);
                    $nome = $this->nomeArquivoZip($certidao->nome ?: 'Certidao', 'Certidao', 120);
                    $nomeNoZip = "{$categoria}_{$nome}_{$certidao->id}.{$extensao}";

                    $zip->addFile($fullPath, $nomeNoZip);
                    $arquivosAdicionados++;
                }
            }

            $zip->close();

            if ($arquivosAdicionados === 0) {
                // Remover ZIP vazio
                if (file_exists($zipPath)) {
                    unlink($zipPath);
                }
                return response()->json(['message' => 'Nenhum arquivo encontrado para download'], 404);
            }

            // Retornar download e deletar após envio
            return response()->download($zipPath, $zipFileName)->deleteFileAfterSend(true);

        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json(['message' => 'Dados inválidos', 'errors' => $e->errors()], 422);
        } catch (\Exception $e) {
            Log::error('Erro ao criar ZIP de certidões: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao gerar download. Tente novamente.'], 500);
        }
    }

    /**
     * Relatório de certidões -- o MESMO recorte da tela, com teto.
     *
     * Antes este método fazia `where('empresa_id')->get()` e mais nada: o
     * usuário filtrava a lista, clicava em "Relatório PDF" e recebia a
     * empresa inteira de volta, sem limite de linhas. Agora a fonte das
     * linhas é `consultaDaListagem`, os filtros aplicados saem impressos no
     * cabeçalho (quem recebe o PDF por e-mail precisa saber que recorte está
     * lendo) e o teto é RELATORIO_LIMITE_LINHAS.
     *
     * `formato=json` devolve o mesmo material em JSON -- é o que permite
     * conferir o recorte sem abrir o PDF, e o que o front usaria para um
     * "Exportar" em planilha. As linhas são montadas UMA vez
     * (`linhaDoRelatorio`): PDF e JSON não podem discordar.
     */
    public function relatorioPdf(Request $request)
    {
        $empresaId = $this->getEmpresaId($request);

        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        if (!PermissaoService::pode($request->user(), $empresaId, 'certidoes.visualizar')) {
            return response()->json(['message' => 'Sem permissão'], 403);
        }

        $empresa = \App\Models\Empresa::findOrFail($empresaId);
        $consulta = $this->consultaDaListagem($request, $empresaId);

        $total = (clone $consulta)->count();
        $linhas = (clone $consulta)
            ->limit(self::RELATORIO_LIMITE_LINHAS)
            ->get()
            ->map(fn (Certidao $c) => $this->linhaDoRelatorio($c))
            ->values()
            ->all();

        $dados = [
            'empresa' => $empresa,
            'gerado_em' => now()->format('d/m/Y H:i'),
            'filtros' => $this->filtrosAplicados($request),
            'colunas' => self::COLUNAS_RELATORIO,
            'linhas' => $linhas,
            'total' => $total,
            'ativas' => (clone $consulta)->where('ativa', true)->count(),
            'vencidas' => (clone $consulta)->whereDate('data_vencimento', '<', now()->toDateString())->count(),
            'apontamentos' => CertidaoApontamento::whereIn(
                'certidao_id',
                (clone $consulta)->reorder()->select('certidoes.id')
            )->count(),
            'limite' => self::RELATORIO_LIMITE_LINHAS,
            'truncado' => $total > self::RELATORIO_LIMITE_LINHAS,
        ];

        if ($request->query('formato') === 'json') {
            return response()->json($dados + ['empresa' => $empresa->razao_social]);
        }

        $html = $this->gerarHtmlRelatorioCertidoes($dados);

        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadHTML($html)
            ->setPaper('a4', 'landscape');

        return $pdf->download('relatorio_certidoes_' . date('Y-m-d') . '.pdf');
    }

    /**
     * Uma certidão traduzida para a linha do relatório -- rótulos em
     * português e datas em pt-BR, porque o destino é uma reunião, não uma API.
     *
     * @return array<string, mixed>
     */
    private function linhaDoRelatorio(Certidao $c): array
    {
        $apontamentos = (int) ($c->apontamentos_count ?? $c->apontamentos->count());

        $gravidade = '—';
        if ($apontamentos > 0) {
            $gravidades = $c->apontamentos->pluck('gravidade')->all();
            $gravidade = in_array('grave', $gravidades, true) ? 'Grave'
                : (in_array('medio', $gravidades, true) ? 'Médio' : 'Leve');
        }

        return [
            'id' => $c->id,
            'Nome' => (string) $c->nome,
            'Categoria' => (string) $c->categoria,
            'Órgão Emissor' => (string) $c->orgao_emissor,
            'Envolvidos' => (string) $c->nome_envolvidos,
            'Emissão' => $c->data_emissao ? $c->data_emissao->format('d/m/Y') : '',
            'Vencimento' => $c->data_vencimento ? $c->data_vencimento->format('d/m/Y') : '',
            'Apontamentos' => $apontamentos,
            'Gravidade' => $gravidade,
            'Status' => $c->isVencida() ? 'Vencida' : ($c->ativa ? 'Ativa' : 'Inativa'),
        ];
    }

    /**
     * Os filtros da requisição em texto, para o cabeçalho do relatório.
     *
     * @return array<int, string>
     */
    private function filtrosAplicados(Request $request): array
    {
        $rotulos = [
            'search' => 'Busca',
            'busca' => 'Busca',
            'envolvido' => 'Envolvido',
            'categoria' => 'Categoria',
            'vencimento_inicio' => 'Vencimento a partir de',
            'vencimento_fim' => 'Vencimento até',
        ];

        $aplicados = [];
        foreach ($rotulos as $parametro => $rotulo) {
            $valor = $this->parametroTexto($request, $parametro);
            if ($valor !== '') {
                $aplicados[] = $rotulo . ': ' . $valor;
            }
        }

        // Os booleanos viram frase, não "ativa: 1".
        if ($request->filled('ativa')) {
            $aplicados[] = $request->boolean('ativa') ? 'Somente ativas' : 'Somente inativas';
        }
        if ($request->filled('obrigatoria')) {
            $aplicados[] = $request->boolean('obrigatoria') ? 'Somente obrigatórias' : 'Somente não obrigatórias';
        }
        if ($request->filled('monitoramento')) {
            $aplicados[] = $request->boolean('monitoramento') ? 'Somente monitoradas' : 'Somente não monitoradas';
        }
        if ($request->filled('vencidas')) {
            $aplicados[] = $request->boolean('vencidas') ? 'Somente vencidas' : 'Sem as vencidas';
        }
        if ($request->filled('com_apontamentos')) {
            $aplicados[] = $request->boolean('com_apontamentos') ? 'Somente com apontamento' : 'Somente sem apontamento';
        }

        // Titular (D5): o cabeçalho do relatório mostra QUEM foi filtrado,
        // não só o id -- quem recebe o PDF por e-mail não tem como resolver
        // um `parte_id=42` sozinho.
        $parteIdFiltro = $this->parametroTexto($request, 'parte_id');
        if ($parteIdFiltro !== '') {
            if ($parteIdFiltro === 'sem_titular') {
                $aplicados[] = 'Titular: sem titular';
            } elseif (ctype_digit($parteIdFiltro)) {
                $parte = Parte::find((int) $parteIdFiltro);
                $aplicados[] = 'Titular: ' . ($parte
                    ? $parte->nomeExibicao() . ($parte->documento ? ' (' . $parte->documento . ')' : '')
                    : ('#' . $parteIdFiltro));
            }
        }

        return $aplicados;
    }

    /**
     * O HTML do relatório. Só DESENHA: as colunas e os valores chegam prontos
     * de `linhaDoRelatorio` -- se esta função escolhesse colunas, o JSON e o
     * PDF do mesmo recorte sairiam diferentes.
     *
     * @param  array<string, mixed>  $dados
     */
    private function gerarHtmlRelatorioCertidoes(array $dados): string
    {
        $corStatus = [
            'Vencida' => ['#dc2626', '#fef2f2'],
            'Ativa' => ['#16a34a', '#f0fdf4'],
            'Inativa' => ['#6b7280', '#f3f4f6'],
        ];
        $corGravidade = [
            'Grave' => ['#dc2626', '#fef2f2'],
            'Médio' => ['#f59e0b', '#fffbeb'],
            'Leve' => ['#3b82f6', '#eff6ff'],
            '—' => ['#9ca3af', '#f3f4f6'],
        ];

        $esc = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');

        $rows = '';
        foreach ($dados['linhas'] as $i => $linha) {
            [$statusColor, $statusBg] = $corStatus[$linha['Status']] ?? $corStatus['Inativa'];
            [$gravColor, $gravBg] = $corGravidade[$linha['Gravidade']] ?? $corGravidade['—'];

            $rowBg = $linha['Status'] === 'Vencida' ? '#fff5f5' : ($i % 2 === 0 ? '#ffffff' : '#f8fafc');
            $apontColor = $linha['Apontamentos'] > 0 ? '#dc2626' : '#9ca3af';

            $envolvidos = $linha['Envolvidos'] !== ''
                ? $esc(mb_strimwidth($linha['Envolvidos'], 0, 120, '...'))
                : '<span style="color:#cbd5e1;">—</span>';
            $vazio = '<span style="color:#cbd5e1;">—</span>';

            $rows .= "<tr style='background:{$rowBg};'>
                <td style='padding:10px 8px;border-bottom:1px solid #e5e7eb;font-size:10px;font-weight:bold;color:#1e3a5f;'>{$esc($linha['Nome'])}</td>
                <td style='padding:10px 8px;border-bottom:1px solid #e5e7eb;font-size:10px;'>" . ($linha['Categoria'] !== '' ? $esc($linha['Categoria']) : $vazio) . "</td>
                <td style='padding:10px 8px;border-bottom:1px solid #e5e7eb;font-size:10px;'>" . ($linha['Órgão Emissor'] !== '' ? $esc($linha['Órgão Emissor']) : $vazio) . "</td>
                <td style='padding:10px 8px;border-bottom:1px solid #e5e7eb;font-size:9px;color:#475569;'>{$envolvidos}</td>
                <td style='padding:10px 8px;border-bottom:1px solid #e5e7eb;font-size:10px;text-align:center;'>" . ($linha['Emissão'] !== '' ? $esc($linha['Emissão']) : '-') . "</td>
                <td style='padding:10px 8px;border-bottom:1px solid #e5e7eb;font-size:10px;text-align:center;'>" . ($linha['Vencimento'] !== '' ? $esc($linha['Vencimento']) : '-') . "</td>
                <td style='padding:10px 8px;border-bottom:1px solid #e5e7eb;font-size:10px;text-align:center;color:{$apontColor};font-weight:700;'>{$linha['Apontamentos']}</td>
                <td style='padding:10px 8px;border-bottom:1px solid #e5e7eb;font-size:10px;text-align:center;'><span style='background:{$gravBg};color:{$gravColor};padding:3px 8px;border-radius:3px;font-weight:700;font-size:9px;'>{$esc($linha['Gravidade'])}</span></td>
                <td style='padding:10px 8px;border-bottom:1px solid #e5e7eb;font-size:10px;text-align:center;'><span style='background:{$statusBg};color:{$statusColor};padding:3px 8px;border-radius:3px;font-weight:700;font-size:9px;'>{$esc($linha['Status'])}</span></td>
            </tr>";
        }

        $empresa = $dados['empresa'];
        $empresaNome = $esc($empresa->nome_fantasia ?? $empresa->razao_social ?? 'Empresa');
        $cnpj = $empresa->cnpj ? ' - ' . $esc($empresa->cnpj) : '';
        $dataRelatorio = $esc($dados['gerado_em']);
        $total = (int) $dados['total'];
        $ativas = (int) $dados['ativas'];
        $vencidas = (int) $dados['vencidas'];
        $totalApontamentos = (int) $dados['apontamentos'];

        // O recorte impresso: sem esta linha, dois PDFs do mesmo dia com
        // filtros diferentes são indistinguíveis na mesa de reunião.
        $filtrosTexto = count($dados['filtros'])
            ? $esc(implode('  |  ', $dados['filtros']))
            : 'nenhum (lista completa)';

        $avisoTruncado = $dados['truncado']
            ? "<div style='margin-bottom:12px;padding:8px 10px;background:#fef3c7;color:#92400e;font-size:10px;'>"
                . "Relatório limitado às {$dados['limite']} primeiras de {$total} certidões. Refine os filtros para exportar o restante."
                . '</div>'
            : '';

        $tableRows = count($dados['linhas']) > 0
            ? $rows
            : '<tr><td colspan="9" style="text-align:center;padding:40px;color:#666666;font-size:12px;">Nenhuma certidão para os filtros aplicados</td></tr>';

        // Logo
        $config = ConfiguracaoSaas::getConfig();
        $logoHtml = '';
        if ($config->logo_relatorio && Storage::disk('public')->exists($config->logo_relatorio)) {
            $logoPath = Storage::disk('public')->path($config->logo_relatorio);
            $logoData = base64_encode(file_get_contents($logoPath));
            $logoMime = mime_content_type($logoPath);
            $logoHtml = "<img src='data:{$logoMime};base64,{$logoData}' style='max-height:50px;max-width:180px;' />";
        }

        return <<<HTML
    <!DOCTYPE html>
    <html>
    <head>
        <meta charset="utf-8">
        <style>
            @page { margin: 25px 30px; }
            body, td, th, div, span, p { font-family: Arial, Helvetica, sans-serif; }
            body { font-size: 11px; color: #666666; margin: 0; padding: 0; }
        </style>
    </head>
    <body>
        <!-- Header -->
        <table style="width:100%;border-collapse:collapse;margin-bottom:12px;">
            <tr>
                <td style="border-bottom:3px solid #0A05A1;padding-bottom:12px;">
                    <div style="font-family:Arial,Helvetica,sans-serif;font-size:22px;font-weight:bold;color:#0A05A1;margin-bottom:2px;">Relatório de Certidões</div>
                    <div style="font-family:Arial,Helvetica,sans-serif;font-size:13px;font-weight:bold;color:#666666;">{$empresaNome}{$cnpj}</div>
                    <div style="font-family:Arial,Helvetica,sans-serif;font-size:10px;color:#666666;margin-top:2px;">{$dataRelatorio}</div>
                </td>
                <td style="border-bottom:3px solid #0A05A1;padding-bottom:12px;text-align:right;vertical-align:middle;">
                    {$logoHtml}
                </td>
            </tr>
        </table>

        <div style="margin-bottom:12px;font-size:10px;color:#4b5563;">Filtros: {$filtrosTexto}</div>
        {$avisoTruncado}

        <!-- Stats -->
        <table style="width:100%;border-collapse:separate;border-spacing:6px 0;margin-bottom:20px;">
            <tr>
                <td style="background:#F2F2F2;border:1px solid #e2e8f0;border-radius:6px;padding:10px 14px;text-align:center;width:20%;">
                    <div style="font-size:22px;font-weight:700;color:#0A05A1;">{$total}</div>
                    <div style="font-size:9px;color:#666666;font-weight:bold;text-transform:uppercase;letter-spacing:0.5px;">Total</div>
                </td>
                <td style="background:#F2F2F2;border:1px solid #e2e8f0;border-radius:6px;padding:10px 14px;text-align:center;width:20%;">
                    <div style="font-size:22px;font-weight:700;color:#16a34a;">{$ativas}</div>
                    <div style="font-size:9px;color:#666666;font-weight:bold;text-transform:uppercase;letter-spacing:0.5px;">Ativas</div>
                </td>
                <td style="background:#F2F2F2;border:1px solid #e2e8f0;border-radius:6px;padding:10px 14px;text-align:center;width:20%;">
                    <div style="font-size:22px;font-weight:700;color:#dc2626;">{$vencidas}</div>
                    <div style="font-size:9px;color:#666666;font-weight:bold;text-transform:uppercase;letter-spacing:0.5px;">Vencidas</div>
                </td>

                <td style="background:#F2F2F2;border:1px solid #e2e8f0;border-radius:6px;padding:10px 14px;text-align:center;width:20%;">
                    <div style="font-size:22px;font-weight:700;color:#Fe8330;">{$totalApontamentos}</div>
                    <div style="font-size:9px;color:#666666;font-weight:bold;text-transform:uppercase;letter-spacing:0.5px;">Apontamentos</div>
                </td>
            </tr>
        </table>

        <!-- Table -->
        <table style="width:100%;border-collapse:collapse;">
            <thead>
                <tr>
                    <th style="background:#0A05A1;color:#ffffff;padding:10px 8px;text-align:left;font-size:9px;font-weight:700;text-transform:uppercase;letter-spacing:0.5px;border-radius:4px 0 0 0;">Nome</th>
                    <th style="background:#0A05A1;color:#ffffff;padding:10px 8px;text-align:left;font-size:9px;font-weight:700;text-transform:uppercase;letter-spacing:0.5px;">Categoria</th>
                    <th style="background:#0A05A1;color:#ffffff;padding:10px 8px;text-align:left;font-size:9px;font-weight:700;text-transform:uppercase;letter-spacing:0.5px;">Órgão Emissor</th>
                    <th style="background:#0A05A1;color:#ffffff;padding:10px 8px;text-align:left;font-size:9px;font-weight:700;text-transform:uppercase;letter-spacing:0.5px;">Envolvidos</th>
                    <th style="background:#0A05A1;color:#ffffff;padding:10px 8px;text-align:center;font-size:9px;font-weight:700;text-transform:uppercase;letter-spacing:0.5px;">Emissão</th>
                    <th style="background:#0A05A1;color:#ffffff;padding:10px 8px;text-align:center;font-size:9px;font-weight:700;text-transform:uppercase;letter-spacing:0.5px;">Vencimento</th>

                    <th style="background:#0A05A1;color:#ffffff;padding:10px 8px;text-align:center;font-size:9px;font-weight:700;text-transform:uppercase;letter-spacing:0.5px;">Apontamentos</th>
                    <th style="background:#0A05A1;color:#ffffff;padding:10px 8px;text-align:center;font-size:9px;font-weight:700;text-transform:uppercase;letter-spacing:0.5px;">Gravidade</th>
                    <th style="background:#0A05A1;color:#ffffff;padding:10px 8px;text-align:center;font-size:9px;font-weight:700;text-transform:uppercase;letter-spacing:0.5px;border-radius:0 4px 0 0;">Status</th>
                </tr>
            </thead>
            <tbody>
                {$tableRows}
            </tbody>
        </table>

        <!-- Footer -->
        <table style="width:100%;margin-top:25px;border-top:2px solid #e2e8f0;">
            <tr>
                <td style="padding-top:10px;font-size:9px;color:#666666;">{$dataRelatorio}</td>
                <td style="padding-top:10px;font-size:9px;color:#666666;text-align:right;">Página 1</td>
            </tr>
        </table>
    </body>
    </html>
    HTML;
    }

}
