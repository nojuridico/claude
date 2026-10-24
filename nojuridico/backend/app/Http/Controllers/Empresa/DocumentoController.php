<?php

namespace App\Http\Controllers\Empresa;

use App\Http\Controllers\Controller;
use App\Http\Requests\Empresa\FinanceiroDocumentoRequest;
use App\Models\Documento;
use App\Models\Empresa;
use App\Models\DocumentoAssinatura;
use App\Models\DocumentoHistorico;
use App\Models\DocumentoParte;
use App\Models\DocumentoValor;
use App\Models\UserEmpresa;
use App\Models\Modelo;
use App\Models\OperacaoCategoria;
use App\Models\Parte;
use App\Services\AiService;
use App\Services\Ia\IaExecutor;
use App\Services\ClickSignService;
use App\Services\FinanceiroDocumentoService;
use App\Services\FormulaCalculadaService;
use App\Exceptions\FormulaInvalidaException;
use App\Services\Documentos\TextoDocumentoService;
use App\Services\ObrigacaoEmailService;
use App\Services\PermissaoService;
use App\Services\SignatarioAssinaturaService;
use App\Support\VariavelAssinatura;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use ZipArchive;

class DocumentoController extends Controller
{
    /**
     * Verificar se o usuário tem permissão (is_owner ou tem habilidade)
     */
    /**
     * Obter empresa_id do header ou session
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
     * Tarefa 4 (Ajustes Finais, decisao 2): o campo `tipo_operacao` virou um
     * combobox no front (categorias cadastradas da empresa + "Outra...").
     * Quando o valor bate com uma categoria do catalogo, ele fica como
     * veio — a categoria e a fonte da capitalizacao. Quando NAO bate (texto
     * livre digitado em "Outra...", ou valor que a IA preencheu e nao esta
     * na lista), capitaliza aqui no salvamento (padrao pt-BR simples).
     */
    private function normalizarTipoOperacao(int $empresaId, ?string $valor): ?string
    {
        if ($valor === null) {
            return null;
        }

        $valor = trim($valor);
        if ($valor === '') {
            return $valor;
        }

        $estaNoCatalogo = OperacaoCategoria::where('empresa_id', $empresaId)
            ->whereRaw('LOWER(nome) = ?', [mb_strtolower($valor, 'UTF-8')])
            ->exists();

        if ($estaNoCatalogo) {
            return $valor;
        }

        return $this->capitalizarTipoOperacao($valor);
    }

    /**
     * Capitalizacao pt-BR simples: primeira letra maiuscula em palavras com
     * mais de 3 letras; artigos/preposicoes curtos ficam minusculos; o
     * resto (palavras com 3 letras ou menos que nao sao preposicao — ex.:
     * siglas como "TI") fica como foi digitado.
     *
     * Fix round 1 (revisao): uma palavra inteiramente maiuscula com 2 a 5
     * letras e tratada como sigla do dominio (CNPJ, LGPD, ICMS, ISSQN,
     * NDA...) e preservada como veio — a checagem antiga (so pelo
     * comprimento >3) virava "CNPJ" em "Cnpj". Com 6+ letras ja nao da pra
     * distinguir sigla de palavra normal digitada em caps lock (ex.:
     * "CONTRATO"), entao capitaliza normal.
     */
    private function capitalizarTipoOperacao(string $texto): string
    {
        $preposicoes = ['de', 'da', 'do', 'das', 'dos', 'e', 'em', 'para'];

        // PREG_SPLIT_DELIM_CAPTURE preserva os espacos originais como itens
        // separados do array, entao a formatacao de espacamento do usuario
        // nao se perde ao remontar a string no final.
        $partes = preg_split('/(\s+)/u', $texto, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$texto];

        foreach ($partes as &$parte) {
            if (trim($parte) === '') {
                continue;
            }

            $minusculo = mb_strtolower($parte, 'UTF-8');
            if (in_array($minusculo, $preposicoes, true)) {
                $parte = $minusculo;
                continue;
            }

            $tamanho = mb_strlen($parte, 'UTF-8');
            $ehTodaMaiuscula = mb_strtoupper($parte, 'UTF-8') === $parte;

            if ($ehTodaMaiuscula && $tamanho >= 2 && $tamanho <= 5) {
                // Sigla — preserva como veio.
                continue;
            }

            if ($tamanho > 3) {
                $parte = mb_strtoupper(mb_substr($parte, 0, 1, 'UTF-8'), 'UTF-8')
                    . mb_strtolower(mb_substr($parte, 1, null, 'UTF-8'), 'UTF-8');
            }
        }
        unset($parte);

        return implode('', $partes);
    }

    /**
     * Seleciona apenas colunas existentes em partes para evitar erro quando
     * uma migration nova ainda nao rodou em algum ambiente.
     */
    private function parteDocumentoSelect(): string
    {
        $campos = [
            'id',
            'nome_fantasia',
            'razao_social',
            'tipo',
            'documento',
            'email',
            'telefone',
            'representante_legal_nome',
            'email_representante',
            'telefone_representante',
            'estado_civil',
            'regime_casamento',
            'profissao',
            'nacionalidade',
            'conjuge',
            'conjuge_nome',
            'conjuge_documento',
            'conjuge_telefone',
            'conjuge_email',
            'conjuge_endereco_diferente',
            'conjuge_cep',
            'conjuge_logradouro',
            'conjuge_numero',
            'conjuge_complemento',
            'conjuge_bairro',
            'conjuge_cidade',
            'conjuge_uf',
            'conjuge_nacionalidade',
            'conjuge_profissao',
        ];

        $camposExistentes = array_values(array_filter(
            $campos,
            fn (string $campo) => Schema::hasColumn('partes', $campo)
        ));

        return 'partes.parte:' . implode(',', $camposExistentes);
    }

    /**
     * `pasta_id` = id de uma pasta, ou `sem_pasta` para os documentos soltos
     * (a raiz da coluna de pastas na Gestao de Documentos).
     */
    private function filtrarPorPasta($query, Request $request): void
    {
        if (!$request->filled('pasta_id')) {
            return;
        }

        if ($request->query('pasta_id') === 'sem_pasta') {
            $query->whereNull('pasta_id');
            return;
        }

        $query->where('pasta_id', $request->pasta_id);
    }

    /**
     * Contadores agregados pra tela de Gestao de Documentos (cards de resumo).
     * Respeita os mesmos filtros de pasta/busca do index, mas ignora paginacao.
     */
    public function estatisticas(Request $request): JsonResponse
    {
        $empresaId = $this->getEmpresaId($request);

        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        if (!PermissaoService::pode($request->user(), $empresaId, 'arquivos.visualizar')) {
            return response()->json(['message' => 'Sem permissão para visualizar documentos.'], 403);
        }

        $query = Documento::where('empresa_id', $empresaId);

        $this->filtrarPorPasta($query, $request);

        if ($request->filled('busca')) {
            $query->where(function ($q) use ($request) {
                $q->where('titulo', 'like', "%{$request->busca}%")
                    ->orWhere('descricao', 'like', "%{$request->busca}%");
            });
        }

        $inicioMes = now()->startOfMonth();

        return response()->json([
            'total' => (clone $query)->count(),
            'em_execucao' => (clone $query)->where('status', 'em_execucao')->count(),
            'aguardando_assinatura' => (clone $query)->where('status', 'enviado_assinatura')->count(),
            'assinado' => (clone $query)->where('status', 'assinado')->count(),
            'finalizado' => (clone $query)->where('status', 'finalizado')->count(),
            'com_risco_ou_sensivel' => (clone $query)->where(function ($q) {
                $q->where('risco_ativo', true)->orWhere('possui_clausula_sensivel', true);
            })->count(),
            'com_risco' => (clone $query)->where('risco_ativo', true)->count(),
            'sensiveis' => (clone $query)->where('possui_clausula_sensivel', true)->count(),
            'criados_este_mes' => (clone $query)->where('created_at', '>=', $inicioMes)->count(),
            // Contador do item "Sem pasta" da coluna de pastas: nao depende
            // da pasta aberta nem da busca.
            'sem_pasta' => Documento::where('empresa_id', $empresaId)->whereNull('pasta_id')->count(),
            // Null quando a empresa nao usa o financeiro; o front esconde o
            // bloco em vez de mostrar quatro zeros.
            'financeiro' => FinanceiroDocumentoService::resumo($empresaId),
        ]);
    }

    /**
     * Marca o valor do documento como liquidado.
     *
     * E acao separada de proposito: enterrar a baixa dentro do formulario de
     * edicao garante que ninguem da baixa. Esta e a acao usada toda semana.
     */
    public function baixaFinanceira(Request $request, int $id): JsonResponse
    {
        $empresaId = $this->getEmpresaId($request);

        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        if (!PermissaoService::pode($request->user(), $empresaId, 'arquivos.editar')) {
            return response()->json(['message' => 'Sem permissão para editar documentos.'], 403);
        }

        $documento = Documento::where('empresa_id', $empresaId)->findOrFail($id);

        if ($documento->financeiro_direcao === null) {
            return response()->json([
                'message' => 'Este documento não tem valor financeiro para baixar.',
            ], 422);
        }

        $dados = $request->validate([
            'liquidado_em' => 'nullable|date',
        ], [
            'liquidado_em.date' => 'Informe uma data válida para a liquidação.',
        ]);

        $data = $dados['liquidado_em'] ?? now()->toDateString();

        $documento->forceFill([
            'financeiro_status' => 'concluido',
            'financeiro_liquidado_em' => $data,
        ])->save();

        $documento->registrarHistorico(
            'Baixa financeira registrada',
            'Liquidado em ' . \Carbon\Carbon::parse($data)->format('d/m/Y'),
            $request->user()
        );

        return response()->json(['documento' => $documento->fresh()]);
    }

    public function index(Request $request): JsonResponse
    {
        $empresaId = $this->getEmpresaId($request);

        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        if (!PermissaoService::pode($request->user(), $empresaId, 'arquivos.visualizar')) {
            return response()->json(['message' => 'Sem permissão para visualizar documentos.'], 403);
        }

        $query = Documento::where('empresa_id', $empresaId)
            ->with(['pasta:id,nome,cor', 'criadoPor:id,name', 'partes.parte:id,nome_fantasia,razao_social', 'vinculos.documentoVinculado:id,titulo,status,tipo_arquivo', 'tags:id,nome,cor'])
            ->withCount('historicos');

        // Filtros
        $this->filtrarPorPasta($query, $request);

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('obrigacoes') && in_array($request->obrigacoes, ['vencidas', 'vencendo_30', 'concluidas'], true)) {
            $hoje = now()->toDateString();
            $em30Dias = now()->addDays(30)->toDateString();

            $query->whereHas('obrigacoes', function ($q) use ($request, $hoje, $em30Dias) {
                if ($request->obrigacoes === 'vencidas') {
                    $q->where('concluido', false)
                        ->whereDate('data_validade', '<', $hoje);
                } elseif ($request->obrigacoes === 'vencendo_30') {
                    $q->where('concluido', false)
                        ->whereDate('data_validade', '>=', $hoje)
                        ->whereDate('data_validade', '<=', $em30Dias);
                } elseif ($request->obrigacoes === 'concluidas') {
                    $q->where('concluido', true);
                }
            });
        }

        if ($request->filled('busca')) {
            $query->where(function ($q) use ($request) {
                $q->where('titulo', 'like', "%{$request->busca}%")
                    ->orWhere('descricao', 'like', "%{$request->busca}%");
            });
        }

        if ($request->filled('risco_ativo')) {
            $query->where('risco_ativo', $request->risco_ativo === 'true');
        }

        if ($request->filled('possui_clausula_sensivel')) {
            $query->where('possui_clausula_sensivel', $request->possui_clausula_sensivel === 'true');
        }

        // S2: card "Com risco / sensível" do resumo — espelha o OR usado em
        // estatisticas() (com_risco_ou_sensivel). Os filtros isolados acima
        // (risco_ativo / possui_clausula_sensivel) continuam existindo para
        // os chips que filtram só um dos dois.
        if ($request->filled('atencao_necessaria') && $request->atencao_necessaria === 'true') {
            $query->where(function ($q) {
                $q->where('risco_ativo', true)->orWhere('possui_clausula_sensivel', true);
            });
        }

        if ($request->boolean('criados_este_mes')) {
            $query->where('created_at', '>=', now()->startOfMonth());
        }

        // Filtros avançados (slide 15)
        if ($request->filled('parte_id')) {
            $query->whereHas('partes', fn ($q) => $q->where('parte_id', $request->parte_id));
        }

        if ($request->filled('tipo_operacao')) {
            $query->where('tipo_operacao', $request->tipo_operacao);
        }

        if ($request->filled('data_vencimento_de')) {
            $query->whereDate('data_vencimento', '>=', $request->data_vencimento_de);
        }

        if ($request->filled('data_vencimento_ate')) {
            $query->whereDate('data_vencimento', '<=', $request->data_vencimento_ate);
        }

        // Ajustes 09/26 (prioridade especial -- tags): filtro NO SERVIDOR,
        // via whereHas (EXISTS no SQL), nao em cima da pagina atual -- e o
        // mesmo defeito que o filtro de Certidões ja teve e o cliente
        // reclamou ("Certidões: os filtros passam a valer no servidor").
        // Semantica OR (qualquer uma das tags marcadas bate, nao todas):
        // e o que um multi-select de filtro costuma significar pro usuario.
        if ($request->filled('tag_ids')) {
            $tagIds = array_filter((array) $request->input('tag_ids'), fn ($v) => $v !== null && $v !== '');
            if (!empty($tagIds)) {
                $query->whereHas('tags', fn ($q) => $q->whereIn('tags.id', $tagIds));
            }
        }

        // S15: "Exportar Gestão" precisa de TODAS as linhas que batem no
        // filtro, nao so a pagina atual — o front manda per_page alto (ou
        // pagina em laço) em vez de montar o XLSX a partir da lista paginada
        // de 20. Limite de 5000 evita que um per_page arbitrario vire uma
        // query sem paginacao nenhuma.
        $perPage = (int) $request->input('per_page', 20);
        $perPage = max(1, min($perPage, 5000));

        $documentos = $query->orderByDesc('updated_at')->paginate($perPage);

        return response()->json($documentos);
    }

    /**
     * Estatísticas agregadas sobre TODOS os documentos da empresa (não só a
     * primeira página) — usado pelo dashboard, que antes contava
     * documentos.length sobre a resposta paginada de index() e mostrava um
     * total (e percentuais nos donuts) referentes só aos primeiros 20
     * documentos em vez do total real.
     */
    public function stats(Request $request): JsonResponse
    {
        $empresaId = $this->getEmpresaId($request);

        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        if (!PermissaoService::pode($request->user(), $empresaId, 'arquivos.visualizar')) {
            return response()->json(['message' => 'Sem permissão para visualizar documentos.'], 403);
        }

        $base = Documento::where('empresa_id', $empresaId);

        $hoje = now()->toDateString();
        $em30Dias = now()->addDays(30)->toDateString();

        $total = (clone $base)->count();
        $internos = (clone $base)->where('is_externo', false)->count();
        $externos = (clone $base)->where('is_externo', true)->count();
        $vencidos = (clone $base)->whereNotNull('data_vencimento')->whereDate('data_vencimento', '<', $hoje)->count();
        $vencendo30 = (clone $base)->whereNotNull('data_vencimento')->whereDate('data_vencimento', '>=', $hoje)->whereDate('data_vencimento', '<=', $em30Dias)->count();
        $comRisco = (clone $base)->where('risco_ativo', true)->count();

        $porStatus = (clone $base)
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $porTipo = (clone $base)
            ->selectRaw('tipo_operacao, count(*) as total')
            ->groupBy('tipo_operacao')
            ->get()
            ->mapWithKeys(fn ($row) => [($row->tipo_operacao ?: 'Não definido') => $row->total]);

        return response()->json([
            'total' => $total,
            'internos' => $internos,
            'externos' => $externos,
            'vencidos' => $vencidos,
            'vencendo_30' => $vencendo30,
            'com_risco' => $comRisco,
            'por_status' => $porStatus,
            'por_tipo' => $porTipo,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $empresaId = $this->getEmpresaId($request);

        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        if (!PermissaoService::pode($request->user(), $empresaId, 'arquivos.cadastrar')) {
            return response()->json(['message' => 'Sem permissão para cadastrar documentos.'], 403);
        }

        $validated = $request->validate(
            array_merge([
                'titulo' => 'required|string|max:255',
                'descricao' => 'nullable|string',
                'pasta_id' => 'nullable|exists:pastas,id',
                'contrato_id' => 'nullable|exists:contratos,id',
                'parent_id' => 'nullable|exists:documentos,id',
                'valor_contrato' => 'nullable|numeric|min:0',
                'indice_reajuste' => 'nullable|string|max:50',
                'prazo_meses' => 'nullable|integer|min:1',
                'tipo_operacao' => 'nullable|string|max:100',
                'data_vencimento' => 'nullable|date',
                'obrigacoes' => 'nullable|string',
                'possui_clausula_sensivel' => 'nullable|boolean',
                'notas_clausula_sensivel' => 'nullable|string',
                'risco_ativo' => 'nullable|boolean',
                'risco_texto' => 'nullable|string',
                'arquivo' => 'nullable|file|mimes:pdf,docx,doc|max:409600', // 400MB
                'partes' => 'nullable|array',
                'partes.*.parte_id' => 'required|exists:partes,id',
                'partes.*.papel' => 'required|string|max:100',
            ], FinanceiroDocumentoRequest::regras()),
            array_merge([
                'titulo.required' => 'O título do documento é obrigatório.',
                'arquivo.mimes' => 'O arquivo deve ser PDF ou DOCX.',
                'arquivo.max' => 'O arquivo não pode ter mais de 400MB.',
            ], FinanceiroDocumentoRequest::mensagens())
        );

        if ($erroPasta = $this->recusarPastaInvalida($validated['pasta_id'] ?? null, $empresaId)) {
            return $erroPasta;
        }

        if ($request->hasFile('arquivo')) {
            $espaco = (new \App\Services\StorageQuotaService())->verificarEspacoDisponivel($empresaId, $request->file('arquivo')->getSize());
            if (!$espaco['permitido']) {
                return response()->json(['message' => $espaco['mensagem']], 422);
            }
        }

        try {
            DB::beginTransaction();
            $obrigacoesCriadas = [];

            $arquivoPath = null;
            $tipoArquivo = null;
            $tamanhoArquivo = null;

            // Upload do arquivo
            if ($request->hasFile('arquivo')) {
                $file = $request->file('arquivo');
                $tipoArquivo = $file->getClientOriginalExtension();
                $tamanhoArquivo = $file->getSize();
                $arquivoPath = $file->store("documentos/{$empresaId}", 'public');
            }

            $documento = Documento::create([
                'empresa_id' => $empresaId,
                'titulo' => $validated['titulo'],
                'descricao' => $validated['descricao'] ?? null,
                'pasta_id' => $validated['pasta_id'] ?? null,
                'contrato_id' => $validated['contrato_id'] ?? null,
                'parent_id' => $validated['parent_id'] ?? null,
                'status' => Documento::STATUS_RASCUNHO,
                'tipo_arquivo' => $tipoArquivo,
                'arquivo_path' => $arquivoPath,
                'tamanho_arquivo' => $tamanhoArquivo,
                'is_externo' => true,
                'valor_contrato' => $validated['valor_contrato'] ?? null,
                'financeiro_direcao' => $validated['financeiro_direcao'] ?? null,
                'financeiro_status' => $validated['financeiro_status'] ?? null,
                'financeiro_liquidado_em' => $validated['financeiro_liquidado_em'] ?? null,
                'indice_reajuste' => $validated['indice_reajuste'] ?? null,
                'prazo_meses' => $validated['prazo_meses'] ?? null,
                'tipo_operacao' => $this->normalizarTipoOperacao($empresaId, $validated['tipo_operacao'] ?? null),
                'data_vencimento' => $validated['data_vencimento'] ?? null,
                'obrigacoes' => $validated['obrigacoes'] ?? null,
                'possui_clausula_sensivel' => $validated['possui_clausula_sensivel'] ?? false,
                'notas_clausula_sensivel' => $validated['notas_clausula_sensivel'] ?? null,
                'risco_ativo' => $validated['risco_ativo'] ?? false,
                'risco_texto' => $validated['risco_texto'] ?? null,
                'created_by' => $request->user()->id,
            ]);

            // Adicionar partes
            if (!empty($validated['partes'])) {
                foreach ($validated['partes'] as $parte) {
                    DocumentoParte::create([
                        'documento_id' => $documento->id,
                        'parte_id' => $parte['parte_id'],
                        'papel' => $parte['papel'],
                    ]);
                }
            }

            // Criar obrigações se fornecidas
            if (!empty($validated['obrigacoes'])) {
                $obrigacoesData = json_decode($validated['obrigacoes'], true);
                if (is_array($obrigacoesData)) {
                    foreach ($obrigacoesData as $obg) {
                        $obrigacoesCriadas[] = \App\Models\Obrigacao::create([
                            'empresa_id' => $empresaId,
                            'documento_id' => $documento->id,
                            'descricao' => $obg['descricao'] ?? '',
                            'data_validade' => $obg['data_validade'] ?? null,
                            'alerta_dias' => $obg['alerta_dias'] ?? [30],
                            'status' => 'pendente',
                        ]);
                    }
                }
            }

            // Registrar no histórico
            $documento->registrarHistorico(
                'Documento criado',
                ($validated['parent_id'] ?? null) ? 'Aditivo criado a partir do documento pai' : null,
                $request->user()
            );

            DB::commit();

            // Camada 0 da IA que le e busca dentro dos documentos: so marca
            // pendente (barato) quando ha arquivo de fato -- a extracao em
            // si e do comando agendado, nunca desta requisicao.
            if ($arquivoPath) {
                (new TextoDocumentoService())->marcarPendente($documento);
            }

            foreach ($obrigacoesCriadas as $obrigacaoCriada) {
                ObrigacaoEmailService::enviarCadastroDocumento($obrigacaoCriada);
            }

            return response()->json([
                'message' => 'Documento criado com sucesso!',
                'documento' => $documento->load(['pasta', 'partes.parte', 'historicos']),
            ], 201);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['message' => 'Erro ao criar documento: ' . $e->getMessage()], 500);
        }
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $empresaId = $this->getEmpresaId($request);

        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        if (!PermissaoService::pode($request->user(), $empresaId, 'arquivos.visualizar')) {
            return response()->json(['message' => 'Sem permissão para visualizar documentos.'], 403);
        }

        $documento = Documento::where('empresa_id', $empresaId)
            ->with([
                'pasta:id,nome,cor',
                'modelo:id,nome,partes_labels',
                'modelo.campos' => function ($query) {
                    $query->where('tipo', 'assinatura')->select('id', 'modelo_id', 'variavel', 'label', 'ordem');
                },
                'criadoPor:id,name',
                $this->parteDocumentoSelect(),
                'valores',
                'historicos',
                'parent:id,titulo',
                'aditivos:id,titulo,status,created_at',
                'vinculos.documentoVinculado:id,titulo,status,tipo_arquivo',
                'assinatura',
                'tags:id,nome,cor',
            ])
            ->find($id);

        if (!$documento) {
            return response()->json(['message' => 'Documento não encontrado.'], 404);
        }

        return response()->json($documento);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $empresaId = $this->getEmpresaId($request);

        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        if (!PermissaoService::pode($request->user(), $empresaId, 'arquivos.editar')) {
            return response()->json(['message' => 'Sem permissão para editar documentos.'], 403);
        }

        $documento = Documento::where('empresa_id', $empresaId)->find($id);

        if (!$documento) {
            return response()->json(['message' => 'Documento não encontrado.'], 404);
        }

        // Decisao de 29/08 (financeiro): um documento assinado mantem o
        // CONTEUDO travado (arquivo/texto — ver salvarConteudo() e
        // uploadArquivo(), que tem seu proprio bloqueio), mas os metadados
        // que nao tocam o arquivo continuam editaveis — titulo, descricao,
        // operacao, vencimento, valor/reajuste/prazo do contrato, flags de
        // risco e financeiro (a baixa financeira semanal precisa funcionar
        // com o documento ja assinado). Qualquer outro campo (ex.: partes,
        // pasta_id) permanece bloqueado nesse estado.
        if ($documento->status === Documento::STATUS_ASSINADO) {
            $camposLiberadosPosAssinatura = [
                'titulo', 'descricao', 'tipo_operacao', 'data_vencimento',
                'valor_contrato', 'indice_reajuste', 'prazo_meses',
                'possui_clausula_sensivel', 'notas_clausula_sensivel',
                'risco_ativo', 'risco_texto',
                'financeiro_direcao', 'financeiro_status', 'financeiro_liquidado_em',
                // Nao e metadado do documento em si — e uma flag de request que
                // controla a sincronizacao com vinculados (ver mais abaixo). Um
                // PUT de metadados legitimo pode vir acompanhado dela, e recusar
                // seria um falso positivo (revisao da Tarefa 2, minor 2).
                'sync_vinculados',
                // Organizar em pasta nao toca o conteudo -- e mover um
                // assinado para uma pasta sigilosa precisa funcionar.
                'pasta_id',
            ];

            // So o CORPO da requisicao conta (nunca a query string: um
            // `?empresa_id=` de contexto recusava o rename com 422 -- Ajustes
            // 09/26, slide 9), e so o que de fato MUDA: um campo protegido
            // reenviado com o mesmo valor que ja esta gravado nao e edicao.
            $corpo = $request->isJson() ? $request->json()->all() : $request->request->all();
            unset($corpo['empresa_id']);
            $camposForaDoEscopo = array_filter(
                array_diff(array_keys($corpo), $camposLiberadosPosAssinatura),
                function (string $campo) use ($corpo, $documento) {
                    if (!array_key_exists($campo, $documento->getAttributes())) {
                        return true; // relacao (partes, tags...) ou campo desconhecido
                    }

                    return (string) ($corpo[$campo] ?? '') !== (string) ($documento->getAttribute($campo) ?? '');
                }
            );
            if (!empty($camposForaDoEscopo)) {
                return response()->json([
                    'message' => 'Documentos assinados só permitem editar metadados (título, descrição, operação, vencimento, valores do contrato, riscos e financeiro).',
                ], 422);
            }
        }

        // A invariante financeira e avaliada sobre o estado resultante do
        // documento (o que ja estava gravado, sobrescrito pelo que o payload
        // mandar) — nao sobre o payload isolado. Um PUT parcial que so manda
        // `financeiro_status` nao pode ser recusado por "faltar" a direcao
        // quando o documento ja tem uma gravada; e um PUT que zera a direcao
        // sem tambem zerar status/data e recusado pela mesma regra de sempre.
        //
        // Mas isso so vale quando o payload mexe em algo financeiro. Um PUT
        // que so manda `titulo` nao pode ficar acoplado a essa invariante —
        // do contrario, um documento com direcao gravada sem status (fora do
        // controller) ficaria impossivel de renomear, com erro falando de
        // status financeiro.
        $camposFinanceiros = array_keys(FinanceiroDocumentoRequest::regras());
        $dadosParaValidar = $request->all();

        if ($request->hasAny($camposFinanceiros)) {
            $estadoFinanceiroAtual = [
                'financeiro_direcao' => $documento->financeiro_direcao,
                'financeiro_status' => $documento->financeiro_status,
                'financeiro_liquidado_em' => optional($documento->financeiro_liquidado_em)->toDateString(),
            ];
            $dadosParaValidar = array_merge(
                $dadosParaValidar,
                array_diff_key($estadoFinanceiroAtual, $request->only($camposFinanceiros))
            );
        }

        $validated = validator(
            $dadosParaValidar,
            array_merge([
                'titulo' => 'sometimes|required|string|max:255',
                'descricao' => 'nullable|string',
                'pasta_id' => 'nullable|exists:pastas,id',
                'valor_contrato' => 'nullable|numeric|min:0',
                'indice_reajuste' => 'nullable|string|max:50',
                'prazo_meses' => 'nullable|integer|min:1',
                'tipo_operacao' => 'nullable|string|max:100',
                'data_vencimento' => 'nullable|date',
                'obrigacoes' => 'nullable|string',
                'possui_clausula_sensivel' => 'nullable|boolean',
                'notas_clausula_sensivel' => 'nullable|string',
                'risco_ativo' => 'nullable|boolean',
                'risco_texto' => 'nullable|string',
                'partes' => 'nullable|array',
                'partes.*.parte_id' => 'required|exists:partes,id',
                'partes.*.papel' => 'required|string|max:100',
            ], FinanceiroDocumentoRequest::regras()),
            FinanceiroDocumentoRequest::mensagens()
        )->validate();

        if ($erroPasta = $this->recusarPastaInvalida($validated['pasta_id'] ?? null, $empresaId)) {
            return $erroPasta;
        }

        if (array_key_exists('tipo_operacao', $validated)) {
            $validated['tipo_operacao'] = $this->normalizarTipoOperacao($empresaId, $validated['tipo_operacao']);
        }

        try {
            DB::beginTransaction();

            $documento->update($validated);

            // Atualizar partes se fornecidas
            if (isset($validated['partes'])) {
                $documento->partes()->delete();
                foreach ($validated['partes'] as $parte) {
                    DocumentoParte::create([
                        'documento_id' => $documento->id,
                        'parte_id' => $parte['parte_id'],
                        'papel' => $parte['papel'],
                    ]);
                }
            }

            // Sincronizar campos compartilhados com documentos vinculados
            $camposSincronizaveis = ['titulo', 'descricao', 'data_vencimento'];
            $camposAlterados = array_intersect_key($validated, array_flip($camposSincronizaveis));
            $sincronizar = $request->input('sync_vinculados', true);

            if (!empty($camposAlterados) && $sincronizar) {
                // Buscar todos os documentos vinculados (nas duas direções)
                $vinculoIds = \App\Models\DocumentoVinculo::where('documento_id', $documento->id)
                    ->pluck('documento_vinculado_id')
                    ->merge(
                        \App\Models\DocumentoVinculo::where('documento_vinculado_id', $documento->id)
                            ->pluck('documento_id')
                    )
                    ->unique()
                    ->toArray();

                if (!empty($vinculoIds)) {
                    $docsVinculados = Documento::whereIn('id', $vinculoIds)->get();
                    foreach ($docsVinculados as $docVinculado) {
                        $docVinculado->update($camposAlterados);
                        $camposStr = implode(', ', array_keys($camposAlterados));
                        $docVinculado->registrarHistorico(
                            "Atualizado via vínculo",
                            "Campos sincronizados ({$camposStr}) a partir de \"{$documento->titulo}\"",
                            $request->user()
                        );
                    }
                }
            }

            // Registrar no histórico
            $documento->registrarHistorico('Documento atualizado', null, $request->user());

            DB::commit();

            return response()->json([
                'message' => 'Documento atualizado com sucesso!',
                'documento' => $documento->fresh(['pasta', 'partes.parte', 'historicos']),
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['message' => 'Erro ao atualizar documento: ' . $e->getMessage()], 500);
        }
    }

    /**
     * S8: um documento com envelope de assinatura ativo (enviado, aguardando
     * assinaturas) nao pode ser excluido — apagaria o registro local
     * enquanto o envelope segue vivo no provedor (ClickSign/ZapSign/DocuSign),
     * deixando signatarios assinando um documento que nao existe mais aqui.
     *
     * "Ativo" = documento no status enviado_assinatura E a assinatura mais
     * recente (qualquer provider) nao esta cancelada. Uma vez cancelado o
     * envelope, o status do documento reverte (ver cancelarAssinaturaMulti /
     * ClickSignController::cancelarAssinatura), entao esta checagem nao
     * bloqueia documentos ja assinados, cancelados ou nunca enviados.
     */
    private function possuiEnvelopeAssinaturaAtivo(Documento $documento): bool
    {
        if ($documento->status !== Documento::STATUS_ENVIADO_ASSINATURA) {
            return false;
        }

        $assinatura = $documento->assinaturaAtual ?? $documento->assinatura;

        return $assinatura !== null && $assinatura->status !== DocumentoAssinatura::STATUS_CANCELADO;
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $empresaId = $this->getEmpresaId($request);

        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        if (!PermissaoService::pode($request->user(), $empresaId, 'arquivos.excluir')) {
            return response()->json(['message' => 'Sem permissão para excluir documentos.'], 403);
        }

        $documento = Documento::where('empresa_id', $empresaId)->find($id);

        if (!$documento) {
            return response()->json(['message' => 'Documento não encontrado.'], 404);
        }

        if ($this->possuiEnvelopeAssinaturaAtivo($documento)) {
            return response()->json([
                'erro' => 'envelope_ativo',
                'mensagem' => 'Cancele o envelope de assinatura antes de excluir o documento.',
            ], 422);
        }

        try {
            DB::beginTransaction();

            // Deletar arquivo físico
            if ($documento->arquivo_path) {
                Storage::disk('public')->delete($documento->arquivo_path);
            }

            $documento->delete();

            DB::commit();

            return response()->json(['message' => 'Documento excluído com sucesso!']);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['message' => 'Erro ao excluir documento: ' . $e->getMessage()], 500);
        }
    }

    public function getConteudoHtml(Request $request, int $id): JsonResponse
    {
        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) return response()->json(['message' => 'Empresa não identificada'], 400);
        if (!PermissaoService::pode($request->user(), $empresaId, 'arquivos.visualizar')) {
            return response()->json(['message' => 'Sem permissão.'], 403);
        }

        $documento = Documento::where('empresa_id', $empresaId)->find($id);
        if (!$documento) return response()->json(['message' => 'Documento não encontrado.'], 404);

        // If already has saved HTML content, return it (unless force reconvert requested)
        if ($documento->conteudo_html && !$request->query('reconvert')) {
            return response()->json(['html' => $documento->conteudo_html]);
        }

        // For DOCX files, convert to HTML using PhpWord
        if (in_array($documento->tipo_arquivo, ['docx', 'doc']) && $documento->arquivo_path) {
            try {
                $filePath = Storage::disk('public')->path($documento->arquivo_path);

                // Extract embedded images from DOCX (ZIP) to base64 map
                $imageMap = [];
                $zip = new \ZipArchive();
                if ($zip->open($filePath) === true) {
                    for ($i = 0; $i < $zip->numFiles; $i++) {
                        $name = $zip->getNameIndex($i);
                        if (preg_match('/^word\/media\/(.+)$/i', $name, $m)) {
                            $imgData = $zip->getFromIndex($i);
                            $ext = pathinfo($m[1], PATHINFO_EXTENSION);
                            $mimeTypes = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'gif' => 'image/gif', 'bmp' => 'image/bmp', 'svg' => 'image/svg+xml'];
                            $mime = $mimeTypes[strtolower($ext)] ?? 'image/png';
                            $imageMap[$m[1]] = 'data:' . $mime . ';base64,' . base64_encode($imgData);
                        }
                    }
                    $zip->close();
                }

                $phpWord = \PhpOffice\PhpWord\IOFactory::load($filePath);
                $htmlWriter = \PhpOffice\PhpWord\IOFactory::createWriter($phpWord, 'HTML');

                ob_start();
                $htmlWriter->save('php://output');
                $fullHtml = ob_get_clean();

                // Extract body content
                $html = $fullHtml;
                if (preg_match('/<body[^>]*>(.*)<\/body>/si', $fullHtml, $matches)) {
                    $html = $matches[1];
                }

                // Extract inline styles from <style> tag and apply critical ones
                $styles = '';
                if (preg_match('/<style[^>]*>(.*?)<\/style>/si', $fullHtml, $styleMatches)) {
                    $styles = $styleMatches[1];
                }

                // Convert images to base64 data URIs
                $html = preg_replace_callback('/src=["\']([^"\']+)["\']/', function($m) use ($filePath, $imageMap) {
                    $src = $m[1];
                    if (strpos($src, 'data:') === 0) return $m[0]; // Already base64

                    // Check image map from DOCX ZIP
                    $basename = basename($src);
                    if (isset($imageMap[$basename])) {
                        return 'src="' . $imageMap[$basename] . '"';
                    }

                    // Try temp file path from PhpWord
                    if (file_exists($src)) {
                        $mime = mime_content_type($src);
                        $data = base64_encode(file_get_contents($src));
                        return 'src="data:' . $mime . ';base64,' . $data . '"';
                    }

                    // Try relative to document
                    $imgPath = dirname($filePath) . '/' . $src;
                    if (file_exists($imgPath)) {
                        $mime = mime_content_type($imgPath);
                        $data = base64_encode(file_get_contents($imgPath));
                        return 'src="data:' . $mime . ';base64,' . $data . '"';
                    }
                    return $m[0];
                }, $html);

                // Clean up PhpWord artifacts for TipTap compatibility
                // Remove empty paragraphs
                $html = preg_replace('/<p[^>]*>\s*(&nbsp;)?\s*<\/p>/', '', $html);

                // Use DOMDocument for proper HTML transformation
                $dom = new \DOMDocument('1.0', 'UTF-8');
                // Suppress warnings for malformed HTML
                libxml_use_internal_errors(true);
                $dom->loadHTML('<?xml encoding="UTF-8"><div id="root">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
                libxml_clear_errors();

                // Remove all div elements, replacing with their children
                $divs = $dom->getElementsByTagName('div');
                while ($divs->length > 0) {
                    $found = false;
                    foreach ($divs as $div) {
                        if ($div->getAttribute('id') === 'root') continue;
                        $parent = $div->parentNode;
                        while ($div->firstChild) {
                            $parent->insertBefore($div->firstChild, $div);
                        }
                        $parent->removeChild($div);
                        $found = true;
                        break; // Restart loop since DOM changed
                    }
                    if (!$found) break;
                }

                // Process spans: convert styling to semantic tags
                $spans = $dom->getElementsByTagName('span');
                $spansToProcess = [];
                foreach ($spans as $span) {
                    $spansToProcess[] = $span;
                }
                foreach ($spansToProcess as $span) {
                    $style = $span->getAttribute('style');
                    if (!$style && !$span->hasAttributes()) {
                        // Unwrap empty spans
                        $parent = $span->parentNode;
                        while ($span->firstChild) {
                            $parent->insertBefore($span->firstChild, $span);
                        }
                        $parent->removeChild($span);
                        continue;
                    }

                    $isBold = preg_match('/font-weight\s*:\s*(bold|[6-9]\d\d)/i', $style);
                    $isItalic = preg_match('/font-style\s*:\s*italic/i', $style);
                    $isUnderline = preg_match('/text-decoration\s*:[^;]*underline/i', $style);

                    // Build a clean style with only relevant properties
                    $cleanStyles = [];
                    if (preg_match('/font-size\s*:\s*([^;]+)/i', $style, $m)) $cleanStyles[] = 'font-size:' . trim($m[1]);
                    if (preg_match('/color\s*:\s*(#[0-9a-f]+|rgb[^)]+\))/i', $style, $m)) $cleanStyles[] = 'color:' . trim($m[1]);
                    if (preg_match('/background-color\s*:\s*([^;]+)/i', $style, $m)) $cleanStyles[] = 'background-color:' . trim($m[1]);

                    $parent = $span->parentNode;
                    $current = $span;

                    // Replace span with semantic wrapper
                    if ($cleanStyles) {
                        $span->setAttribute('style', implode(';', $cleanStyles));
                    } else {
                        // No style needed, unwrap
                        while ($span->firstChild) {
                            $parent->insertBefore($span->firstChild, $span);
                        }
                        // Get reference to last inserted child for wrapping
                        $prev = $span->previousSibling;
                        $parent->removeChild($span);
                        $current = $prev;
                        // Skip wrapping for now if unwrapped
                        if (!$isBold && !$isItalic && !$isUnderline) continue;
                    }

                    // Wrap in semantic tags
                    if ($isBold && $current && $current->parentNode) {
                        $strong = $dom->createElement('strong');
                        $current->parentNode->insertBefore($strong, $current);
                        $strong->appendChild($current);
                        $current = $strong;
                    }
                    if ($isItalic && $current && $current->parentNode) {
                        $em = $dom->createElement('em');
                        $current->parentNode->insertBefore($em, $current);
                        $em->appendChild($current);
                        $current = $em;
                    }
                    if ($isUnderline && $current && $current->parentNode) {
                        $u = $dom->createElement('u');
                        $current->parentNode->insertBefore($u, $current);
                        $u->appendChild($current);
                    }
                }

                // Extract the result from root div
                $root = $dom->getElementById('root');
                $html = '';
                if ($root) {
                    foreach ($root->childNodes as $child) {
                        $html .= $dom->saveHTML($child);
                    }
                }

                // Ensure tables have border for TipTap
                $html = preg_replace('/<table(?![^>]*border)/', '<table border="1"', $html);

                // Clean up whitespace
                $html = preg_replace('/\s+/', ' ', $html);
                $html = trim($html);

                return response()->json(['html' => $html]);
            } catch (\Exception $e) {
                Log::error('Erro ao converter DOCX para HTML: ' . $e->getMessage());
                return response()->json(['message' => 'Erro ao ler conteúdo do documento.'], 500);
            }
        }

        return response()->json(['html' => '']);
    }

    /**
     * Generate a temporary DOCX from HTML content and return it as a download (for live preview).
     */
    public function previewFromHtml(Request $request)
    {
        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) return response()->json(['message' => 'Empresa não identificada'], 400);

        $validated = $request->validate([
            'conteudo_html' => 'required|string',
        ]);

        try {
            $html = $validated['conteudo_html'];

            // Convert HTML to clean XHTML that PhpWord can parse
            $dom = new \DOMDocument('1.0', 'UTF-8');
            libxml_use_internal_errors(true);
            $dom->loadHTML(
                '<!DOCTYPE html><html><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8"></head><body>' . $html . '</body></html>',
                LIBXML_NOERROR | LIBXML_NOWARNING
            );
            libxml_clear_errors();

            // Extract body content as XHTML
            $body = $dom->getElementsByTagName('body')->item(0);
            $cleanHtml = '';
            if ($body) {
                foreach ($body->childNodes as $child) {
                    $cleanHtml .= $dom->saveXML($child);
                }
            }

            // Remove any XML declaration artifacts
            $cleanHtml = preg_replace('/<\?xml[^?]*\?>/', '', $cleanHtml);

            // Fallback if empty
            if (trim(strip_tags($cleanHtml)) === '') {
                $cleanHtml = '<p> </p>';
            }

            // Extra sanitization for PhpWord compatibility
            $cleanHtml = preg_replace('/\s+colspan\s*=\s*"[^"]*"/i', '', $cleanHtml);
            $cleanHtml = preg_replace('/\s+rowspan\s*=\s*"[^"]*"/i', '', $cleanHtml);
            $cleanHtml = preg_replace('/\s+bgcolor\s*=\s*"[^"]*"/i', '', $cleanHtml);
            $cleanHtml = preg_replace('/\s+data-[a-z-]+\s*=\s*"[^"]*"/i', '', $cleanHtml);
            $cleanHtml = preg_replace('/<\/?colgroup[^>]*>/i', '', $cleanHtml);
            $cleanHtml = preg_replace('/<col[^>]*\/?>/i', '', $cleanHtml);

            $phpWord = new \PhpOffice\PhpWord\PhpWord();
            $phpWord->setDefaultFontName('Calibri');
            $phpWord->setDefaultFontSize(11);

            $section = $phpWord->addSection([
                'marginTop' => \PhpOffice\PhpWord\Shared\Converter::cmToTwip(2.5),
                'marginBottom' => \PhpOffice\PhpWord\Shared\Converter::cmToTwip(2.5),
                'marginLeft' => \PhpOffice\PhpWord\Shared\Converter::cmToTwip(3),
                'marginRight' => \PhpOffice\PhpWord\Shared\Converter::cmToTwip(3),
            ]);

            $fullHtml = '<body>' . $cleanHtml . '</body>';
            \PhpOffice\PhpWord\Shared\Html::addHtml($section, $fullHtml, false, false);

            $tmpFile = tempnam(sys_get_temp_dir(), 'docx_preview_');
            $writer = \PhpOffice\PhpWord\IOFactory::createWriter($phpWord, 'Word2007');
            $writer->save($tmpFile);

            return response()->download($tmpFile, 'preview.docx', [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            ])->deleteFileAfterSend(true);
        } catch (\Exception $e) {
            \Illuminate\Support\Facades\Log::error('Erro ao gerar preview HTML: ' . $e->getMessage() . ' | Trace: ' . $e->getTraceAsString());
            return response()->json(['message' => 'Erro ao gerar preview: ' . $e->getMessage()], 500);
        }
    }

    public function salvarConteudo(Request $request, int $id): JsonResponse
    {
        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) return response()->json(['message' => 'Empresa não identificada'], 400);
        if (!PermissaoService::pode($request->user(), $empresaId, 'arquivos.editar')) {
            return response()->json(['message' => 'Sem permissão para editar documentos.'], 403);
        }

        $documento = Documento::where('empresa_id', $empresaId)->find($id);
        if (!$documento) return response()->json(['message' => 'Documento não encontrado.'], 404);

        // Bloquear edicao de conteudo de documentos assinados ou em PDF
        if ($documento->status === 'assinado') {
            return response()->json([
                'message' => 'Documentos assinados não podem ser editados.',
            ], 422);
        }
        if (strtolower((string) $documento->tipo_arquivo) === 'pdf') {
            return response()->json([
                'message' => 'Não é possível editar o conteúdo de arquivos PDF.',
            ], 422);
        }

        $validated = $request->validate([
            'conteudo_html' => 'required|string',
        ]);

        try {
            DB::beginTransaction();

            $html = $validated['conteudo_html'];

            // Save HTML content
            $documento->conteudo_html = $html;

            // Convert HTML to clean XHTML that PhpWord can parse
            $dom = new \DOMDocument('1.0', 'UTF-8');
            libxml_use_internal_errors(true);
            $dom->loadHTML(
                '<!DOCTYPE html><html><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8"></head><body>' . $html . '</body></html>',
                LIBXML_NOERROR | LIBXML_NOWARNING
            );
            libxml_clear_errors();

            $body = $dom->getElementsByTagName('body')->item(0);
            $cleanHtml = '';
            if ($body) {
                foreach ($body->childNodes as $child) {
                    $cleanHtml .= $dom->saveXML($child);
                }
            }
            $cleanHtml = preg_replace('/<\?xml[^?]*\?>/', '', $cleanHtml);
            if (trim(strip_tags($cleanHtml)) === '') {
                $cleanHtml = '<p> </p>';
            }

            // Extra sanitization for PhpWord compatibility
            // Remove attributes that PhpWord's XML parser can't handle
            $cleanHtml = preg_replace('/\s+colspan\s*=\s*"[^"]*"/i', '', $cleanHtml);
            $cleanHtml = preg_replace('/\s+rowspan\s*=\s*"[^"]*"/i', '', $cleanHtml);
            $cleanHtml = preg_replace('/\s+bgcolor\s*=\s*"[^"]*"/i', '', $cleanHtml);
            $cleanHtml = preg_replace('/\s+data-[a-z-]+\s*=\s*"[^"]*"/i', '', $cleanHtml);
            // Remove colgroup/col tags PhpWord doesn't understand
            $cleanHtml = preg_replace('/<\/?colgroup[^>]*>/i', '', $cleanHtml);
            $cleanHtml = preg_replace('/<col[^>]*\/?>/i', '', $cleanHtml);

            // Try to generate DOCX — if PhpWord fails, still save HTML
            $docxGenerated = false;
            $docxWarning = null;
            try {
                $phpWord = new \PhpOffice\PhpWord\PhpWord();
                $phpWord->setDefaultFontName('Calibri');
                $phpWord->setDefaultFontSize(11);

                $section = $phpWord->addSection([
                    'marginTop' => \PhpOffice\PhpWord\Shared\Converter::cmToTwip(2.5),
                    'marginBottom' => \PhpOffice\PhpWord\Shared\Converter::cmToTwip(2.5),
                    'marginLeft' => \PhpOffice\PhpWord\Shared\Converter::cmToTwip(3),
                    'marginRight' => \PhpOffice\PhpWord\Shared\Converter::cmToTwip(3),
                ]);

                $fullHtml = '<body>' . $cleanHtml . '</body>';
                \PhpOffice\PhpWord\Shared\Html::addHtml($section, $fullHtml, false, false);

                // Remove old file
                if ($documento->arquivo_path) {
                    Storage::disk('public')->delete($documento->arquivo_path);
                }

                // Save new DOCX
                $uniqueName = "doc_{$id}_" . time() . ".docx";
                $relativePath = "documentos/{$empresaId}/{$uniqueName}";
                $fullPath = Storage::disk('public')->path($relativePath);

                $dir = dirname($fullPath);
                if (!is_dir($dir)) mkdir($dir, 0755, true);

                $writer = \PhpOffice\PhpWord\IOFactory::createWriter($phpWord, 'Word2007');
                $writer->save($fullPath);

                $documento->arquivo_path = $relativePath;
                $documento->tipo_arquivo = 'docx';
                $documento->tamanho_arquivo = filesize($fullPath);
                $docxGenerated = true;
            } catch (\Exception $docxErr) {
                Log::warning('PhpWord DOCX generation failed, saving HTML only: ' . $docxErr->getMessage());
                $docxWarning = 'HTML salvo, mas o arquivo Word não pôde ser regenerado automaticamente.';
            }

            $documento->versao = $documento->versao + 1;
            $documento->save();

            $documento->registrarHistorico(
                "Conteúdo editado e salvo (v{$documento->versao})" . ($docxGenerated ? '' : ' [apenas HTML]'),
                null,
                $request->user()
            );

            DB::commit();

            // conteudo_html sempre muda aqui -- marca pendente (barato); a
            // extracao roda no comando agendado.
            (new TextoDocumentoService())->marcarPendente($documento);

            $msg = 'Documento salvo com sucesso!';
            if ($docxWarning) $msg .= ' ' . $docxWarning;

            return response()->json([
                'message' => $msg,
                'documento' => $documento->fresh(),
                'docx_generated' => $docxGenerated,
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Erro ao salvar conteúdo: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao salvar documento: ' . $e->getMessage()], 500);
        }
    }

    public function uploadArquivo(Request $request, int $id): JsonResponse
    {
        $empresaId = $this->getEmpresaId($request);

        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        if (!PermissaoService::pode($request->user(), $empresaId, 'arquivos.editar')) {
            return response()->json(['message' => 'Sem permissão para atualizar documentos.'], 403);
        }

        $documento = Documento::where('empresa_id', $empresaId)->find($id);

        if (!$documento) {
            return response()->json(['message' => 'Documento não encontrado.'], 404);
        }

        // Bloquear substituicao de arquivo de documentos assinados
        if ($documento->status === 'assinado') {
            return response()->json([
                'message' => 'Documentos assinados não podem ter o arquivo substituído.',
            ], 422);
        }

        $validated = $request->validate([
            'arquivo' => 'required|file|mimes:pdf,docx,doc|max:409600',
        ]);

        // Substituicao: so bloqueia se o arquivo novo for maior que o antigo e estourar o limite
        $tamanhoLiquido = $request->file('arquivo')->getSize() - (int) ($documento->tamanho_arquivo ?? 0);
        if ($tamanhoLiquido > 0) {
            $espaco = (new \App\Services\StorageQuotaService())->verificarEspacoDisponivel($empresaId, $tamanhoLiquido);
            if (!$espaco['permitido']) {
                return response()->json(['message' => $espaco['mensagem']], 422);
            }
        }

        try {
            DB::beginTransaction();

            // Remover arquivo anterior
            if ($documento->arquivo_path) {
                Storage::disk('public')->delete($documento->arquivo_path);
            }

            $file = $request->file('arquivo');
            $ext = $file->getClientOriginalExtension();
            $uniqueName = "doc_{$id}_" . time() . ".{$ext}";
            $arquivoPath = $file->storeAs("documentos/{$empresaId}", $uniqueName, 'public');

            $documento->update([
                'arquivo_path' => $arquivoPath,
                'tipo_arquivo' => $file->getClientOriginalExtension(),
                'tamanho_arquivo' => $file->getSize(),
                'versao' => $documento->versao + 1,
            ]);

            $documento->registrarHistorico(
                "Nova versão do arquivo enviada (v{$documento->versao})",
                null,
                $request->user()
            );

            DB::commit();

            // Arquivo trocado -- o texto extraido antes nao vale mais.
            (new TextoDocumentoService())->marcarPendente($documento);

            return response()->json([
                'message' => 'Arquivo atualizado com sucesso!',
                'documento' => $documento->fresh(),
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['message' => 'Erro ao atualizar arquivo: ' . $e->getMessage()], 500);
        }
    }

    public function alterarStatus(Request $request, int $id): JsonResponse
    {
        $empresaId = $this->getEmpresaId($request);

        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        if (!PermissaoService::pode($request->user(), $empresaId, 'arquivos.editar')) {
            return response()->json(['message' => 'Sem permissão para alterar status.'], 403);
        }

        $documento = Documento::where('empresa_id', $empresaId)->find($id);

        if (!$documento) {
            return response()->json(['message' => 'Documento não encontrado.'], 404);
        }

        $validated = $request->validate([
            'status' => 'required|in:rascunho,em_revisao,revisado,enviado_assinatura,assinado,em_execucao,finalizado,rescindido,cancelado,expirado',
            'observacao' => 'nullable|string',
        ]);

        try {
            DB::beginTransaction();

            $statusAnterior = $documento->status;
            $statusNovo = $validated['status'];

            $statusLabels = Documento::getStatusOptions();
            $labelAnterior = $statusLabels[$statusAnterior] ?? $statusAnterior;
            $labelNovo = $statusLabels[$statusNovo] ?? $statusNovo;

            $documento->update(['status' => $statusNovo]);

            $documento->registrarHistorico(
                "Status alterado: {$labelAnterior} → {$labelNovo}",
                $validated['observacao'] ?? null,
                $request->user()
            );

            DB::commit();

            return response()->json([
                'message' => 'Status alterado com sucesso!',
                'documento' => $documento->fresh(['historicos']),
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['message' => 'Erro ao alterar status: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Baixa o documento em um formato escolhido (pdf ou docx).
     * - HTML (conteudo_html) -> converte para PDF (DomPDF) ou DOCX (PhpWord)
     * - DOCX/DOC original    -> baixa direto OU converte para PDF (LibreOffice/fallback)
     * - PDF original         -> baixa direto; nao converte para Word
     */
    public function downloadFormato(Request $request, int $id, string $formato)
    {
        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }
        if (!PermissaoService::pode($request->user(), $empresaId, 'arquivos.visualizar')) {
            return response()->json(['message' => 'Sem permissão para baixar documentos.'], 403);
        }

        $formato = strtolower($formato);
        if (!in_array($formato, ['pdf', 'docx'])) {
            return response()->json(['message' => 'Formato inválido. Use pdf ou docx.'], 400);
        }

        $documento = Documento::where('empresa_id', $empresaId)->find($id);
        if (!$documento) {
            return response()->json(['message' => 'Documento não encontrado.'], 404);
        }

        $tituloSafe = str_replace(['/', '\\', ':', '*', '?', '"', '<', '>', '|'], '-', $documento->titulo ?: 'documento');
        $tmpFiles = [];

        try {
            // Caso 1: documento HTML (modelo manual)
            if ($documento->conteudo_html) {
                if ($formato === 'pdf') {
                    $html = $this->prepararHtmlParaExport($documento->conteudo_html);
                    $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadHTML($html)->setPaper('A4', 'portrait');
                    return $pdf->download($tituloSafe . '.pdf');
                }
                // formato === 'docx'
                $tmpDocx = tempnam(sys_get_temp_dir(), 'doc_') . '.docx';
                $tmpFiles[] = $tmpDocx;
                $phpWord = new \PhpOffice\PhpWord\PhpWord();
                $section = $phpWord->addSection();
                \PhpOffice\PhpWord\Shared\Html::addHtml($section, $this->prepararHtmlParaExport($documento->conteudo_html), false, false);
                $writer = \PhpOffice\PhpWord\IOFactory::createWriter($phpWord, 'Word2007');
                $writer->save($tmpDocx);
                return response()->download($tmpDocx, $tituloSafe . '.docx', [
                    'Content-Type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                ])->deleteFileAfterSend(true);
            }

            // Caso 2: documento com arquivo fisico
            if (!$documento->arquivo_path) {
                return response()->json(['message' => 'Este documento não possui arquivo nem conteúdo HTML.'], 404);
            }
            $extension = strtolower(pathinfo($documento->arquivo_path, PATHINFO_EXTENSION));
            $absPath = Storage::disk('public')->path($documento->arquivo_path);
            if (!file_exists($absPath)) {
                return response()->json(['message' => 'Arquivo não encontrado no servidor.'], 404);
            }

            if ($formato === $extension) {
                return response()->download($absPath, $tituloSafe . '.' . $extension);
            }

            if ($extension === 'pdf' && $formato === 'docx') {
                return response()->json([
                    'message' => 'Conversão de PDF para Word não é suportada. Faça o download original.',
                ], 422);
            }

            if (in_array($extension, ['doc', 'docx']) && $formato === 'pdf') {
                $converter = new \App\Services\PdfConverterService();
                $pdfRel = $converter->convertWordToPdf($documento->arquivo_path);
                if (!$pdfRel) {
                    return response()->json([
                        'message' => 'Não foi possível converter para PDF. Instale LibreOffice no servidor para habilitar.',
                    ], 422);
                }
                $absPdf = Storage::disk('public')->path($pdfRel);
                return response()->download($absPdf, $tituloSafe . '.pdf');
            }

            return response()->json(['message' => 'Conversão não suportada.'], 422);
        } catch (\Throwable $e) {
            Log::error('Erro ao baixar documento em formato ' . $formato, ['error' => $e->getMessage()]);
            foreach ($tmpFiles as $f) {
                if (file_exists($f)) @unlink($f);
            }
            return response()->json(['message' => 'Erro ao gerar download: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Baixa um ZIP com os arquivos de vários documentos selecionados (download em lote).
     * Segue o mesmo padrão de ProcuracaoController::downloadLote / CertidaoController::downloadLote.
     */
    public function downloadLote(Request $request)
    {
        try {
            $request->validate([
                'ids' => 'required|array|min:1',
                'ids.*' => 'integer|exists:documentos,id',
            ]);

            $empresaId = $this->getEmpresaId($request);

            if (!$empresaId) {
                return response()->json(['message' => 'Empresa não identificada'], 400);
            }

            if (!PermissaoService::pode($request->user(), $empresaId, 'arquivos.visualizar')) {
                return response()->json(['message' => 'Sem permissão para baixar documentos.'], 403);
            }

            $documentos = Documento::whereIn('id', $request->ids)
                ->where('empresa_id', $empresaId)
                ->whereNotNull('arquivo_path')
                ->get();

            if ($documentos->isEmpty()) {
                return response()->json(['message' => 'Nenhum documento com arquivo encontrado'], 404);
            }

            $zipFileName = 'documentos_' . date('Y-m-d_His') . '.zip';
            $zipPath = storage_path('app/temp/' . $zipFileName);

            if (!file_exists(storage_path('app/temp'))) {
                mkdir(storage_path('app/temp'), 0755, true);
            }

            $zip = new ZipArchive();
            if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                return response()->json(['message' => 'Erro ao criar arquivo ZIP'], 500);
            }

            foreach ($documentos as $documento) {
                if (!Storage::disk('public')->exists($documento->arquivo_path)) {
                    continue;
                }
                $fullPath = Storage::disk('public')->path($documento->arquivo_path);
                $extensao = pathinfo($fullPath, PATHINFO_EXTENSION);
                $nomeNoZip = "documento_{$documento->id}_{$documento->titulo}.{$extensao}";
                $nomeNoZip = preg_replace('/[^a-zA-Z0-9_\-\.]/', '_', $nomeNoZip);
                $zip->addFile($fullPath, $nomeNoZip);
            }

            $zip->close();

            return response()->download($zipPath, $zipFileName)->deleteFileAfterSend(true);
        } catch (\Exception $e) {
            Log::error('Erro ao criar ZIP de documentos: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao criar arquivo ZIP. Tente novamente.'], 500);
        }
    }

    /**
     * Devolve o conteudo do .docx pronto para edicao de texto (paragrafos + runs).
     * Preserva 100% do layout original — so o texto sera modificavel no salvamento.
     */
    public function conteudoEdicaoTexto(Request $request, int $id)
    {
        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }
        if (!PermissaoService::pode($request->user(), $empresaId, 'arquivos.visualizar')) {
            return response()->json(['message' => 'Sem permissão para visualizar documento.'], 403);
        }

        $documento = Documento::where('empresa_id', $empresaId)->find($id);
        if (!$documento) {
            return response()->json(['message' => 'Documento não encontrado.'], 404);
        }
        if (!$documento->arquivo_path) {
            return response()->json(['message' => 'Documento sem arquivo anexado.'], 422);
        }

        $ext = strtolower(pathinfo($documento->arquivo_path, PATHINFO_EXTENSION));
        if (!in_array($ext, ['doc', 'docx'])) {
            return response()->json(['message' => 'Edição de texto disponível apenas para arquivos .docx.'], 422);
        }

        $service = new \App\Services\DocxRunsService();
        $paragrafos = $service->extract($documento->arquivo_path);
        if ($paragrafos === null) {
            return response()->json(['message' => 'Não foi possível ler o conteúdo do .docx.'], 500);
        }

        return response()->json([
            'titulo' => $documento->titulo,
            'versao' => $documento->versao ?? 1,
            'paragrafos' => $paragrafos,
        ]);
    }

    /**
     * Salva edicoes de texto no .docx mantendo formatacao, tabelas, imagens, etc.
     */
    public function salvarDocxTexto(Request $request, int $id)
    {
        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }
        if (!PermissaoService::pode($request->user(), $empresaId, 'arquivos.editar')) {
            return response()->json(['message' => 'Sem permissão para editar documento.'], 403);
        }

        $documento = Documento::where('empresa_id', $empresaId)->find($id);
        if (!$documento) {
            return response()->json(['message' => 'Documento não encontrado.'], 404);
        }
        if ($documento->status === 'assinado') {
            return response()->json([
                'message' => 'Documentos assinados não podem ser editados.',
            ], 422);
        }
        if (!$documento->arquivo_path) {
            return response()->json(['message' => 'Documento sem arquivo anexado.'], 422);
        }

        $ext = strtolower(pathinfo($documento->arquivo_path, PATHINFO_EXTENSION));
        if (!in_array($ext, ['doc', 'docx'])) {
            return response()->json(['message' => 'Apenas .docx pode ser editado por aqui.'], 422);
        }

        $runs = $request->input('runs', []);
        $formatos = $request->input('formatos', []);
        if ((!is_array($runs) || empty($runs)) && (!is_array($formatos) || empty($formatos))) {
            return response()->json(['message' => 'Nenhuma edição recebida.'], 422);
        }

        $service = new \App\Services\DocxRunsService();
        $newPath = $service->applyEdits(
            $documento->arquivo_path,
            is_array($runs) ? $runs : [],
            is_array($formatos) ? $formatos : []
        );
        if (!$newPath) {
            return response()->json(['message' => 'Não foi possível salvar as edições no .docx.'], 500);
        }

        $documento->versao = ($documento->versao ?? 1) + 1;
        $documento->save();

        // O DocxRunsService reescreve o MESMO arquivo_path -- o path nao
        // muda, mas os bytes mudam, e e por isso que so marcar pendente e
        // seguro aqui: a idempotencia por hash de TextoDocumentoService::
        // extrair() detecta a mudanca sozinha.
        (new TextoDocumentoService())->marcarPendente($documento);

        return response()->json([
            'message' => 'Documento atualizado com sucesso.',
            'versao' => $documento->versao,
        ]);
    }

    /**
     * Envolve o HTML do documento com estilos de pagina A4 para export.
     */
    private function prepararHtmlParaExport(string $html): string
    {
        return '<!DOCTYPE html><html lang="pt-BR"><head><meta charset="UTF-8"><style>'
             . 'body{font-family: DejaVu Sans, Arial, sans-serif; font-size: 12pt; line-height: 1.5; color: #000;}'
             . 'h1,h2,h3,h4{margin: 0.6em 0 0.3em; font-weight: bold;}'
             . 'p{margin: 0 0 0.6em;} table{border-collapse: collapse; width: 100%;} td,th{border:1px solid #999; padding:6px;}'
             . 'ul,ol{margin: 0 0 0.6em 1.2em;}'
             . '</style></head><body>' . $html . '</body></html>';
    }

    public function download(Request $request, int $id)
    {
        $empresaId = $this->getEmpresaId($request);

        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        if (!PermissaoService::pode($request->user(), $empresaId, 'arquivos.visualizar')) {
            return response()->json(['message' => 'Sem permissão para baixar documentos.'], 403);
        }

        $documento = Documento::where('empresa_id', $empresaId)
            ->with(['assinatura', 'assinaturaAtual'])
            ->find($id);

        if (!$documento) {
            return response()->json(['message' => 'Documento não encontrado.'], 404);
        }

        // Se o doc faz parte de um envelope mesclado (multiplos docs > 1 envelope no ZapSign),
        // serve o PDF mesclado para que "Ver" mostre o envelope inteiro.
        $assinatura = $documento->assinaturaAtual ?? $documento->assinatura;
        if ($assinatura && $assinatura->provider_envelope_id) {
            $envelopePath = "envelopes/{$assinatura->provider}/{$assinatura->provider_envelope_id}.pdf";
            $compartilhado = DocumentoAssinatura::where('provider_envelope_id', $assinatura->provider_envelope_id)
                ->where('documento_id', '!=', $documento->id)
                ->exists();
            if ($compartilhado && Storage::disk('public')->exists($envelopePath)) {
                $filename = 'envelope-' . $assinatura->provider_envelope_id . '.pdf';
                return response()->download(Storage::disk('public')->path($envelopePath), $filename);
            }
        }

        if (!$documento->arquivo_path) {
            return response()->json(['message' => 'Este documento não possui arquivo anexado.'], 404);
        }

        $path = Storage::disk('public')->path($documento->arquivo_path);

        if (!file_exists($path)) {
            return response()->json(['message' => 'Arquivo não encontrado no servidor.'], 404);
        }

        // Sanitizar o nome do arquivo removendo caracteres inválidos
        $filename = str_replace(['/', '\\', ':', '*', '?', '"', '<', '>', '|'], '-', $documento->titulo);
        $filename = $filename . '.' . $documento->tipo_arquivo;

        return response()->download($path, $filename);
    }

    /**
     * Monta a lista de signatarios sugerida pro modal "Enviar para Assinatura
     * Digital" (Arquivos) -- uma linha por parte vinculada ao documento
     * (nome/e-mail do representante legal se for PJ), e mais uma linha pro
     * cônjuge de cada parte cujo modelo tenha âncora de cônjuge
     * ({{ASSINATURA_CONJUGE_PARTE_N}}/{{RUBRICA_CONJUGE_PARTE_N}}) — desde
     * que a parte tenha cônjuge cadastrado (S23). Cônjuge sem e-mail ainda
     * entra na lista (com e-mail vazio); é a validação de envio do modal que
     * bloqueia o envio sem e-mail, em vez de descartar o cônjuge em silêncio.
     */
    public function signatariosSugeridos(Request $request, int $id): JsonResponse
    {
        $empresaId = $this->getEmpresaId($request);

        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        if (!PermissaoService::pode($request->user(), $empresaId, 'arquivos.visualizar')) {
            return response()->json(['message' => 'Sem permissão para visualizar documentos.'], 403);
        }

        $documento = Documento::where('empresa_id', $empresaId)
            ->with([
                'modelo:id,partes_labels',
                'modelo.campos:id,modelo_id,variavel',
                $this->parteDocumentoSelect(),
            ])
            ->find($id);

        if (!$documento) {
            return response()->json(['message' => 'Documento não encontrado.'], 404);
        }

        return response()->json(['signatarios' => SignatarioAssinaturaService::montar($documento)]);
    }

    /**
     * Verifica se o arquivo .docx atual do documento ainda contém variáveis
     * "{{VAR}}" sem substituir — cobre o caso em que o usuário digitou uma
     * variável nova diretamente no editor OnlyOffice (etapa "Editor" do
     * assistente de geração), depois da substituição já ter rodado: essa
     * variável nunca é preenchida automaticamente, então fica sobrando no
     * texto final. Usado pra avisar antes de avançar pra assinatura.
     */
    public function variaveisPendentes(Request $request, int $id)
    {
        $empresaId = $this->getEmpresaId($request);

        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        $documento = Documento::where('empresa_id', $empresaId)->find($id);

        if (!$documento) {
            return response()->json(['message' => 'Documento não encontrado.'], 404);
        }

        if (!$documento->arquivo_path || !str_ends_with(strtolower($documento->arquivo_path), '.docx')) {
            return response()->json(['variaveis' => []]);
        }

        $path = Storage::disk('public')->path($documento->arquivo_path);
        if (!is_file($path)) {
            return response()->json(['variaveis' => []]);
        }

        $variaveis = [];
        try {
            $zip = new \ZipArchive();
            if ($zip->open($path) === true) {
                $xml = $zip->getFromName('word/document.xml');
                $zip->close();
                if ($xml !== false) {
                    $texto = strip_tags($xml);
                    $reservadas = ['se_inicio', 'se_fim'];
                    if (preg_match_all('/\{\{\s*([^}]+?)\s*\}\}/', $texto, $matches)) {
                        foreach (array_unique($matches[1]) as $v) {
                            if (in_array($v, $reservadas, true)) continue;
                            if (VariavelAssinatura::eAncora($v)) continue;
                            $variaveis[] = $v;
                        }
                    }
                }
            }
        } catch (\Throwable $e) {
            Log::warning('Erro ao verificar variáveis pendentes do documento: ' . $e->getMessage());
        }

        return response()->json(['variaveis' => $variaveis]);
    }

    /**
     * Baixa o documento assinado da ClickSign
     */
    /**
     * Resolve a assinatura "atual" do documento (a mais relevante entre os providers).
     * Retorna [DocumentoAssinatura, providerId, envelopeId, documentId] ou null.
     */
    public function resolverAssinaturaAtual(Documento $documento): ?array
    {
        $assinatura = $documento->assinaturaAtual ?? $documento->assinatura;
        if (!$assinatura) return null;

        $providerId = $assinatura->provider ?: \App\Models\DocumentoAssinatura::PROVIDER_CLICKSIGN;
        $envelopeId = $assinatura->provider_envelope_id ?: $assinatura->clicksign_envelope_id;
        $documentId = $assinatura->provider_document_id ?: $assinatura->clicksign_document_id;
        return [$assinatura, $providerId, $envelopeId, $documentId];
    }

    /**
     * Devolve URL ou bytes do PDF assinado (depende do provider).
     * @return array{url?:string, bytes?:string, mensagem?:string, status:int}
     */
    public function obterPdfAssinado(int $empresaId, string $providerId, ?string $envelopeId, ?string $documentId): array
    {
        if (!$envelopeId) {
            return ['mensagem' => 'IDs do envelope nao encontrados.', 'status' => 404];
        }

        switch ($providerId) {
            case \App\Models\DocumentoAssinatura::PROVIDER_CLICKSIGN:
                $svc = \App\Services\ClickSignService::forEmpresa($empresaId);
                if (!$svc) return ['mensagem' => 'ClickSign nao configurado para esta empresa.', 'status' => 400];
                $url = $svc->downloadDocumentoAssinado($envelopeId, (string) $documentId);
                if (!$url) return ['mensagem' => 'Nao foi possivel obter o PDF assinado no ClickSign.', 'status' => 400];
                return ['url' => $url, 'status' => 200];

            case \App\Models\DocumentoAssinatura::PROVIDER_ZAPSIGN:
                $svc = \App\Services\ZapSignService::forEmpresa($empresaId);
                if (!$svc) return ['mensagem' => 'ZapSign nao configurado para esta empresa.', 'status' => 400];
                // Para ZapSign o token do documento eh o "provider_document_id"
                $url = $svc->downloadDocumentoAssinado((string) $documentId);
                if (!$url) return ['mensagem' => 'Nao foi possivel obter o PDF assinado no ZapSign.', 'status' => 400];
                return ['url' => $url, 'status' => 200];

            case \App\Models\DocumentoAssinatura::PROVIDER_DOCUSIGN:
                $svc = \App\Services\DocuSignService::forEmpresa($empresaId);
                if (!$svc) return ['mensagem' => 'DocuSign nao configurado para esta empresa.', 'status' => 400];
                // DocuSign devolve bytes diretos; documentId 'combined' baixa o envelope inteiro
                $bytes = $svc->downloadDocumentoAssinado($envelopeId, $documentId ?: 'combined');
                if (!$bytes) return ['mensagem' => 'Nao foi possivel obter o PDF assinado no DocuSign.', 'status' => 400];
                return ['bytes' => $bytes, 'status' => 200];
        }

        return ['mensagem' => 'Provider desconhecido', 'status' => 422];
    }

    public function downloadAssinado(Request $request, int $id)
    {
        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) return response()->json(['message' => 'Empresa não identificada'], 400);

        $documento = Documento::where('empresa_id', $empresaId)
            ->with(['assinatura', 'assinaturaAtual'])
            ->find($id);

        if (!$documento) return response()->json(['message' => 'Documento não encontrado'], 404);

        $resolvido = $this->resolverAssinaturaAtual($documento);
        if (!$resolvido) {
            return response()->json(['message' => 'Este documento não possui registro de assinatura.'], 404);
        }
        [, $providerId, $envelopeId, $documentId] = $resolvido;

        $resultado = $this->obterPdfAssinado($empresaId, $providerId, $envelopeId, $documentId);
        if ($resultado['status'] !== 200) {
            return response()->json(['message' => $resultado['mensagem']], $resultado['status']);
        }

        if (isset($resultado['url'])) {
            return response()->json([
                'download_url' => $resultado['url'],
                'message' => 'URL de download obtida com sucesso',
            ]);
        }
        // DocuSign: devolveu bytes; salva temp e retorna URL (ou stream direto)
        // Para padronizar, retornamos o data URL inline base64 — o frontend faz window.open
        $dataUrl = 'data:application/pdf;base64,' . base64_encode($resultado['bytes']);
        return response()->json([
            'download_url' => $dataUrl,
            'message' => 'PDF obtido (inline base64)',
        ]);
    }

    /**
     * Streamar o PDF assinado como binario para preview embutido.
     * GET /empresa/documentos/{documento}/preview-assinado
     */
    public function previewAssinado(Request $request, int $id)
    {
        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) return response()->json(['message' => 'Empresa não identificada'], 400);

        $documento = Documento::where('empresa_id', $empresaId)
            ->with(['assinatura', 'assinaturaAtual'])
            ->find($id);

        if (!$documento) return response()->json(['message' => 'Documento não encontrado'], 404);

        $resolvido = $this->resolverAssinaturaAtual($documento);
        if (!$resolvido) {
            return response()->json(['message' => 'Este documento não possui registro de assinatura.'], 404);
        }
        [, $providerId, $envelopeId, $documentId] = $resolvido;

        $resultado = $this->obterPdfAssinado($empresaId, $providerId, $envelopeId, $documentId);
        if ($resultado['status'] !== 200) {
            return response()->json(['message' => $resultado['mensagem']], $resultado['status']);
        }

        $filename = ($documento->titulo ?: ('documento-' . $documento->id)) . '-assinado.pdf';

        try {
            // Se ja temos os bytes (DocuSign), devolve direto
            if (isset($resultado['bytes'])) {
                return response($resultado['bytes'], 200, [
                    'Content-Type' => 'application/pdf',
                    'Content-Disposition' => 'inline; filename="' . $filename . '"',
                    'Cache-Control' => 'no-store',
                ]);
            }
            // Caso contrario (URL), faz o fetch server-side pra evitar CORS
            $resp = \Illuminate\Support\Facades\Http::timeout(30)->get($resultado['url']);
            if (!$resp->ok()) {
                return response()->json(['message' => 'Falha ao obter o PDF assinado.'], 502);
            }
            return response($resp->body(), 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'inline; filename="' . $filename . '"',
                'Cache-Control' => 'no-store',
            ]);
        } catch (\Throwable $e) {
            Log::error('Erro ao buscar PDF assinado: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao obter PDF assinado.'], 500);
        }
    }

    public function getStatusOptions(): JsonResponse
    {
        return response()->json(Documento::getStatusOptions());
    }

    /**
     * Gerar aditivo a partir de um documento existente
     */
    public function gerarAditivo(Request $request, int $id): JsonResponse
    {
        $empresaId = $this->getEmpresaId($request);

        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        if (!PermissaoService::pode($request->user(), $empresaId, 'arquivos.cadastrar')) {
            return response()->json(['message' => 'Sem permissão para criar aditivo.'], 403);
        }

        $documentoPai = Documento::where('id', $id)
            ->where('empresa_id', $empresaId)
            ->first();

        if (!$documentoPai) {
            return response()->json(['message' => 'Documento não encontrado.'], 404);
        }

        $validated = $request->validate([
            'titulo' => 'required|string|max:255',
            'descricao' => 'nullable|string',
            'motivo' => 'required|string|max:500',
            'valor_contrato' => 'nullable|numeric|min:0',
            'indice_reajuste' => 'nullable|string|max:50',
            'prazo_meses' => 'nullable|integer|min:1',
            'data_vencimento' => 'nullable|date',
            'arquivo' => 'nullable|file|mimes:pdf,docx,doc|max:409600', // 400MB
        ], [
            'titulo.required' => 'O título do aditivo é obrigatório.',
            'motivo.required' => 'O motivo do aditivo é obrigatório.',
            'arquivo.mimes' => 'O arquivo deve ser PDF ou DOCX.',
            'arquivo.max' => 'O arquivo não pode ter mais de 400MB.',
        ]);

        if ($request->hasFile('arquivo')) {
            $espaco = (new \App\Services\StorageQuotaService())->verificarEspacoDisponivel($empresaId, $request->file('arquivo')->getSize());
            if (!$espaco['permitido']) {
                return response()->json(['message' => $espaco['mensagem']], 422);
            }
        }

        try {
            DB::beginTransaction();

            // Upload do arquivo se fornecido
            $arquivoPath = null;
            $tipoArquivo = null;
            $tamanhoArquivo = null;

            if ($request->hasFile('arquivo')) {
                $file = $request->file('arquivo');
                $tipoArquivo = $file->getClientOriginalExtension();
                $tamanhoArquivo = $file->getSize();
                $arquivoPath = $file->store("documentos/{$empresaId}/aditivos", 'public');
            }

            // Contar aditivos existentes para determinar número
            $numeroAditivo = Documento::where('parent_id', $documentoPai->id)->count() + 1;

            $aditivo = Documento::create([
                'empresa_id' => $empresaId,
                'pasta_id' => $documentoPai->pasta_id,
                'contrato_id' => $documentoPai->contrato_id,
                'parent_id' => $documentoPai->id,
                'titulo' => $validated['titulo'],
                'descricao' => $validated['descricao'] ?? "Aditivo #{$numeroAditivo}: {$validated['motivo']}",
                'status' => Documento::STATUS_RASCUNHO,
                'tipo_operacao' => $documentoPai->tipo_operacao,
                'valor_contrato' => $validated['valor_contrato'] ?? $documentoPai->valor_contrato,
                'indice_reajuste' => $validated['indice_reajuste'] ?? $documentoPai->indice_reajuste,
                'prazo_meses' => $validated['prazo_meses'] ?? $documentoPai->prazo_meses,
                'data_vencimento' => $validated['data_vencimento'] ?? $documentoPai->data_vencimento,
                'is_externo' => false,
                'tipo_arquivo' => $tipoArquivo,
                'arquivo_path' => $arquivoPath,
                'tamanho_arquivo' => $tamanhoArquivo,
                'versao' => $numeroAditivo + 1,
                'created_by' => $request->user()->id,
            ]);

            // Copiar partes do documento pai
            foreach ($documentoPai->partes as $parte) {
                DocumentoParte::create([
                    'documento_id' => $aditivo->id,
                    'parte_id' => $parte->parte_id,
                    'papel' => $parte->papel,
                ]);
            }

            // Registrar histórico no aditivo
            $aditivo->registrarHistorico(
                'Aditivo criado',
                "Motivo: {$validated['motivo']}",
                $request->user()
            );

            // Registrar histórico no documento pai
            $documentoPai->registrarHistorico(
                'Aditivo gerado',
                "Aditivo #{$numeroAditivo}: {$aditivo->titulo}",
                $request->user()
            );

            DB::commit();

            if ($arquivoPath) {
                (new TextoDocumentoService())->marcarPendente($aditivo);
            }

            return response()->json([
                'message' => "Aditivo #{$numeroAditivo} criado com sucesso!",
                'aditivo' => $aditivo->load(['pasta', 'partes.parte', 'historicos']),
            ], 201);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['message' => 'Erro ao criar aditivo: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Move documento para outra pasta
     * POST /empresa/documentos/{id}/mover-pasta
     */
    public function moverPasta(Request $request, int $id): JsonResponse
    {
        $empresaId = $this->getEmpresaId($request);

        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        if (!PermissaoService::pode($request->user(), $empresaId, 'arquivos.editar')) {
            return response()->json(['message' => 'Sem permissão para mover documentos.'], 403);
        }

        $documento = Documento::where('id', $id)
            ->where('empresa_id', $empresaId)
            ->first();

        if (!$documento) {
            return response()->json(['message' => 'Documento não encontrado'], 404);
        }

        $validated = $request->validate([
            'pasta_id' => 'nullable|exists:pastas,id',
        ]);

        $pastaAnterior = $documento->pasta?->nome ?? 'Sem pasta';
        $pastaNova = null;

        if ($validated['pasta_id']) {
            $pastaNova = \App\Models\Pasta::find($validated['pasta_id']);
            if (!$pastaNova || $pastaNova->empresa_id !== $empresaId) {
                return response()->json(['message' => 'Pasta não encontrada'], 404);
            }
        }

        try {
            DB::beginTransaction();

            $documento->update([
                'pasta_id' => $validated['pasta_id'],
            ]);

            // Registrar histórico
            $documento->registrarHistorico(
                'Documento movido',
                "De '{$pastaAnterior}' para '" . ($pastaNova?->nome ?? 'Sem pasta') . "'",
                $request->user()
            );

            DB::commit();

            return response()->json([
                'message' => 'Documento movido com sucesso!',
                'documento' => $documento->fresh(['pasta']),
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['message' => 'Erro ao mover documento: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Vincular documento a outro documento
     * POST /empresa/documentos/{id}/vincular
     */
    public function vincular(Request $request, int $id): JsonResponse
    {
        try {
            $empresaId = $this->getEmpresaId($request);

            $documento = Documento::where('empresa_id', $empresaId)->findOrFail($id);

            if (!PermissaoService::pode($request->user(), $empresaId, 'arquivos.editar')) {
                return response()->json(['message' => 'Sem permissão para vincular documentos'], 403);
            }

            $request->validate([
                'documento_vinculado_id' => 'required|exists:documentos,id',
                'tipo_vinculo' => 'nullable|string|max:50',
                'observacao' => 'nullable|string|max:500',
            ]);

            $documentoVinculadoId = $request->input('documento_vinculado_id');

            // Verifica se não está tentando vincular a si mesmo
            if ($id == $documentoVinculadoId) {
                return response()->json(['message' => 'Não é possível vincular um documento a si mesmo'], 400);
            }

            // Verifica se documento vinculado pertence à mesma empresa
            $documentoVinculado = Documento::where('empresa_id', $empresaId)->find($documentoVinculadoId);
            if (!$documentoVinculado) {
                return response()->json(['message' => 'Documento a vincular não encontrado'], 404);
            }

            // Verifica se já existe vínculo
            $vinculoExistente = \App\Models\DocumentoVinculo::where('documento_id', $id)
                ->where('documento_vinculado_id', $documentoVinculadoId)
                ->first();

            if ($vinculoExistente) {
                return response()->json(['message' => 'Vínculo já existe'], 400);
            }

            // Cria o vínculo
            $vinculo = \App\Models\DocumentoVinculo::create([
                'documento_id' => $id,
                'documento_vinculado_id' => $documentoVinculadoId,
                'tipo_vinculo' => $request->input('tipo_vinculo', 'relacionado'),
                'observacao' => $request->input('observacao'),
            ]);

            // Registra no histórico
            $documento->registrarHistorico(
                'Documento vinculado',
                'Vinculado a: ' . $documentoVinculado->titulo,
                $request->user()
            );

            return response()->json([
                'message' => 'Documento vinculado com sucesso',
                'vinculo' => $vinculo->load('documentoVinculado'),
            ]);
        } catch (\Exception $e) {
            return response()->json(['message' => 'Erro ao vincular documento: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Desvincular documento
     * DELETE /empresa/documentos/{id}/vincular/{vinculoId}
     */
    public function desvincular(Request $request, int $id, int $vinculoId): JsonResponse
    {
        try {
            $empresaId = $this->getEmpresaId($request);

            $documento = Documento::where('empresa_id', $empresaId)->findOrFail($id);

            if (!PermissaoService::pode($request->user(), $empresaId, 'arquivos.editar')) {
                return response()->json(['message' => 'Sem permissão para desvincular documentos'], 403);
            }

            $vinculo = \App\Models\DocumentoVinculo::where('id', $vinculoId)
                ->where('documento_id', $id)
                ->first();

            if (!$vinculo) {
                return response()->json(['message' => 'Vínculo não encontrado'], 404);
            }

            $tituloVinculado = $vinculo->documentoVinculado->titulo ?? 'Documento';

            $vinculo->delete();

            // Registra no histórico
            $documento->registrarHistorico(
                'Vínculo removido',
                'Desvinculado de: ' . $tituloVinculado,
                $request->user()
            );

            return response()->json(['message' => 'Vínculo removido com sucesso']);
        } catch (\Exception $e) {
            return response()->json(['message' => 'Erro ao desvincular documento: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Listar documentos disponíveis para vinculação (exceto o próprio)
     * GET /empresa/documentos/{id}/disponiveis-vincular
     */
    public function documentosDisponiveisVincular(Request $request, int $id): JsonResponse
    {
        try {
            $empresaId = $this->getEmpresaId($request);

            $documento = Documento::where('empresa_id', $empresaId)->findOrFail($id);

            // Buscar IDs já vinculados
            $jaVinculados = \App\Models\DocumentoVinculo::where('documento_id', $id)
                ->pluck('documento_vinculado_id')
                ->toArray();

            // Adicionar o próprio documento à lista de exclusão
            $jaVinculados[] = $id;

            // Buscar documentos disponíveis
            $documentos = Documento::where('empresa_id', $empresaId)
                ->whereNotIn('id', $jaVinculados)
                ->select('id', 'titulo', 'status', 'tipo_arquivo', 'created_at')
                ->orderBy('titulo')
                ->get();

            return response()->json($documentos);
        } catch (\Exception $e) {
            return response()->json(['message' => 'Erro ao buscar documentos: ' . $e->getMessage()], 500);
        }
    }

    // ─── Template/Contract Generation Methods ────────────────────────────

    /**
     * `exists:pastas,id` so garante que a pasta existe -- nao que e DESTA
     * empresa nem que o usuario enxerga. `Pasta` aplica o escopo de pasta
     * sigilosa, entao a busca abaixo ja recusa uma sigilosa sem acesso.
     */
    private function recusarPastaInvalida(?int $pastaId, int $empresaId): ?\Illuminate\Http\JsonResponse
    {
        if ($pastaId === null) {
            return null;
        }

        $pasta = \App\Models\Pasta::where('empresa_id', $empresaId)->find($pastaId);

        return $pasta ? null : response()->json(['message' => 'Pasta inválida ou sem acesso.'], 422);
    }

    /**
     * Create a document from a template (rascunho)
     * POST /empresa/documentos/gerar
     */
    public function storeFromTemplate(Request $request): JsonResponse
    {
        $empresaId = $this->getEmpresaId($request);

        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        // Gerar exige criar documento E poder usar modelo. A segunda separa
        // quem produz documento de quem altera o modelo de onde ele sai.
        if (!PermissaoService::pode($request->user(), $empresaId, 'arquivos.cadastrar')
            || !PermissaoService::pode($request->user(), $empresaId, 'modelos.usar')) {
            return response()->json(['message' => 'Sem permissão para gerar documentos'], 403);
        }

        $validated = $request->validate([
            'modelo_id' => 'required|exists:modelos,id',
            'titulo' => 'required|string|max:255',
            'partes' => 'nullable|array',
            'partes.*.parte_id' => 'required|exists:partes,id',
            'partes.*.papel' => 'required|string|in:PARTE_1,PARTE_2,PARTE_3,PARTE_4,PARTE_5,PARTE_6,PARTE_7,PARTE_8,PARTE_9,PARTE_10,PARTE_11,PARTE_12,PARTE_13,PARTE_14,PARTE_15',
            'dados_preenchidos' => 'nullable|array',
            'descricao' => 'nullable|string',
            'pasta_id' => 'nullable|exists:pastas,id',
            'risco_ativo' => 'nullable|boolean',
            'risco_texto' => 'nullable|string',
            'possui_clausula_sensivel' => 'nullable|boolean',
            'notas_clausula_sensivel' => 'nullable|string',
        ]);

        if ($erroPasta = $this->recusarPastaInvalida($validated['pasta_id'] ?? null, $empresaId)) {
            return $erroPasta;
        }

        try {
            $documento = DB::transaction(function () use ($request, $validated, $empresaId) {
                $modelo = Modelo::with('campos')->findOrFail($validated['modelo_id']);

                if ($modelo->empresa_id !== $empresaId) {
                    throw new \Exception('Modelo não pertence a esta empresa');
                }

                // Nunca confia no valor de campos percentual/calculado que o
                // frontend mandou — recalcula/valida aqui, na criacao, pra ja
                // gravar o dado correto (finalizar() so usa o que foi salvo).
                $dadosResolvidos = $this->resolverCamposEspeciais($modelo, $validated['dados_preenchidos'] ?? []);

                $documento = Documento::create([
                    'empresa_id' => $empresaId,
                    'modelo_id' => $validated['modelo_id'],
                    'dados_preenchidos' => $dadosResolvidos,
                    'titulo' => $validated['titulo'],
                    'descricao' => $validated['descricao'] ?? null,
                    'pasta_id' => $validated['pasta_id'] ?? null,
                    'status' => 'rascunho',
                    'is_externo' => false,
                    'versao' => 1,
                    'created_by' => $request->user()->id,
                    'risco_ativo' => $validated['risco_ativo'] ?? false,
                    'risco_texto' => $validated['risco_ativo'] ?? false ? ($validated['risco_texto'] ?? null) : null,
                    'possui_clausula_sensivel' => $validated['possui_clausula_sensivel'] ?? false,
                    'notas_clausula_sensivel' => $validated['possui_clausula_sensivel'] ?? false ? ($validated['notas_clausula_sensivel'] ?? null) : null,
                ]);

                // Save partes
                foreach ($validated['partes'] ?? [] as $index => $p) {
                    DocumentoParte::create([
                        'documento_id' => $documento->id,
                        'parte_id' => $p['parte_id'],
                        'papel' => $p['papel'],
                    ]);
                }

                $documento->registrarHistorico(
                    'Documento criado como rascunho',
                    'Gerado a partir do modelo: ' . $modelo->nome,
                    $request->user()
                );

                return $documento;
            });

            return response()->json([
                'message' => 'Documento criado como rascunho! Finalize-o para gerar o arquivo.',
                'documento' => $documento->load(['modelo', 'partes.parte', 'criadoPor'])
            ], 201);
        } catch (\InvalidArgumentException $e) {
            // Percentual fora de 0-100 ou formula de campo calculado invalida
            // — erro do dado preenchido, nao do servidor: 422, nao 500.
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\Exception $e) {
            Log::error('Erro ao criar documento de template: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao criar documento. ' . $e->getMessage()], 500);
        }
    }

    /**
     * Finalize a template-based document (generate DOCX)
     * POST /empresa/documentos/{id}/finalizar
     */
    public function finalizar(Request $request, int $id): JsonResponse
    {
        try {
            $documento = Documento::with('partes.parte')->findOrFail($id);

            if (!PermissaoService::pode($request->user(), $documento->empresa_id, 'arquivos.editar')) {
                return response()->json(['message' => 'Sem permissão para finalizar este documento'], 403);
            }

            if ($documento->status !== 'rascunho') {
                return response()->json(['message' => 'Apenas documentos em rascunho podem ser finalizados'], 400);
            }

            if (!$documento->modelo_id) {
                return response()->json(['message' => 'Este documento não foi gerado a partir de um modelo'], 400);
            }

            DB::beginTransaction();

            $modelo = Modelo::with('campos')->findOrFail($documento->modelo_id);

            // Build partes array by papel
            $partesPorPapel = [];
            foreach ($documento->partes as $dp) {
                $partesPorPapel[$dp->papel] = $dp->parte;
            }

            $empresaId = $documento->empresa_id;

            // Defesa em profundidade: os dados ja foram resolvidos em
            // storeFromTemplate (e sao os unicos gravados ate aqui — nao ha
            // endpoint de edicao de dados_preenchidos pos-criacao), mas
            // reprocessar e idempotente (ver resolverCamposEspeciais) e
            // garante que um registro legado/editado por outra via nunca gere
            // um documento com percentual fora do range ou calculado
            // desatualizado.
            $dadosParaGerar = $this->resolverCamposEspeciais($modelo, $documento->dados_preenchidos ?? []);

            // Determine generation strategy: HTML model vs DOCX model
            if ($modelo->conteudo_html && !$modelo->arquivo_docx) {
                // HTML-based template — render variables and generate DOCX via PhpWord
                $html = $this->renderHtmlTemplate($modelo, $partesPorPapel, $dadosParaGerar);

                $dom = new \DOMDocument('1.0', 'UTF-8');
                libxml_use_internal_errors(true);
                $dom->loadHTML(
                    '<!DOCTYPE html><html><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8"></head><body>' . $html . '</body></html>',
                    LIBXML_NOERROR | LIBXML_NOWARNING
                );
                libxml_clear_errors();

                $body = $dom->getElementsByTagName('body')->item(0);
                $cleanHtml = '';
                if ($body) {
                    foreach ($body->childNodes as $child) {
                        $cleanHtml .= $dom->saveXML($child);
                    }
                }
                $cleanHtml = preg_replace('/<\?xml[^?]*\?>/', '', $cleanHtml);
                if (trim(strip_tags($cleanHtml)) === '') {
                    $cleanHtml = '<p> </p>';
                }

                // Sanitize for PhpWord
                $cleanHtml = preg_replace('/\s+colspan\s*=\s*"[^"]*"/i', '', $cleanHtml);
                $cleanHtml = preg_replace('/\s+rowspan\s*=\s*"[^"]*"/i', '', $cleanHtml);
                $cleanHtml = preg_replace('/\s+bgcolor\s*=\s*"[^"]*"/i', '', $cleanHtml);
                $cleanHtml = preg_replace('/\s+data-[a-z-]+\s*=\s*"[^"]*"/i', '', $cleanHtml);
                $cleanHtml = preg_replace('/<\/?colgroup[^>]*>/i', '', $cleanHtml);
                $cleanHtml = preg_replace('/<col[^>]*\/?>/', '', $cleanHtml);

                $phpWord = new \PhpOffice\PhpWord\PhpWord();
                $phpWord->setDefaultFontName('Calibri');
                $phpWord->setDefaultFontSize(11);
                $section = $phpWord->addSection([
                    'marginTop'    => \PhpOffice\PhpWord\Shared\Converter::cmToTwip(2.5),
                    'marginBottom' => \PhpOffice\PhpWord\Shared\Converter::cmToTwip(2.5),
                    'marginLeft'   => \PhpOffice\PhpWord\Shared\Converter::cmToTwip(3),
                    'marginRight'  => \PhpOffice\PhpWord\Shared\Converter::cmToTwip(3),
                ]);
                \PhpOffice\PhpWord\Shared\Html::addHtml($section, '<body>' . $cleanHtml . '</body>', false, false);

                $diretorioDestino = storage_path("app/public/documentos/{$empresaId}");
                if (!is_dir($diretorioDestino)) mkdir($diretorioDestino, 0755, true);

                $nomeArquivo   = 'documento_' . $id . '_' . time() . '.docx';
                $caminhoDestino = $diretorioDestino . '/' . $nomeArquivo;

                $writer = \PhpOffice\PhpWord\IOFactory::createWriter($phpWord, 'Word2007');
                $writer->save($caminhoDestino);

                $arquivoGerado = "documentos/{$empresaId}/{$nomeArquivo}";
            } else {
                // DOCX-based template — replace variables inside the ZIP
                $arquivoGerado = $this->gerarDocxComVariaveis(
                    $modelo,
                    $partesPorPapel,
                    $dadosParaGerar,
                    $empresaId
                );
            }

            // Update metadata from request
            $valorContrato = $request->input('valor_contrato');
            if ($valorContrato) {
                $valorContrato = str_replace('.', '', $valorContrato);
                $valorContrato = str_replace(',', '.', $valorContrato);
            }

            $documento->update([
                'arquivo_path' => $arquivoGerado,
                'tipo_arquivo' => 'docx',
                'status'       => 'revisado',
                'valor_contrato'   => $valorContrato,
                'indice_reajuste'  => $request->input('indice_reajuste'),
                'prazo_meses'      => $request->input('prazo_meses'),
                'tipo_operacao'    => $this->normalizarTipoOperacao($empresaId, $request->input('tipo_operacao')),
            ]);

            $documento->registrarHistorico(
                'Documento finalizado',
                'Arquivo DOCX gerado a partir do modelo: ' . $modelo->nome,
                $request->user()
            );

            DB::commit();

            // Primeiro arquivo real do documento -- marca pendente para a
            // extracao (comando agendado) pegar.
            (new TextoDocumentoService())->marcarPendente($documento);

            return response()->json([
                'message'   => 'Documento finalizado com sucesso!',
                'documento' => $documento->fresh(['modelo', 'partes.parte', 'criadoPor'])
            ]);
        } catch (\InvalidArgumentException $e) {
            DB::rollBack();
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Erro ao finalizar documento: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao finalizar documento: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Preview a document before finalization — returns generated DOCX binary
     * POST /empresa/documentos/preview
     */
    public function preview(Request $request): \Symfony\Component\HttpFoundation\Response
    {
        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        $validated = $request->validate([
            'modelo_id' => 'required|exists:modelos,id',
            'partes' => 'nullable|array',
            'partes.*.parte_id' => 'required|exists:partes,id',
            'partes.*.papel' => 'required|string',
            'dados_preenchidos' => 'nullable|array',
        ]);

        try {
            $modelo = Modelo::with('campos')->findOrFail($validated['modelo_id']);
            if ($modelo->empresa_id !== $empresaId) {
                return response()->json(['message' => 'Modelo não pertence a esta empresa'], 403);
            }

            // Build partes por papel
            $partesPorPapel = [];
            foreach ($validated['partes'] ?? [] as $p) {
                $parte = \App\Models\Parte::find($p['parte_id']);
                if ($parte) $partesPorPapel[$p['papel']] = $parte;
            }

            // Mesmo resolvedor de percentual/calculado usado na criacao e na
            // finalizacao — o preview precisa mostrar exatamente o valor que
            // vai pro documento final (requisito do ajuste).
            $dadosResolvidos = $this->resolverCamposEspeciais($modelo, $validated['dados_preenchidos'] ?? []);

            if ($modelo->conteudo_html) {
                // HTML template — render to HTML with variables replaced
                $html = $this->renderHtmlTemplate($modelo, $partesPorPapel, $dadosResolvidos);
                return response($html, 200)->header('Content-Type', 'text/html; charset=utf-8');
            }

            // DOCX template — generate temp DOCX file and return it
            $caminhoArquivo = $this->gerarDocxComVariaveis($modelo, $partesPorPapel, $dadosResolvidos, $empresaId);
            $fullPath = storage_path('app/public/' . $caminhoArquivo);

            $response = response()->download($fullPath, 'preview.docx', [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            ]);

            // Delete temp file after sending
            register_shutdown_function(function () use ($fullPath) {
                if (file_exists($fullPath)) @unlink($fullPath);
            });

            return $response;
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\Exception $e) {
            Log::error('Erro ao gerar preview: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao gerar pré-visualização: ' . $e->getMessage()], 500);
        }
    }

    /**
     * POST /empresa/documentos/preview-temp
     * Gera DOCX com variáveis substituídas, salva temporariamente e retorna um token.
     * O token é armazenado em cache por 2 horas para uso no OnlyOffice.
     */
    public function previewTemp(Request $request): \Illuminate\Http\JsonResponse
    {
        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        $validated = $request->validate([
            'modelo_id'         => 'required|exists:modelos,id',
            'partes'            => 'nullable|array',
            'partes.*.parte_id' => 'required|exists:partes,id',
            'partes.*.papel'    => 'required|string',
            'dados_preenchidos' => 'nullable|array',
        ]);

        try {
            $modelo = Modelo::with('campos')->findOrFail($validated['modelo_id']);
            if ($modelo->empresa_id !== $empresaId) {
                return response()->json(['message' => 'Modelo não pertence a esta empresa'], 403);
            }

            if ($modelo->conteudo_html) {
                return response()->json(['tipo' => 'html'], 200);
            }

            $partesPorPapel = [];
            foreach ($validated['partes'] ?? [] as $p) {
                $parte = \App\Models\Parte::find($p['parte_id']);
                if ($parte) $partesPorPapel[$p['papel']] = $parte;
            }

            $dadosResolvidos = $this->resolverCamposEspeciais($modelo, $validated['dados_preenchidos'] ?? []);

            $token = (string) \Illuminate\Support\Str::uuid();

            $caminhoArquivo = $this->gerarDocxComVariaveis(
                $modelo,
                $partesPorPapel,
                $dadosResolvidos,
                $empresaId
            );

            if (!$caminhoArquivo || !Storage::disk('public')->exists($caminhoArquivo)) {
                return response()->json(['message' => 'Erro ao gerar arquivo de pré-visualização'], 500);
            }

            // Guarda o caminho em cache por 2 horas
            \Illuminate\Support\Facades\Cache::put("preview_temp_{$token}", [
                'path'      => $caminhoArquivo,
                'empresa_id' => $empresaId,
            ], now()->addHours(2));

            return response()->json(['tipo' => 'docx', 'token' => $token]);

        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\Exception $e) {
            Log::error('Erro ao gerar preview temp: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao gerar pré-visualização: ' . $e->getMessage()], 500);
        }
    }

    /**
     * GET /empresa/documentos/preview-temp/{token}/onlyoffice-config
     * Retorna a configuração do OnlyOffice para o arquivo temporário de pré-visualização.
     */
    public function previewTempOnlyOfficeConfig(Request $request, string $token): \Illuminate\Http\JsonResponse
    {
        if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $token)) {
            return response()->json(['message' => 'Token inválido'], 400);
        }

        $cached = \Illuminate\Support\Facades\Cache::get("preview_temp_{$token}");
        if (!$cached) {
            return response()->json(['message' => 'Pré-visualização expirada. Gere novamente.'], 404);
        }

        $empresaId = $this->getEmpresaId($request);
        if ((int) $cached['empresa_id'] !== (int) $empresaId) {
            return response()->json(['message' => 'Sem permissão'], 403);
        }

        $path = $cached['path'];
        if (!Storage::disk('public')->exists($path)) {
            return response()->json(['message' => 'Arquivo de pré-visualização não encontrado'], 404);
        }

        $serverUrl  = rtrim(config('services.onlyoffice.server_url', env('ONLYOFFICE_SERVER_URL', 'http://localhost:8080')), '/');
        $appUrl     = rtrim(config('app.url'), '/');
        $backendUrl = rtrim(config('services.onlyoffice.backend_url') ?: env('ONLYOFFICE_BACKEND_URL', $appUrl), '/');
        $fileUrl    = $backendUrl . '/storage/' . $path;

        $fileType     = $cached['file_type'] ?? 'docx';
        $titulo       = $cached['titulo'] ?? ('Pré-visualização.' . $fileType);
        $documentType = in_array($fileType, ['pdf']) ? 'pdf' : 'word';

        $config = [
            'document' => [
                'fileType'    => $fileType,
                'key'         => 'preview_' . $token,
                'title'       => $titulo,
                'url'         => $fileUrl,
                'permissions' => [
                    'edit'                 => false,
                    'download'             => false,
                    'print'                => true,
                    'comment'              => false,
                    'review'               => false,
                    'copy'                 => true,
                    'modifyContentControl' => false,
                    'fillForms'            => false,
                    'chat'                 => false,
                ],
            ],
            'documentType' => $documentType,
            'editorConfig' => [
                'mode' => 'edit',
                'lang' => 'pt-BR',
                'user' => [
                    'id'   => (string) ($request->user()?->id ?? 'guest'),
                    'name' => $request->user()?->name ?? 'Usuário',
                ],
                'customization' => [
                    'autosave'      => false,
                    'forcesave'     => false,
                    'compactHeader' => true,
                    'toolbarNoTabs' => false,
                    'comments'      => false,
                    'hideRightMenu' => true,
                    'uiTheme'       => 'theme-light',
                ],
            ],
            'height' => '100%',
            'width'  => '100%',
        ];

        return response()->json(['config' => $config, 'serverUrl' => $serverUrl]);
    }

    /**
     * GET /empresa/documentos/{id}/prepare-assinado-temp
     * Baixa o PDF assinado da ClickSign, salva temporariamente e retorna token para o OnlyOffice.
     */
    public function prepareAssinadoTemp(Request $request, int $id): \Illuminate\Http\JsonResponse
    {
        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) return response()->json(['message' => 'Empresa não identificada'], 400);

        $documento = Documento::where('empresa_id', $empresaId)
            ->with(['assinatura', 'assinaturaAtual'])
            ->find($id);

        if (!$documento) return response()->json(['message' => 'Documento não encontrado'], 404);

        $resolvido = $this->resolverAssinaturaAtual($documento);
        if (!$resolvido) {
            return response()->json(['message' => 'Este documento não possui registro de assinatura.'], 404);
        }
        [, $providerId, $envelopeId, $documentId] = $resolvido;

        $resultado = $this->obterPdfAssinado($empresaId, $providerId, $envelopeId, $documentId);
        if ($resultado['status'] !== 200) {
            return response()->json(['message' => $resultado['mensagem']], $resultado['status']);
        }

        try {
            // Obter bytes do PDF assinado
            if (isset($resultado['bytes'])) {
                $bytes = $resultado['bytes'];
            } else {
                $resp = \Illuminate\Support\Facades\Http::timeout(30)->get($resultado['url']);
                if (!$resp->ok()) return response()->json(['message' => 'Falha ao obter o PDF assinado.'], 502);
                $bytes = $resp->body();
            }

            $token    = (string) \Illuminate\Support\Str::uuid();
            $filename = 'temp/assinado_' . $id . '_' . time() . '.pdf';
            Storage::disk('public')->put($filename, $bytes);

            $titulo = ($documento->titulo ?: 'Documento') . ' (assinado).pdf';

            \Illuminate\Support\Facades\Cache::put("preview_temp_{$token}", [
                'path'       => $filename,
                'empresa_id' => $empresaId,
                'file_type'  => 'pdf',
                'titulo'     => $titulo,
            ], now()->addHours(2));

            return response()->json(['token' => $token]);

        } catch (\Throwable $e) {
            Log::error('Erro ao preparar preview assinado: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao preparar pré-visualização'], 500);
        }
    }

    /**
     * Render an HTML template with replaced variables
     */
    /**
     * Resolve os tipos de campo "avancados" (percentual e calculado) antes de
     * gravar/gerar o documento. Chamada em todo ponto que persiste ou usa
     * `dados_preenchidos` pra gerar conteudo (storeFromTemplate, preview,
     * preview-temp, finalizar) — assim o valor que a pessoa viu na tela
     * durante o preenchimento e sempre o mesmo que sai no documento final.
     *
     * Ponto central de seguranca: o campo `calculado` e SEMPRE recalculado
     * aqui a partir da formula do modelo, nunca a partir do valor que o
     * frontend mandou pra essa mesma variavel — o front so calcula em tempo
     * real pra dar feedback visual, mas quem decide o valor final e sempre o
     * backend. Um payload malicioso/desatualizado com um valor calculado
     * diferente do correto e simplesmente ignorado e sobrescrito.
     *
     * Idempotente de proposito: chamar duas vezes (ex.: uma vez em
     * storeFromTemplate, outra em finalizar) reprocessa "50%" e devolve "50%"
     * de novo, entao nao ha problema em rodar em mais de um ponto do fluxo.
     *
     * @param array<string, mixed> $dadosPreenchidos
     * @return array<string, mixed>
     * @throws \InvalidArgumentException quando um percentual esta fora de
     *   0-100 ou uma formula de campo calculado nao pode ser avaliada.
     */
    private function resolverCamposEspeciais(Modelo $modelo, array $dadosPreenchidos): array
    {
        $campos = $modelo->relationLoaded('campos') ? $modelo->campos : $modelo->campos()->get();

        // Mapa variavel => valor numerico. Usado como "ambiente" pelas
        // formulas de campos calculados — inclui todos os campos avulsos do
        // modelo, nao so os numericos, pra permitir a mensagem de erro
        // especifica de "campo sem valor numerico" (em vez de "nao existe").
        $valoresNumericos = [];
        foreach ($campos as $campo) {
            $bruto = $dadosPreenchidos[$campo->variavel] ?? null;
            $valoresNumericos[$campo->variavel] = $campo->tipo === 'checkbox'
                ? ($this->valorCheckboxMarcado($bruto) ? 1.0 : 0.0)
                : $this->paraNumero($bruto);
        }

        // 1) Checkbox e percentual primeiro: normalizam o valor exibido/gravado
        // e (no caso do percentual) tambem corrigem `$valoresNumericos`, que os
        // campos calculados do passo 2 podem referenciar.
        foreach ($campos as $campo) {
            if ($campo->tipo === 'checkbox') {
                $bruto = $dadosPreenchidos[$campo->variavel] ?? null;
                $dadosPreenchidos[$campo->variavel] = $this->valorCheckboxMarcado($bruto) ? 'Sim' : 'Não';
                continue;
            }

            if ($campo->tipo === 'percentual') {
                $bruto = $dadosPreenchidos[$campo->variavel] ?? null;
                if ($bruto === null || trim((string) $bruto) === '') {
                    continue; // campo opcional vazio: nada a formatar
                }

                $numero = $this->paraNumero($bruto);
                if ($numero === null) {
                    throw new \InvalidArgumentException("O campo \"{$campo->label}\" deve ser um percentual numérico.");
                }
                if ($numero < 0 || $numero > 100) {
                    throw new \InvalidArgumentException("O campo \"{$campo->label}\" deve estar entre 0 e 100.");
                }

                $valoresNumericos[$campo->variavel] = $numero;
                $dadosPreenchidos[$campo->variavel] = $this->formatarNumeroBr($numero) . '%';
            }
        }

        // 2) Calculado por ultimo, com o ambiente numerico ja corrigido pelo
        // passo anterior. Formulas encadeadas (um calculado referenciando
        // outro calculado) nao sao suportadas — ver nota no relatorio da
        // tarefa; a ordem de avaliacao seguiria `$modelo->campos` (por
        // `ordem`), o que bastaria pro caso raro, mas nao ha teste/uso disso
        // hoje, entao deliberadamente nao foi resolvido com um sort
        // topologico pra nao adicionar complexidade sem necessidade real.
        $avaliador = new FormulaCalculadaService();
        foreach ($campos as $campo) {
            if ($campo->tipo !== 'calculado') {
                continue;
            }

            $formula = (string) ($campo->formula ?? '');
            if (trim($formula) === '') {
                throw new \InvalidArgumentException("O campo \"{$campo->label}\" é do tipo calculado mas não tem fórmula configurada.");
            }

            try {
                $resultado = $avaliador->avaliar($formula, $valoresNumericos);
            } catch (FormulaInvalidaException $e) {
                throw new \InvalidArgumentException("Erro ao calcular o campo \"{$campo->label}\": " . $e->getMessage());
            }

            $valoresNumericos[$campo->variavel] = $resultado;
            $dadosPreenchidos[$campo->variavel] = $this->formatarNumeroBr($resultado);
        }

        return $dadosPreenchidos;
    }

    /**
     * Converte um valor bruto (string digitada, numero, ou o proprio float)
     * pra float, aceitando tanto "1234.56" quanto o formato pt-BR
     * "R$ 1.234,56" / "12,5%" usado nas mascaras do formulario de geracao.
     */
    private function paraNumero(mixed $valor): ?float
    {
        if ($valor === null) {
            return null;
        }
        if (is_int($valor) || is_float($valor)) {
            return (float) $valor;
        }
        if (!is_string($valor)) {
            return null;
        }

        $limpo = trim(str_replace(['R$', '%'], '', $valor));
        $limpo = str_replace(' ', '', $limpo);
        if ($limpo === '') {
            return null;
        }

        // Presenca de virgula indica formato pt-BR (1.234,56): ponto é
        // separador de milhar (removido) e a virgula vira o decimal.
        if (str_contains($limpo, ',')) {
            $limpo = str_replace('.', '', $limpo);
            $limpo = str_replace(',', '.', $limpo);
        }

        return is_numeric($limpo) ? (float) $limpo : null;
    }

    /**
     * Formata um numero no padrao pt-BR usado no resto do app (virgula
     * decimal, ponto de milhar). Inteiros nao ganham ",00" a toa (um
     * percentual de 50 vira "50%", nao "50,00%"), mas fracoes mantêm 2 casas.
     */
    private function formatarNumeroBr(float $numero): string
    {
        if (abs($numero - round($numero)) < 0.0001) {
            return number_format($numero, 0, ',', '.');
        }
        return number_format($numero, 2, ',', '.');
    }

    /**
     * Interpreta o valor bruto de um campo `checkbox` como marcado/desmarcado.
     * Aceita bool nativo (caso venha de algum caller interno), numerico e as
     * strings que o front pode mandar (true/false, "1"/"0", "on").
     */
    private function valorCheckboxMarcado(mixed $valor): bool
    {
        if (is_bool($valor)) {
            return $valor;
        }
        if (is_numeric($valor)) {
            return ((float) $valor) !== 0.0;
        }
        if (is_string($valor)) {
            return in_array(strtolower(trim($valor)), ['1', 'true', 'sim', 'on', 'yes'], true);
        }
        return false;
    }

    private function renderHtmlTemplate(Modelo $modelo, array $partesPorPapel, array $dadosPreenchidos): string
    {
        $html = $modelo->conteudo_html;

        $substituicoes = [];

        $camposParte = [
            'tipo', 'documento', 'nome_fantasia', 'razao_social',
            'representante_legal_nome', 'documento_representante_legal',
            'email_representante', 'telefone_representante',
            'cep', 'logradouro', 'numero', 'bairro', 'cidade', 'uf', 'complemento',
            'email', 'telefone',
            'estado_civil', 'regime_casamento', 'profissao', 'nacionalidade',
            'conjuge_nome', 'conjuge_documento', 'conjuge_telefone', 'conjuge_email',
            'conjuge_cep', 'conjuge_logradouro', 'conjuge_numero', 'conjuge_complemento',
            'conjuge_bairro', 'conjuge_cidade', 'conjuge_uf',
            'conjuge_nacionalidade', 'conjuge_profissao',
        ];

        for ($i = 1; $i <= 15; $i++) {
            $papel = "PARTE_{$i}";
            $parte = $partesPorPapel[$papel] ?? null;
            foreach ($camposParte as $campo) {
                $variavel = "{{{$papel}_{$campo}}}";
                $valor = $parte ? ($parte->{$campo} ?? '') : '';
                if ($campo === 'documento' || $campo === 'documento_representante_legal' || $campo === 'conjuge_documento') $valor = $this->formatarDocumento($valor);
                elseif ($campo === 'telefone' || $campo === 'telefone_representante' || $campo === 'conjuge_telefone') $valor = $this->formatarTelefone($valor);
                elseif ($campo === 'cep' || $campo === 'conjuge_cep') $valor = $this->formatarCEP($valor);
                $substituicoes[$variavel] = $valor;
            }
            if ($parte) {
                $nome = $parte->tipo === 'pf' ? ($parte->nome_fantasia ?: $parte->razao_social ?: '') : ($parte->razao_social ?: $parte->nome_fantasia ?: '');
            } else {
                $nome = '';
            }
            $substituicoes["{{PARTE_{$i}_nome}}"] = $nome;
        }

        foreach (['contratante' => 'PARTE_1', 'contratado' => 'PARTE_2'] as $alias => $papel) {
            if (isset($partesPorPapel[$papel])) {
                $p = $partesPorPapel[$papel];
                foreach ($camposParte as $campo) {
                    $valor = $p->{$campo} ?? '';
                    if ($campo === 'documento' || $campo === 'documento_representante_legal' || $campo === 'conjuge_documento') $valor = $this->formatarDocumento($valor);
                    elseif ($campo === 'telefone' || $campo === 'telefone_representante' || $campo === 'conjuge_telefone') $valor = $this->formatarTelefone($valor);
                    elseif ($campo === 'cep') $valor = $this->formatarCEP($valor);
                    $substituicoes["{{{$alias}_{$campo}}}"] = $valor;
                }
            }
        }

        foreach ($dadosPreenchidos as $variavel => $valor) {
            if (VariavelAssinatura::eAncora($variavel)) continue;
            if (!empty($valor) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $valor)) $valor = $this->formatarDataBR($valor);
            $substituicoes["{{{$variavel}}}"] = htmlspecialchars($valor ?? '', ENT_QUOTES);
        }

        $html = $this->aplicarBlocosCondicionais($html, $substituicoes);

        foreach ($substituicoes as $variavel => $valor) {
            $html = str_replace($variavel, $valor, $html);
        }

        return $this->removerParagrafosVazios($html);
    }

    /**
     * Generate DOCX with replaced variables
     */
    private function gerarDocxComVariaveis(Modelo $modelo, array $partesPorPapel, array $dadosPreenchidos, int $empresaId): string
    {
        $arquivoDocx = $modelo->arquivo_docx;

        if (strpos($arquivoDocx, 'http') === 0) {
            if (preg_match('#/storage/(.+)$#', $arquivoDocx, $matches)) {
                $modeloPath = $matches[1];
            } elseif (strpos($arquivoDocx, 'modelos/') !== false) {
                $modeloPath = substr($arquivoDocx, strpos($arquivoDocx, 'modelos/'));
            } else {
                throw new \Exception('Caminho do arquivo modelo inválido');
            }
        } else {
            $modeloPath = $arquivoDocx;
        }

        $fullModeloPath = Storage::disk('public')->path($modeloPath);

        if (!file_exists($fullModeloPath)) {
            throw new \Exception('Arquivo modelo não encontrado');
        }

        $diretorioDestino = storage_path('app/public/documentos/' . $empresaId);
        if (!is_dir($diretorioDestino)) {
            mkdir($diretorioDestino, 0755, true);
        }

        $nomeArquivo = 'documento_' . time() . '_' . uniqid() . '.docx';
        $caminhoDestino = $diretorioDestino . '/' . $nomeArquivo;

        copy($fullModeloPath, $caminhoDestino);

        $zip = new ZipArchive();
        if ($zip->open($caminhoDestino) !== true) {
            throw new \Exception('Não foi possível abrir o arquivo DOCX');
        }

        $documentXml = $zip->getFromName('word/document.xml');
        if ($documentXml === false) {
            $zip->close();
            throw new \Exception('Não foi possível ler o documento');
        }

        $substituicoes = [];

        $camposParte = [
            'tipo', 'documento', 'nome_fantasia', 'razao_social',
            'representante_legal_nome', 'documento_representante_legal',
            'email_representante', 'telefone_representante',
            'cep', 'logradouro', 'numero', 'bairro', 'cidade', 'uf', 'complemento',
            'email', 'telefone',
            'estado_civil', 'regime_casamento', 'profissao', 'nacionalidade',
            'conjuge_nome', 'conjuge_documento', 'conjuge_telefone', 'conjuge_email',
            'conjuge_cep', 'conjuge_logradouro', 'conjuge_numero', 'conjuge_complemento',
            'conjuge_bairro', 'conjuge_cidade', 'conjuge_uf',
            'conjuge_nacionalidade', 'conjuge_profissao',
        ];

        for ($i = 1; $i <= 15; $i++) {
            $papel = "PARTE_{$i}";
            $parte = $partesPorPapel[$papel] ?? null;

            foreach ($camposParte as $campo) {
                $variavel = "{{{$papel}_{$campo}}}";
                $valor = $parte ? ($parte->{$campo} ?? '') : '';

                if ($campo === 'documento' || $campo === 'documento_representante_legal' || $campo === 'conjuge_documento') {
                    $valor = $this->formatarDocumento($valor);
                } elseif ($campo === 'telefone' || $campo === 'telefone_representante' || $campo === 'conjuge_telefone') {
                    $valor = $this->formatarTelefone($valor);
                } elseif ($campo === 'cep' || $campo === 'conjuge_cep') {
                    $valor = $this->formatarCEP($valor);
                }

                $substituicoes[$variavel] = $valor;
            }

            // Simplified name variable
            if ($parte) {
                $nome = $parte->tipo === 'pf'
                    ? ($parte->nome_fantasia ?: $parte->razao_social ?: '')
                    : ($parte->razao_social ?: $parte->nome_fantasia ?: '');
            } else {
                $nome = '';
            }
            $substituicoes["{{PARTE_{$i}_nome}}"] = $nome;
        }

        // Backward compatibility: contratante = PARTE_1, contratado = PARTE_2
        foreach (['contratante' => 'PARTE_1', 'contratado' => 'PARTE_2'] as $alias => $papel) {
            if (isset($partesPorPapel[$papel])) {
                $p = $partesPorPapel[$papel];
                foreach ($camposParte as $campo) {
                    $valor = $p->{$campo} ?? '';
                    if ($campo === 'documento' || $campo === 'documento_representante_legal' || $campo === 'conjuge_documento') {
                        $valor = $this->formatarDocumento($valor);
                    } elseif ($campo === 'telefone' || $campo === 'telefone_representante' || $campo === 'conjuge_telefone') {
                        $valor = $this->formatarTelefone($valor);
                    } elseif ($campo === 'cep') {
                        $valor = $this->formatarCEP($valor);
                    }
                    $substituicoes["{{{$alias}_{$campo}}}"] = $valor;
                }
            }
        }

        // Avulsa variables (filled data) — skip signature/initial anchors
        foreach ($dadosPreenchidos as $variavel => $valor) {
            if (VariavelAssinatura::eAncora($variavel)) {
                continue;
            }
            if (!empty($valor) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $valor)) {
                $valor = $this->formatarDataBR($valor);
            }
            $substituicoes["{{{$variavel}}}"] = $valor ?? '';
        }

        $documentXml = $this->limparTagsXmlDentroVariaveis($documentXml);
        $documentXml = $this->aplicarBlocosCondicionais($documentXml, $substituicoes);

        foreach ($substituicoes as $variavel => $valor) {
            $documentXml = str_replace($variavel, htmlspecialchars($valor, ENT_XML1), $documentXml);
        }

        $documentXml = $this->colapsarQuebrasExcessivas($documentXml);

        if (!$zip->addFromString('word/document.xml', $documentXml)) {
            $zip->close();
            throw new \Exception('Não foi possível salvar as alterações no documento');
        }
        $zip->close();

        return 'documentos/' . $empresaId . '/' . $nomeArquivo;
    }

    private function limparTagsXmlDentroVariaveis(string $xml): string
    {
        $textoCompleto = strip_tags($xml);
        if (strpos($textoCompleto, '{{') === false) {
            return $xml;
        }

        $pattern = '/(\{\{)((?:[^{}]|<[^>]*>)*?)(\}\})/s';

        return preg_replace_callback($pattern, function ($match) {
            $conteudo = strip_tags($match[2]);
            return '{{' . trim($conteudo) . '}}';
        }, $xml);
    }

    /**
     * Processa blocos condicionais {{se_inicio}}...{{se_fim}}:
     *  - Se TODAS as variáveis {{var}} dentro do bloco estiverem vazias,
     *    o bloco inteiro (incluindo marcadores) é removido.
     *  - Caso contrário, apenas os marcadores são removidos e o conteúdo permanece.
     * Funciona tanto em HTML (renderHtmlTemplate) quanto em DOCX (XML do Word),
     * desde que os marcadores cheguem aqui já limpos (chamar após limparTagsXmlDentroVariaveis no DOCX).
     */
    private function aplicarBlocosCondicionais(string $conteudo, array $substituicoes): string
    {
        if (strpos($conteudo, '{{se_inicio}}') === false) {
            return $conteudo;
        }

        // O grupo nao pode atravessar outro {{se_inicio}}/{{se_fim}} — evita que um
        // marcador de fechamento corrompido/ausente faca este bloco "engolir" o
        // conteudo de blocos seguintes (ex: parte 3 sem se_fim proprio pareando com
        // o se_fim da parte 10 e apagando tudo que estava no meio).
        $processado = preg_replace_callback(
            '/\{\{se_inicio\}\}((?:(?!\{\{se_inicio\}\}|\{\{se_fim\}\}).)*)\{\{se_fim\}\}/s',
            function ($match) use ($substituicoes) {
                $bloco = $match[1];
                if (!preg_match_all('/\{\{([^{}]+)\}\}/', $bloco, $vars)) {
                    return $bloco;
                }

                // Blocos que so tem {{ASSINATURA_N}}/{{RUBRICA_N}} nao podem ser
                // decididos agora — a quantidade de signatarios so e conhecida no
                // envio pra assinatura, depois do documento gerado. Preserva o
                // bloco inteiro (marcadores disfarcados por um sentinela pra nao
                // serem apagados no passo seguinte) pra resolverBlocosAssinatura()
                // decidir na hora certa, no envio.
                if ($this->ehBlocoSoDeAssinatura($vars[1])) {
                    return '{{__preservar_se_inicio__}}' . $bloco . '{{__preservar_se_fim__}}';
                }

                $todasVazias = true;
                foreach ($vars[1] as $nomeVar) {
                    $nomeVar = trim($nomeVar);
                    if ($nomeVar === 'se_inicio' || $nomeVar === 'se_fim') continue;
                    $valor = $substituicoes['{{' . $nomeVar . '}}'] ?? '';
                    if (trim((string) $valor) !== '') {
                        $todasVazias = false;
                        break;
                    }
                }
                return $todasVazias ? '' : $bloco;
            },
            $conteudo
        );

        // Remove marcadores órfãos que sobraram (par desbalanceado) — os blocos
        // de assinatura preservados acima usam um sentinela, entao nao sao
        // afetados aqui; sao restaurados pra {{se_inicio}}/{{se_fim}} em seguida.
        $processado = str_replace(['{{se_inicio}}', '{{se_fim}}'], '', $processado);
        $processado = str_replace(
            ['{{__preservar_se_inicio__}}', '{{__preservar_se_fim__}}'],
            ['{{se_inicio}}', '{{se_fim}}'],
            $processado
        );
        return $processado;
    }

    /**
     * True se as unicas variaveis "de verdade" (fora se_inicio/se_fim) dentro
     * de um bloco condicional forem {{ASSINATURA_N}}/{{RUBRICA_N}} — ou seja,
     * um bloco cuja visibilidade depende de quantos signatarios existem, algo
     * que so se sabe no envio pra assinatura, nao na geracao do documento.
     */
    private function ehBlocoSoDeAssinatura(array $nomesVars): bool
    {
        $nomesReais = array_values(array_filter(
            array_map('trim', $nomesVars),
            fn($v) => $v !== 'se_inicio' && $v !== 'se_fim'
        ));
        if (empty($nomesReais)) return false;
        foreach ($nomesReais as $nomeVar) {
            if (!VariavelAssinatura::eAncora($nomeVar)) return false;
        }
        return true;
    }

    /**
     * Reduz sequencias de 3+ <w:r> "puros" (so <w:br/> e/ou <w:t> vazio,
     * sem nenhum outro conteudo visivel) consecutivas dentro de UM mesmo
     * <w:p> pra 1 so. Alvo: quebras de linha reservadas no modelo pra um
     * campo/parte opcional que ficou sem preenchimento, deixando um vao
     * grande em branco. Escopo bem restrito de proposito — nunca mexe em
     * texto, tabela (w:tc), cabecalho/rodape (sectPr) nem elemento
     * flutuante, entao nao tem como confundir com traco de assinatura,
     * quebrar tabela ou apagar referencia de cabecalho/rodape.
     */
    private function colapsarQuebrasExcessivas(string $xml): string
    {
        libxml_use_internal_errors(true);
        $dom = new \DOMDocument();
        if (!$dom->loadXML($xml)) return $xml;

        $xpath = new \DOMXPath($dom);
        $xpath->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');

        $ehRunPuro = function (\DOMElement $run) use ($xpath): bool {
            foreach ($xpath->query('.//w:t', $run) as $t) {
                if (trim($t->textContent) !== '') return false;
            }
            if ($xpath->query('.//w:drawing|.//w:pict|.//w:object|.//w:fldChar', $run)->length > 0) return false;
            return true;
        };

        foreach ($xpath->query('//w:p[not(ancestor::w:tc)]') as $p) {
            if ($xpath->query('.//w:sectPr', $p)->length > 0) continue;

            $runs = [];
            foreach ($p->childNodes as $child) {
                if ($child->nodeType === XML_ELEMENT_NODE && $child->localName === 'r') {
                    $runs[] = $child;
                }
            }

            $i = 0;
            $n = count($runs);
            while ($i < $n) {
                if (!$ehRunPuro($runs[$i])) { $i++; continue; }
                $j = $i;
                $temBr = false;
                while ($j < $n && $ehRunPuro($runs[$j])) {
                    if ($xpath->query('.//w:br', $runs[$j])->length > 0) $temBr = true;
                    $j++;
                }
                if (($j - $i) >= 3 && $temBr) {
                    $mantido = false;
                    for ($k = $i; $k < $j; $k++) {
                        if (!$mantido && $xpath->query('.//w:br', $runs[$k])->length > 0) {
                            $mantido = true;
                            continue;
                        }
                        $runs[$k]->parentNode->removeChild($runs[$k]);
                    }
                }
                $i = $j;
            }
        }

        // Mesmo alvo do bloco acima, mas pro caso mais comum na pratica: quem
        // fez o modelo reservou o espaco com Enter (paragrafo novo a cada
        // linha), nao Shift+Enter (quebra suave dentro do mesmo paragrafo) --
        // o bloco acima nao pega isso porque cada linha em branco vira um
        // <w:p> proprio, nao runs dentro de um <w:p> so. Reduz 3+ paragrafos
        // totalmente vazios consecutivos (sem texto, imagem, campo) pra 1 so.
        $paragrafoVazio = function (\DOMElement $p) use ($xpath): bool {
            foreach ($p->childNodes as $child) {
                if ($child->nodeType !== XML_ELEMENT_NODE || $child->localName === 'pPr') continue;
                if ($child->localName !== 'r') return false;
                foreach ($xpath->query('.//w:t', $child) as $t) {
                    if (trim($t->textContent) !== '') return false;
                }
                if ($xpath->query('.//w:drawing|.//w:pict|.//w:object|.//w:fldChar', $child)->length > 0) return false;
            }
            return true;
        };

        // Pula bookmarks/marcas de revisao invisiveis que o Word intercala
        // entre paragrafos, pra nao achar que dois vazios "colados" na
        // pratica nao sao vizinhos so por causa desse artefato no meio.
        $irmaoRelevante = function (\DOMNode $no) {
            $prox = $no->nextSibling;
            while ($prox !== null) {
                if ($prox->nodeType === XML_TEXT_NODE && trim($prox->textContent) === '') {
                    $prox = $prox->nextSibling;
                    continue;
                }
                if ($prox->nodeType === XML_ELEMENT_NODE && in_array($prox->localName, ['bookmarkStart', 'bookmarkEnd', 'proofErr'], true)) {
                    $prox = $prox->nextSibling;
                    continue;
                }
                return $prox;
            }
            return null;
        };

        $paragrafos = [];
        foreach ($xpath->query('//w:p[not(ancestor::w:tc)]') as $p) {
            if ($xpath->query('.//w:sectPr', $p)->length > 0) continue;
            $paragrafos[] = $p;
        }

        $i = 0;
        $n = count($paragrafos);
        while ($i < $n) {
            if (!$paragrafoVazio($paragrafos[$i])) { $i++; continue; }
            $j = $i;
            while ($j + 1 < $n && $paragrafoVazio($paragrafos[$j + 1]) && $irmaoRelevante($paragrafos[$j]) === $paragrafos[$j + 1]) {
                $j++;
            }
            if (($j - $i + 1) >= 3) {
                for ($k = $i + 1; $k <= $j; $k++) {
                    $paragrafos[$k]->parentNode->removeChild($paragrafos[$k]);
                }
            }
            $i = $j + 1;
        }

        return $dom->saveXML() ?: $xml;
    }

    /**
     * Remove parágrafos HTML vazios deixados quando um bloco condicional ocultado
     * estava sozinho dentro de um <p>...</p>.
     */
    private function removerParagrafosVazios(string $html): string
    {
        return preg_replace('/<p[^>]*>\s*(?:&nbsp;|\xc2\xa0)?\s*<\/p>/i', '', $html) ?? $html;
    }

    // ─── Formatting Helpers ──────────────────────────────────────────────

    private function formatarDataBR(?string $data): string
    {
        if (empty($data)) return '';
        try {
            return \Carbon\Carbon::parse($data)->format('d/m/Y');
        } catch (\Exception $e) {
            return $data;
        }
    }

    private function formatarDocumento(?string $doc): string
    {
        if (empty($doc)) return '';
        $doc = preg_replace('/\D/', '', $doc);
        if (strlen($doc) === 11) return $this->formatarCPF($doc);
        if (strlen($doc) === 14) return $this->formatarCNPJ($doc);
        return $doc;
    }

    private function formatarCPF(?string $cpf): string
    {
        if (empty($cpf)) return '';
        $cpf = preg_replace('/\D/', '', $cpf);
        if (strlen($cpf) !== 11) return $cpf;
        return substr($cpf, 0, 3) . '.' . substr($cpf, 3, 3) . '.' . substr($cpf, 6, 3) . '-' . substr($cpf, 9, 2);
    }

    private function formatarCNPJ(?string $cnpj): string
    {
        if (empty($cnpj)) return '';
        $cnpj = preg_replace('/\D/', '', $cnpj);
        if (strlen($cnpj) !== 14) return $cnpj;
        return substr($cnpj, 0, 2) . '.' . substr($cnpj, 2, 3) . '.' . substr($cnpj, 5, 3) . '/' . substr($cnpj, 8, 4) . '-' . substr($cnpj, 12, 2);
    }

    private function formatarTelefone(?string $tel): string
    {
        if (empty($tel)) return '';
        $tel = preg_replace('/\D/', '', $tel);
        if (strlen($tel) === 11) return '(' . substr($tel, 0, 2) . ') ' . substr($tel, 2, 5) . '-' . substr($tel, 7, 4);
        if (strlen($tel) === 10) return '(' . substr($tel, 0, 2) . ') ' . substr($tel, 2, 4) . '-' . substr($tel, 6, 4);
        return $tel;
    }

    private function formatarCEP(?string $cep): string
    {
        if (empty($cep)) return '';
        $cep = preg_replace('/\D/', '', $cep);
        if (strlen($cep) !== 8) return $cep;
        return substr($cep, 0, 5) . '-' . substr($cep, 5, 3);
    }

    /**
     * Analisa um arquivo (PDF/imagem) com IA e sugere titulo, riscos e obrigacoes.
     * Nao persiste nada — apenas retorna dados que o frontend usa para preencher o form.
     */
    public function analisarUploadComIa(Request $request): JsonResponse
    {
        try {
            $empresaId = $this->getEmpresaId($request);
            if (!$empresaId) {
                return response()->json(['success' => false, 'message' => 'Empresa não identificada'], 400);
            }

            $request->validate([
                'arquivo' => 'required|file|mimes:pdf,jpg,jpeg,png,doc,docx|max:51200',
            ]);

            $arquivo = $request->file('arquivo');
            $fullPath = $arquivo->getRealPath();
            $mimeType = $arquivo->getMimeType();
            $extensao = strtolower($arquivo->getClientOriginalExtension() ?: '');
            $isDocx = in_array($extensao, ['doc', 'docx'])
                || in_array($mimeType, [
                    'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                    'application/msword',
                ]);

            $hoje = now()->toDateString();

            $empresaRisco = Empresa::find($empresaId);
            $criterioRiscoPersonalizado = trim((string) ($empresaRisco->prompt_risco_personalizado ?? ''));
            $criterioRisco = $criterioRiscoPersonalizado !== ''
                ? "Defina risco_ativo como true seguindo o criterio especifico definido por esta empresa: \"{$criterioRiscoPersonalizado}\"."
                : 'Defina risco_ativo como true APENAS se houver clausulas claramente arriscadas (multas elevadas, garantias pessoais, jurisdicao desfavoravel, rescisao desbalanceada, etc).';

            $systemPrompt = <<<SYSTEM
Voce e um assistente juridico especializado em analise de contratos e documentos brasileiros.
Analise o documento fornecido e extraia informacoes objetivas que ajudem a cadastrar o documento no sistema.

Responda APENAS em formato JSON valido, sem markdown, sem blocos de codigo, apenas o JSON puro.
Use o seguinte formato:
{
    "titulo": "Titulo curto e descritivo do documento (ex: 'Contrato de Prestacao de Servicos - Joao Silva')",
    "descricao": "Resumo objetivo em 1 a 3 frases com objeto, partes principais quando identificaveis e pontos centrais do documento",
    "tipo_operacao": "ex: prestacao de servicos, locacao, compra e venda, NDA, etc",
    "risco_ativo": true ou false,
    "risco_texto": "Descricao curta do risco identificado (sugestao, o usuario ainda precisa aceitar), ou null",
    "possui_clausula_sensivel": true ou false,
    "notas_clausula_sensivel": "Descricao curta do que requer atencao (multas altas, exclusividade, dados pessoais, garantias amplas), ou null",
    "obrigacoes": [
        {
            "descricao": "Obrigacao curta e objetiva",
            "data_validade": "YYYY-MM-DD",
            "alerta_dias": [30]
        }
    ]
}

Regras:
- O titulo deve ser claro e identificar o documento.
- A descricao deve resumir o conteudo e finalidade do documento sem inventar informacoes nao presentes.
- tipo_operacao deve classificar a operacao juridica/comercial principal em texto curto.
- {$criterioRisco}
- Defina possui_clausula_sensivel (atencao necessaria) como true se houver itens como exclusividade, confidencialidade ampla, dados pessoais sensiveis, multas elevadas, etc.
- Em obrigacoes, inclua apenas itens com prazo claro identificavel no documento (vencimentos, renovacoes, entregas, pagamentos, prazos de aviso previo, etc).
- A data_validade DEVE estar no formato YYYY-MM-DD e DEVE ser uma data futura ou igual a hoje ({$hoje}). Se a data nao estiver explicita ou ja tiver passado, OMITA a obrigacao.
- alerta_dias deve ser uma lista de inteiros (use [30] como padrao se nao houver indicio do contrario).
- Se nao encontrar nada relevante para um campo, use null (para strings) ou false (para booleanos) ou [] (para listas).
SYSTEM;

            if ($isDocx) {
                // OpenAI Vision nao processa DOCX/DOC: extrair texto via PhpWord e enviar como prompt.
                try {
                    $phpWord = \PhpOffice\PhpWord\IOFactory::load($fullPath);
                    $htmlWriter = \PhpOffice\PhpWord\IOFactory::createWriter($phpWord, 'HTML');
                    ob_start();
                    $htmlWriter->save('php://output');
                    $html = ob_get_clean() ?: '';
                } catch (\Throwable $e) {
                    Log::error('Falha ao ler DOCX para analise IA', ['error' => $e->getMessage()]);
                    return response()->json([
                        'success' => false,
                        'message' => 'Nao foi possivel ler este arquivo Word. Tente converter para PDF.',
                    ], 422);
                }

                $texto = trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                $texto = preg_replace('/\s+/', ' ', $texto);
                if (mb_strlen($texto) > 12000) {
                    $texto = mb_substr($texto, 0, 12000);
                }
                if (empty($texto)) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Documento sem texto suficiente para analisar.',
                    ], 422);
                }

                $prompt = "Texto extraido do documento Word:\n\n" . $texto;
                $resultado = IaExecutor::executar(
                    $empresaId, $request->user(), 'analisar_arquivo',
                    fn (AiService $s) => $s->gerarTexto($prompt, $systemPrompt)
                )->texto;
            } else {
                $prompt = 'Analise este documento e retorne o JSON com as informacoes solicitadas.';
                $resultado = IaExecutor::executar(
                    $empresaId, $request->user(), 'analisar_arquivo',
                    fn (AiService $s) => $s->analisarDocumento($fullPath, $mimeType, $prompt, $systemPrompt)
                )->texto;
            }

            $resultado = preg_replace('/^```json?\s*/i', '', $resultado);
            $resultado = preg_replace('/\s*```\s*$/', '', $resultado);
            $resultado = trim($resultado);

            $dados = json_decode($resultado, true);

            if (json_last_error() !== JSON_ERROR_NONE) {
                Log::warning('IA retornou JSON invalido na analise de upload de documento', ['resultado' => $resultado]);
                return response()->json([
                    'success' => false,
                    'message' => 'A IA nao conseguiu analisar o documento corretamente. Tente novamente.',
                ], 422);
            }

            foreach (['titulo', 'descricao', 'tipo_operacao', 'risco_texto', 'notas_clausula_sensivel'] as $campoTexto) {
                if (array_key_exists($campoTexto, $dados) && is_string($dados[$campoTexto])) {
                    $dados[$campoTexto] = trim($dados[$campoTexto]);
                }
            }

            // Sanitizar obrigacoes — descarta prazo ja vencido, mas mantem as
            // sem data: obrigacao de natureza continua ("manter o arquivo em
            // dia") existe e e cobrada, so nao vence. Descartar a sugestao por
            // nao ter data devolveria ao usuario o trabalho de redigita-la.
            if (!empty($dados['obrigacoes']) && is_array($dados['obrigacoes'])) {
                $dados['obrigacoes'] = array_values(array_filter($dados['obrigacoes'], function ($obg) use ($hoje) {
                    if (empty($obg['descricao'])) return false;
                    if (empty($obg['data_validade'])) return true;
                    return $obg['data_validade'] >= $hoje;
                }));
            } else {
                $dados['obrigacoes'] = [];
            }

            return response()->json([
                'success' => true,
                'dados' => $dados,
            ]);
        } catch (\App\Exceptions\CreditosIaEsgotadosException|\App\Exceptions\ProvedorIaLimiteException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error('Erro ao analisar upload com IA', ['error' => $e->getMessage()]);
            return response()->json([
                'success' => false,
                'message' => 'Erro ao analisar documento: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Sugere obrigacoes (e flags de risco/clausula sensivel) com base em um modelo + partes + dados preenchidos.
     * Renderiza o documento e envia o texto para a IA.
     */
    public function sugerirObrigacoesIa(Request $request): JsonResponse
    {
        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) {
            return response()->json(['success' => false, 'message' => 'Empresa não identificada'], 400);
        }

        $validated = $request->validate([
            'modelo_id' => 'required|exists:modelos,id',
            'partes' => 'nullable|array',
            'partes.*.parte_id' => 'required|exists:partes,id',
            'partes.*.papel' => 'required|string',
            'dados_preenchidos' => 'nullable|array',
        ]);

        try {
            $modelo = Modelo::with('campos')->findOrFail($validated['modelo_id']);
            if ($modelo->empresa_id !== $empresaId) {
                return response()->json(['success' => false, 'message' => 'Modelo não pertence a esta empresa'], 403);
            }

            $partesPorPapel = [];
            foreach ($validated['partes'] ?? [] as $p) {
                $parte = \App\Models\Parte::find($p['parte_id']);
                if ($parte) $partesPorPapel[$p['papel']] = $parte;
            }

            // Render to HTML, then strip to plain text
            $textoDocumento = '';
            if ($modelo->conteudo_html) {
                $html = $this->renderHtmlTemplate($modelo, $partesPorPapel, $validated['dados_preenchidos'] ?? []);
                $textoDocumento = trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            } else {
                // DOCX fallback: gerar DOCX temporário e converter para HTML
                $caminhoArquivo = $this->gerarDocxComVariaveis($modelo, $partesPorPapel, $validated['dados_preenchidos'] ?? [], $empresaId);
                $fullPath = storage_path('app/public/' . $caminhoArquivo);
                try {
                    $phpWord = \PhpOffice\PhpWord\IOFactory::load($fullPath);
                    $htmlWriter = \PhpOffice\PhpWord\IOFactory::createWriter($phpWord, 'HTML');
                    ob_start();
                    $htmlWriter->save('php://output');
                    $html = ob_get_clean();
                    $textoDocumento = trim(html_entity_decode(strip_tags($html ?: ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                } finally {
                    if (file_exists($fullPath)) @unlink($fullPath);
                }
            }

            $textoDocumento = preg_replace('/\s+/', ' ', $textoDocumento);
            if (mb_strlen($textoDocumento) > 12000) {
                $textoDocumento = mb_substr($textoDocumento, 0, 12000);
            }

            if (empty($textoDocumento)) {
                return response()->json(['success' => false, 'message' => 'Documento sem texto suficiente para analisar.'], 422);
            }

            $hoje = now()->toDateString();

            $empresaRiscoObg = Empresa::find($empresaId);
            $criterioRiscoPersonalizadoObg = trim((string) ($empresaRiscoObg->prompt_risco_personalizado ?? ''));
            $criterioRiscoObg = $criterioRiscoPersonalizadoObg !== ''
                ? "Defina risco_ativo como true seguindo o criterio especifico definido por esta empresa: \"{$criterioRiscoPersonalizadoObg}\"."
                : 'Defina risco_ativo como true APENAS se houver clausulas claramente arriscadas.';

            $systemPrompt = <<<SYSTEM
Voce e um assistente juridico especializado em analise de contratos brasileiros.
Analise o texto do documento e extraia obrigacoes objetivas com prazo definido, alem de sinalizar riscos.

Responda APENAS em JSON valido, sem markdown, sem blocos de codigo. Use o formato:
{
    "risco_ativo": true ou false,
    "risco_texto": "Descricao curta do risco identificado (sugestao, o usuario ainda precisa aceitar), ou null",
    "possui_clausula_sensivel": true ou false,
    "notas_clausula_sensivel": "Notas sobre o que requer atencao, ou null",
    "obrigacoes": [
        {
            "descricao": "Obrigacao curta e objetiva",
            "data_validade": "YYYY-MM-DD",
            "alerta_dias": [30]
        }
    ]
}

Regras:
- Em obrigacoes, inclua apenas itens com prazo claro identificavel no documento (vencimentos, renovacoes, entregas, pagamentos, prazos de aviso previo).
- A data_validade DEVE estar no formato YYYY-MM-DD e DEVE ser uma data futura ou igual a hoje ({$hoje}). Se a data nao estiver explicita ou ja tiver passado, OMITA a obrigacao.
- alerta_dias deve ser uma lista de inteiros (use [30] como padrao).
- {$criterioRiscoObg}
- Se nao houver risco/atencao necessaria/obrigacoes, retorne false/[] respectivamente.
SYSTEM;

            $prompt = "Texto do documento:\n\n" . $textoDocumento;

            $resultado = IaExecutor::executar(
                $empresaId, $request->user(), 'sugerir_obrigacoes',
                fn (AiService $s) => $s->gerarTexto($prompt, $systemPrompt)
            )->texto;

            $resultado = preg_replace('/^```json?\s*/i', '', $resultado);
            $resultado = preg_replace('/\s*```\s*$/', '', $resultado);
            $resultado = trim($resultado);

            $dados = json_decode($resultado, true);

            if (json_last_error() !== JSON_ERROR_NONE) {
                Log::warning('IA retornou JSON invalido em sugerirObrigacoesIa', ['resultado' => $resultado]);
                return response()->json(['success' => false, 'message' => 'A IA nao conseguiu analisar o documento. Tente novamente.'], 422);
            }

            if (!empty($dados['obrigacoes']) && is_array($dados['obrigacoes'])) {
                $dados['obrigacoes'] = array_values(array_filter($dados['obrigacoes'], function ($obg) use ($hoje) {
                    if (empty($obg['descricao']) || empty($obg['data_validade'])) return false;
                    return $obg['data_validade'] >= $hoje;
                }));
            } else {
                $dados['obrigacoes'] = [];
            }

            return response()->json(['success' => true, 'dados' => $dados]);
        } catch (\App\Exceptions\CreditosIaEsgotadosException|\App\Exceptions\ProvedorIaLimiteException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error('Erro ao sugerir obrigacoes com IA', ['error' => $e->getMessage()]);
            return response()->json(['success' => false, 'message' => 'Erro ao analisar com IA: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Atualiza o status da assinatura consultando o provedor (qualquer provider).
     * Itera TODAS as DocumentoAssinatura do doc — se enviou pra varios provedores,
     * todos sao consultados; se algum estiver assinado, o doc fica assinado.
     * GET /empresa/documentos/{id}/atualizar-status-multi
     */
    public function atualizarStatusMulti(Request $request, int $id): JsonResponse
    {
        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) return response()->json(['message' => 'Empresa não identificada'], 400);

        $documento = Documento::where('empresa_id', $empresaId)->find($id);
        if (!$documento) return response()->json(['message' => 'Documento não encontrado'], 404);

        $assinaturas = DocumentoAssinatura::where('documento_id', $documento->id)
            ->whereNotIn('status', [DocumentoAssinatura::STATUS_CANCELADO])
            ->get();

        if ($assinaturas->isEmpty()) {
            return response()->json(['message' => 'Documento sem assinatura ativa.'], 404);
        }

        $erros = [];
        foreach ($assinaturas as $assinatura) {
            $providerId = $assinatura->provider ?: DocumentoAssinatura::PROVIDER_CLICKSIGN;
            $envelopeId = $assinatura->provider_envelope_id ?: $assinatura->clicksign_envelope_id;
            $documentId = $assinatura->provider_document_id ?: $assinatura->clicksign_document_id;

            try {
                switch ($providerId) {
                    case DocumentoAssinatura::PROVIDER_CLICKSIGN:
                        $svc = \App\Services\ClickSignService::forEmpresa($empresaId);
                        if (!$svc) { $erros[] = 'ClickSign nao configurado'; break; }
                        $envelope = $svc->consultarEnvelope($envelopeId);
                        $eventos = $svc->consultarEventosEnvelope($envelopeId);
                        $statusProv = $envelope['data']['attributes']['status'] ?? null;
                        $todas = DocumentoAssinatura::where('clicksign_envelope_id', $envelopeId)->get();
                        $this->aplicarStatusClickSign($todas, $statusProv, $eventos['data'] ?? []);
                        break;

                    case DocumentoAssinatura::PROVIDER_ZAPSIGN:
                        $svc = \App\Services\ZapSignService::forEmpresa($empresaId);
                        if (!$svc) { $erros[] = 'ZapSign nao configurado'; break; }
                        $data = $svc->consultarStatus((string) $documentId);
                        if (!$data) { $erros[] = 'Falha ao consultar ZapSign'; break; }
                        $this->aplicarStatusZapSign($assinatura, $data);
                        break;

                    case DocumentoAssinatura::PROVIDER_DOCUSIGN:
                        $svc = \App\Services\DocuSignService::forEmpresa($empresaId);
                        if (!$svc) { $erros[] = 'DocuSign nao configurado'; break; }
                        $data = $svc->consultarStatus((string) $envelopeId);
                        if (!$data) { $erros[] = 'Falha ao consultar DocuSign'; break; }
                        $this->aplicarStatusDocuSign($assinatura, $data);
                        break;
                }
            } catch (\Throwable $e) {
                Log::error('atualizarStatusMulti: erro ao consultar provedor', [
                    'provider' => $providerId,
                    'documento_id' => $documento->id,
                    'error' => $e->getMessage(),
                ]);
                $erros[] = "{$providerId}: " . $e->getMessage();
            }
        }

        // Se alguma assinatura foi marcada como assinada, garante que o Documento esteja assinado tambem
        $documento->refresh();
        $algumaAssinada = DocumentoAssinatura::where('documento_id', $documento->id)
            ->where('status', DocumentoAssinatura::STATUS_ASSINADO)
            ->exists();
        if ($algumaAssinada && $documento->status !== Documento::STATUS_ASSINADO) {
            $documento->update(['status' => Documento::STATUS_ASSINADO]);
        }

        // Resumo dos signatarios pendentes em todas as assinaturas ativas
        $assinaturas = DocumentoAssinatura::where('documento_id', $documento->id)
            ->whereNotIn('status', [DocumentoAssinatura::STATUS_CANCELADO, DocumentoAssinatura::STATUS_ASSINADO])
            ->get();
        $pendentes = [];
        foreach ($assinaturas as $ass) {
            foreach ($ass->signatarios ?? [] as $sig) {
                if (($sig['status'] ?? '') !== 'assinado' && !empty($sig['nome'])) {
                    $pendentes[] = $sig['nome'] . ' (' . strtoupper($ass->provider) . ')';
                }
            }
        }

        $msg = $algumaAssinada
            ? 'Documento assinado!'
            : (!empty($pendentes) ? 'Aguardando assinatura: ' . implode(', ', array_unique($pendentes)) : 'Status atualizado.');
        if (!empty($erros)) $msg .= ' Avisos: ' . implode(' | ', $erros);

        return response()->json([
            'sucesso' => true,
            'message' => $msg,
        ]);
    }

    /**
     * Aplica status do ClickSign aos registros locais.
     * @param \Illuminate\Support\Collection<\App\Models\DocumentoAssinatura> $todasAssinaturas
     */
    public function aplicarStatusClickSign($todasAssinaturas, ?string $statusClickSign, array $eventosData): void
    {
        if ($statusClickSign === 'closed') {
            foreach ($todasAssinaturas as $ass) {
                // Releitura do banco IMEDIATAMENTE antes do guard: o webhook do
                // ClickSign (independente deste metodo) pode ter confirmado a
                // assinatura enquanto este cron ainda processava outros
                // envelopes — o objeto em memoria carregado no inicio da
                // execucao pode estar obsoleto. So a releitura garante que o
                // guard de idempotencia veja o estado real.
                $ass->refresh();

                // Idempotente: evita reaplicar (e reregistrar historico) quando o
                // mesmo envelope ja foi confirmado por um caminho anterior
                // (webhook ClickSign ou uma sincronizacao/clique manual anterior).
                if ($ass->status === DocumentoAssinatura::STATUS_ASSINADO) continue;

                $signatarios = $ass->signatarios ?? [];
                foreach ($signatarios as &$sig) {
                    $sig['status'] = 'assinado';
                }
                $ass->update([
                    'status' => DocumentoAssinatura::STATUS_ASSINADO,
                    // Nunca sobrescreve um assinado_em ja preenchido (defesa
                    // extra contra a mesma corrida, mesmo com o refresh acima).
                    'assinado_em' => $ass->assinado_em ?? now(),
                    'signatarios' => $signatarios,
                ]);
                $doc = Documento::find($ass->documento_id);
                if ($doc) {
                    $doc->update(['status' => Documento::STATUS_ASSINADO]);
                    $doc->registrarHistorico('Documento assinado', 'Assinatura confirmada via ClickSign.');
                }
            }
        } elseif ($statusClickSign === 'canceled') {
            foreach ($todasAssinaturas as $ass) {
                $ass->refresh();
                if ($ass->status === DocumentoAssinatura::STATUS_CANCELADO) continue;

                $ass->update(['status' => DocumentoAssinatura::STATUS_CANCELADO]);
                $doc = Documento::find($ass->documento_id);
                if ($doc) $doc->update(['status' => Documento::STATUS_CANCELADO]);
            }
        } elseif ($statusClickSign === 'running') {
            foreach ($todasAssinaturas as $ass) {
                $signatarios = $ass->signatarios ?? [];
                foreach ($eventosData as $evento) {
                    $tipo = $evento['attributes']['name'] ?? '';
                    $signer = $evento['attributes']['data']['signer'] ?? null;
                    $key = $signer['key'] ?? null;
                    $email = $signer['email'] ?? null;
                    if (in_array($tipo, ['sign', 'agree']) && ($key || $email)) {
                        foreach ($signatarios as &$sig) {
                            if ((($sig['id'] ?? '') === $key || ($sig['email'] ?? '') === $email) && ($sig['status'] ?? '') !== 'assinado') {
                                $sig['status'] = 'assinado';
                            }
                        }
                    }
                }
                $ass->update(['signatarios' => $signatarios]);
            }
        }
    }

    /**
     * Aplica status do ZapSign ao registro local.
     * Resposta da API ZapSign: { status: 'pending'|'signed', signers: [{ email, status, ... }, ...] }
     */
    public function aplicarStatusZapSign(DocumentoAssinatura $assinatura, array $data): void
    {
        // Releitura do banco antes de qualquer leitura de estado: evita agir
        // sobre um objeto obsoleto se o webhook ZapSign (caminho independente)
        // ja tiver confirmado a assinatura entre o carregamento e esta chamada.
        $assinatura->refresh();

        $statusProv = $data['status'] ?? null;
        $signersProv = $data['signers'] ?? [];

        // Atualiza status individual dos signatarios mantendo nome/email locais
        $signatariosLocais = $assinatura->signatarios ?? [];
        foreach ($signatariosLocais as &$sig) {
            $emailLocal = strtolower(trim((string) ($sig['email'] ?? '')));
            foreach ($signersProv as $sp) {
                $emailProv = strtolower(trim((string) ($sp['email'] ?? '')));
                if ($emailLocal && $emailLocal === $emailProv) {
                    $sig['status'] = ($sp['status'] ?? '') === 'signed' ? 'assinado' : 'pendente';
                    break;
                }
            }
        }

        $todosAssinaram = $statusProv === 'signed' || (
            !empty($signersProv) && collect($signersProv)->every(fn($s) => ($s['status'] ?? '') === 'signed')
        );

        if ($todosAssinaram) {
            // Idempotente: nao reregistra historico se ja estava assinado (evita
            // duplicar quando webhook e sincronizacao automatica/manual se cruzam).
            $jaEstavaAssinado = $assinatura->status === DocumentoAssinatura::STATUS_ASSINADO;

            $assinatura->update([
                'status' => DocumentoAssinatura::STATUS_ASSINADO,
                'assinado_em' => $assinatura->assinado_em ?? now(),
                'signatarios' => $signatariosLocais,
            ]);
            $doc = Documento::find($assinatura->documento_id);
            if ($doc) {
                $doc->update(['status' => Documento::STATUS_ASSINADO]);
                if (!$jaEstavaAssinado) {
                    $doc->registrarHistorico('Documento assinado', 'Assinatura confirmada via ZapSign.');
                }
            }
        } else {
            $assinatura->update(['signatarios' => $signatariosLocais]);
        }
    }

    /**
     * Aplica status do DocuSign ao registro local.
     */
    public function aplicarStatusDocuSign(DocumentoAssinatura $assinatura, array $data): void
    {
        // Releitura do banco antes de qualquer leitura de estado: evita agir
        // sobre um objeto obsoleto se o webhook DocuSign (caminho independente)
        // ja tiver confirmado a assinatura entre o carregamento e esta chamada.
        $assinatura->refresh();

        $statusProv = $data['status'] ?? null;
        $signersProv = $data['recipients']['signers'] ?? [];

        $signatariosLocais = $assinatura->signatarios ?? [];
        foreach ($signatariosLocais as &$sig) {
            $emailLocal = strtolower(trim((string) ($sig['email'] ?? '')));
            foreach ($signersProv as $sp) {
                $emailProv = strtolower(trim((string) ($sp['email'] ?? '')));
                if ($emailLocal && $emailLocal === $emailProv) {
                    $sig['status'] = ($sp['status'] ?? '') === 'completed' ? 'assinado' : 'pendente';
                    break;
                }
            }
        }

        if ($statusProv === 'completed') {
            $jaEstavaAssinado = $assinatura->status === DocumentoAssinatura::STATUS_ASSINADO;

            $assinatura->update([
                'status' => DocumentoAssinatura::STATUS_ASSINADO,
                'assinado_em' => $assinatura->assinado_em ?? now(),
                'signatarios' => $signatariosLocais,
            ]);
            $doc = Documento::find($assinatura->documento_id);
            if ($doc) {
                $doc->update(['status' => Documento::STATUS_ASSINADO]);
                if (!$jaEstavaAssinado) {
                    $doc->registrarHistorico('Documento assinado', 'Assinatura confirmada via DocuSign.');
                }
            }
        } elseif ($statusProv === 'voided' || $statusProv === 'declined') {
            $assinatura->update(['status' => DocumentoAssinatura::STATUS_CANCELADO]);
        } else {
            $assinatura->update(['signatarios' => $signatariosLocais]);
        }
    }

    /**
     * Cancela a assinatura atual do documento (qualquer provider).
     * POST /empresa/documentos/{id}/cancelar-assinatura-multi
     */
    public function cancelarAssinaturaMulti(Request $request, int $id): JsonResponse
    {
        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) return response()->json(['message' => 'Empresa não identificada'], 400);

        $documento = Documento::where('empresa_id', $empresaId)
            ->with(['assinatura', 'assinaturaAtual'])
            ->find($id);

        if (!$documento) return response()->json(['message' => 'Documento não encontrado'], 404);

        $resolvido = $this->resolverAssinaturaAtual($documento);
        if (!$resolvido) {
            return response()->json(['message' => 'Documento sem assinatura ativa.'], 404);
        }
        [$assinatura, $providerId, $envelopeId, $documentId] = $resolvido;

        $motivo = $request->input('motivo', 'Cancelado pelo emissor');
        $ok = false;

        switch ($providerId) {
            case \App\Models\DocumentoAssinatura::PROVIDER_CLICKSIGN:
                $svc = \App\Services\ClickSignService::forEmpresa($empresaId);
                if (!$svc) return response()->json(['message' => 'ClickSign não configurado.'], 400);
                $ok = $svc->cancelarDocumento($envelopeId, (string) $documentId);
                break;
            case \App\Models\DocumentoAssinatura::PROVIDER_ZAPSIGN:
                $svc = \App\Services\ZapSignService::forEmpresa($empresaId);
                if (!$svc) return response()->json(['message' => 'ZapSign não configurado.'], 400);
                $ok = $svc->cancelarDocumento((string) $documentId);
                break;
            case \App\Models\DocumentoAssinatura::PROVIDER_DOCUSIGN:
                $svc = \App\Services\DocuSignService::forEmpresa($empresaId);
                if (!$svc) return response()->json(['message' => 'DocuSign não configurado.'], 400);
                $ok = $svc->cancelarEnvelope($envelopeId, $motivo);
                break;
        }

        if (!$ok) {
            return response()->json(['message' => 'Falha ao cancelar no provedor.'], 502);
        }

        $assinatura->update(['status' => DocumentoAssinatura::STATUS_CANCELADO]);
        // Reverte status do documento se nao estiver assinado
        if ($documento->status === 'enviado_assinatura') {
            $documento->update(['status' => 'rascunho']);
        }

        return response()->json(['sucesso' => true, 'message' => 'Assinatura cancelada.']);
    }

    /**
     * Reenvia notificacao para signatarios pendentes (qualquer provider).
     * POST /empresa/documentos/{id}/reenviar-notificacao-multi
     */
    public function reenviarNotificacaoMulti(Request $request, int $id): JsonResponse
    {
        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) return response()->json(['message' => 'Empresa não identificada'], 400);

        $documento = Documento::where('empresa_id', $empresaId)
            ->with(['assinatura', 'assinaturaAtual'])
            ->find($id);

        if (!$documento) return response()->json(['message' => 'Documento não encontrado'], 404);

        $resolvido = $this->resolverAssinaturaAtual($documento);
        if (!$resolvido) {
            return response()->json(['message' => 'Documento sem assinatura ativa.'], 404);
        }
        [, $providerId, $envelopeId, $documentId] = $resolvido;

        $ok = false;
        switch ($providerId) {
            case \App\Models\DocumentoAssinatura::PROVIDER_CLICKSIGN:
                $svc = \App\Services\ClickSignService::forEmpresa($empresaId);
                if (!$svc) return response()->json(['message' => 'ClickSign não configurado.'], 400);
                $ok = $svc->notificarTodosSignatarios($envelopeId);
                break;
            case \App\Models\DocumentoAssinatura::PROVIDER_ZAPSIGN:
                $svc = \App\Services\ZapSignService::forEmpresa($empresaId);
                if (!$svc) return response()->json(['message' => 'ZapSign não configurado.'], 400);
                $ok = $svc->notificarSignatarios((string) $documentId);
                break;
            case \App\Models\DocumentoAssinatura::PROVIDER_DOCUSIGN:
                $svc = \App\Services\DocuSignService::forEmpresa($empresaId);
                if (!$svc) return response()->json(['message' => 'DocuSign não configurado.'], 400);
                $ok = $svc->notificarSignatarios($envelopeId);
                break;
        }

        if (!$ok) {
            return response()->json(['message' => 'Falha ao reenviar notificação.'], 502);
        }

        return response()->json(['sucesso' => true, 'message' => 'Notificação reenviada aos signatários pendentes.']);
    }

    /**
     * Lista os provedores de assinatura configurados e ATIVOS para a empresa atual.
     * GET /empresa/assinadores
     */
    public function assinadoresDisponiveis(Request $request): JsonResponse
    {
        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        $providers = [];

        $cs = \App\Models\EmpresaClickSignConfig::where('empresa_id', $empresaId)->first();
        if ($cs && $cs->access_token && $cs->ativo) {
            $providers[] = ['id' => 'clicksign', 'label' => 'ClickSign', 'ambiente_producao' => (bool) $cs->ambiente_producao];
        }

        $zs = \App\Models\EmpresaZapSignConfig::where('empresa_id', $empresaId)->first();
        if ($zs && $zs->api_token && $zs->ativo) {
            $providers[] = ['id' => 'zapsign', 'label' => 'ZapSign', 'ambiente_producao' => (bool) $zs->ambiente_producao];
        }

        $ds = \App\Models\EmpresaDocuSignConfig::where('empresa_id', $empresaId)->first();
        if ($ds && $ds->integration_key && $ds->user_id && $ds->account_id && $ds->private_key && $ds->ativo) {
            $providers[] = ['id' => 'docusign', 'label' => 'DocuSign', 'ambiente_producao' => (bool) $ds->ambiente_producao];
        }

        return response()->json(['providers' => $providers]);
    }

    /**
     * Endpoint unificado para envio de assinatura — roteia pelo provedor escolhido.
     * Suporta multiplos documentos no mesmo envelope (contrato + anexos).
     *
     * POST /empresa/documentos/enviar-assinatura
     * Body: { provider: 'clicksign'|'zapsign'|'docusign', documento_ids: number[], signatarios: [...], opcoes?: {} }
     */
    public function enviarAssinaturaMulti(Request $request): JsonResponse
    {
        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        $validated = $request->validate([
            'provider' => 'required|in:clicksign,zapsign,docusign',
            'documento_ids' => 'required|array|min:1',
            'documento_ids.*' => 'integer|exists:documentos,id',
            'signatarios' => 'required|array|min:1',
            'signatarios.*.nome' => 'required|string',
            'signatarios.*.email' => 'required|email',
            'signatarios.*.telefone' => 'nullable|string',
            'signatarios.*.cpf' => 'nullable|string',
            // Papel de parte ("PARTE_1", "CONJUGE_PARTE_1") -- usado pelo DocuSign
            // pra achar a ancora {{ASSINATURA_PARTE_1}} no documento por QUEM a
            // parte e, nao pela posicao na lista de signatarios.
            'signatarios.*.papel' => 'nullable|string|max:50',
            'opcoes' => 'nullable|array',
            // Confirma o envio do DocuSign mesmo faltando o signatario conjuge
            // que o modelo exige pra alguma parte ativa (ver
            // DocuSignService::partesComConjugeFaltante()) -- sem isso, esse
            // caso volta 422 com erro=conjuge_ausente em vez de enviar sem o
            // conjuge em silencio.
            'opcoes.ignorar_conjuge' => 'nullable|boolean',
            'force' => 'nullable|boolean',
        ]);

        $documentos = Documento::whereIn('id', $validated['documento_ids'])
            ->where('empresa_id', $empresaId)
            ->get();

        if ($documentos->count() !== count($validated['documento_ids'])) {
            return response()->json(['message' => 'Alguns documentos não pertencem a esta empresa.'], 403);
        }

        $force = (bool) ($validated['force'] ?? false);

        // Detecta docs com assinatura ativa — pede confirmacao em vez de bloquear
        if (!$force) {
            $jaEnviados = [];
            foreach ($documentos as $doc) {
                $existente = DocumentoAssinatura::where('documento_id', $doc->id)
                    ->whereIn('status', [DocumentoAssinatura::STATUS_ENVIADO, DocumentoAssinatura::STATUS_ASSINADO])
                    ->first();
                if ($existente) {
                    $jaEnviados[] = ['id' => $doc->id, 'titulo' => $doc->titulo, 'status' => $existente->status];
                }
            }
            if (!empty($jaEnviados)) {
                $msg = count($jaEnviados) === 1
                    ? "O documento '{$jaEnviados[0]['titulo']}' já foi enviado para assinatura. Deseja reenviar mesmo assim?"
                    : count($jaEnviados) . ' documentos já foram enviados para assinatura. Deseja reenviar mesmo assim?';
                return response()->json([
                    'requires_confirmation' => true,
                    'documentos_ja_enviados' => $jaEnviados,
                    'message' => $msg,
                ], 409);
            }
        }

        switch ($validated['provider']) {
            case 'clicksign':
                $svc = \App\Services\ClickSignService::forEmpresa($empresaId);
                if (!$svc) {
                    return response()->json(['message' => 'ClickSign não configurado para esta empresa.'], 400);
                }
                $resultado = $svc->enviarLoteParaAssinatura($documentos->all(), $validated['signatarios']);
                if (!($resultado['sucesso'] ?? false)) {
                    return response()->json(['message' => $resultado['mensagem'] ?? 'Falha no envio.'], 422);
                }
                // ClickSignService ja persiste DocumentoAssinatura nos campos clicksign_*; copia para os campos genericos
                foreach ($documentos as $doc) {
                    $assinatura = DocumentoAssinatura::where('documento_id', $doc->id)->latest('id')->first();
                    if ($assinatura) {
                        $assinatura->update([
                            'provider' => DocumentoAssinatura::PROVIDER_CLICKSIGN,
                            'provider_envelope_id' => $assinatura->clicksign_envelope_id,
                            'provider_document_id' => $assinatura->clicksign_document_id,
                        ]);
                    }
                    if ($doc->status !== 'enviado_assinatura') {
                        $doc->update(['status' => 'enviado_assinatura']);
                    }
                }
                return response()->json($resultado);

            case 'zapsign':
                $svc = \App\Services\ZapSignService::forEmpresa($empresaId);
                if (!$svc) {
                    return response()->json(['message' => 'ZapSign não configurado para esta empresa.'], 400);
                }
                // Em reenvio, marca assinaturas antigas como canceladas pra nao confundir o "Atualizar Status"
                if ($force) {
                    foreach ($documentos as $doc) {
                        DocumentoAssinatura::where('documento_id', $doc->id)
                            ->where('provider', DocumentoAssinatura::PROVIDER_ZAPSIGN)
                            ->where('status', DocumentoAssinatura::STATUS_ENVIADO)
                            ->update(['status' => DocumentoAssinatura::STATUS_CANCELADO]);
                    }
                }
                $resultado = $svc->enviarParaAssinatura($documentos->all(), $validated['signatarios'], $validated['opcoes'] ?? []);
                if (!($resultado['sucesso'] ?? false)) {
                    return response()->json(['message' => $resultado['mensagem'] ?? 'Falha no envio.'], 422);
                }
                foreach ($resultado['documentos'] as $info) {
                    // Chave inclui provider_envelope_id pra que reenvios criem linha nova em vez de sobrescrever
                    DocumentoAssinatura::updateOrCreate(
                        [
                            'documento_id' => $info['documento_id'],
                            'provider' => DocumentoAssinatura::PROVIDER_ZAPSIGN,
                            'provider_envelope_id' => $info['provider_envelope_id'],
                        ],
                        [
                            'provider_document_id' => $info['provider_document_id'],
                            'status' => DocumentoAssinatura::STATUS_ENVIADO,
                            'enviado_em' => now(),
                            'signatarios' => $validated['signatarios'],
                        ]
                    );
                    $doc = Documento::find($info['documento_id']);
                    if ($doc && $doc->status !== 'enviado_assinatura' && $doc->status !== Documento::STATUS_ASSINADO) {
                        $doc->update(['status' => 'enviado_assinatura']);
                    }
                }
                return response()->json($resultado);

            case 'docusign':
                $svc = \App\Services\DocuSignService::forEmpresa($empresaId);
                if (!$svc) {
                    return response()->json(['message' => 'DocuSign não configurado para esta empresa.'], 400);
                }
                if ($force) {
                    foreach ($documentos as $doc) {
                        DocumentoAssinatura::where('documento_id', $doc->id)
                            ->where('provider', DocumentoAssinatura::PROVIDER_DOCUSIGN)
                            ->where('status', DocumentoAssinatura::STATUS_ENVIADO)
                            ->update(['status' => DocumentoAssinatura::STATUS_CANCELADO]);
                    }
                }
                $resultado = $svc->enviarParaAssinatura($documentos->all(), $validated['signatarios'], $validated['opcoes'] ?? []);
                if (!($resultado['sucesso'] ?? false)) {
                    // Guarda do conjuge (rodada 2 da revisao) -- formato proprio
                    // (erro/parte), nao o generico {message}, pro front oferecer
                    // "confirmar envio sem o conjuge" em vez de so mostrar um erro.
                    if (($resultado['erro'] ?? null) === 'conjuge_ausente') {
                        return response()->json([
                            'erro' => 'conjuge_ausente',
                            'parte' => $resultado['parte'],
                            'mensagem' => $resultado['mensagem'],
                        ], 422);
                    }
                    return response()->json(['message' => $resultado['mensagem'] ?? 'Falha no envio.'], 422);
                }
                foreach ($resultado['documentos'] as $info) {
                    DocumentoAssinatura::updateOrCreate(
                        [
                            'documento_id' => $info['documento_id'],
                            'provider' => DocumentoAssinatura::PROVIDER_DOCUSIGN,
                            'provider_envelope_id' => $info['provider_envelope_id'],
                        ],
                        [
                            'provider_document_id' => $info['provider_document_id'],
                            'status' => DocumentoAssinatura::STATUS_ENVIADO,
                            'enviado_em' => now(),
                            'signatarios' => $validated['signatarios'],
                        ]
                    );
                    $doc = Documento::find($info['documento_id']);
                    if ($doc && $doc->status !== 'enviado_assinatura' && $doc->status !== Documento::STATUS_ASSINADO) {
                        $doc->update(['status' => 'enviado_assinatura']);
                    }
                }
                return response()->json($resultado);
        }

        return response()->json(['message' => 'Provedor desconhecido'], 422);
    }
}
