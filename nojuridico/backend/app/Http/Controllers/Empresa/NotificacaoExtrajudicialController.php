<?php

namespace App\Http\Controllers\Empresa;

use App\Http\Controllers\Concerns\AutorizaAcaoDaEmpresa;
use App\Http\Controllers\Controller;
use App\Models\Documento;
use App\Models\Empresa;
use App\Models\NotificacaoExtrajudicial;
use App\Models\NotificacaoExtrajudicialAnexo;
use App\Models\NotificacaoExtrajudicialContador;
use App\Models\NotificacaoExtrajudicialEvento;
use App\Models\User;
use App\Services\GreenSignService;
use App\Services\NotificacaoExtrajudicialAvisoService;
use App\Services\PermissaoService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Notificacao extrajudicial: envio, acompanhamento e encerramento.
 *
 * Tres habilidades gateiam este controller, uma por natureza de acao:
 * `notificacoes_extrajudiciais.visualizar` (index, dashboard, show e os
 * downloads), `.editar` (registrar o que veio do destinatario: retorno e
 * cumprimento) e `.gerenciar` (o que sai da empresa ou fecha o caso: enviar,
 * reenviar, encerrar). Antes disto nao havia checagem nenhuma -- qualquer
 * vinculo ativo encerrava notificacao alheia. O prefixo esta mapeado para o
 * modulo `greensign` em PermissaoService::MAPA_MODULO_PLANO; sem esse
 * mapeamento a habilidade seria negada em silencio a todo nao-owner.
 */
class NotificacaoExtrajudicialController extends Controller
{
    use AutorizaAcaoDaEmpresa;

    /** Todos os arquivos da empresa vivem no disco `public` (padrao da casa). */
    private const ANEXO_DISCO = 'public';

    /** 20 MB, em KB (o que a regra `max` do Laravel espera). */
    private const ANEXO_TAMANHO_MAXIMO_KB = 20 * 1024;

    public const ANEXO_EXTENSOES = ['pdf', 'jpg', 'jpeg', 'png', 'webp', 'docx', 'xlsx'];

    /**
     * As unicas colunas por que o Controle ordena. Whitelist e nao "qualquer
     * coluna": `ordenar` vem da URL, e ordenar por coluna arbitraria expoe a
     * tabela inteira ao parametro (e derruba a consulta em coluna que nao
     * existe). Valor de fora e ignorado, nao recusado -- ver linhasDoControle.
     */
    private const ORDENACAO_PERMITIDA = [
        'referencia',
        'created_at',
        'data_limite',
        'destinatario_nome',
        'status_tecnico',
    ];

    /**
     * Teto de linhas da exportacao. Um PDF de milhares de linhas nao e um
     * relatorio -- e um timeout. A tela avisa quando o corte acontece.
     */
    private const EXPORTACAO_LIMITE_LINHAS = 500;

    /** Teto de notificacoes por download em lote (cada uma vira 1-2 PDFs no ZIP). */
    private const DOWNLOAD_LOTE_LIMITE = 50;

    /**
     * As colunas da exportacao, definidas UMA vez: o PDF as imprime e o XLSX
     * do front as recebe prontas (mesmo endpoint, `formato=json`). Duas
     * listas de colunas seriam duas planilhas diferentes com o mesmo nome.
     */
    private const COLUNAS_EXPORTACAO = [
        'Referência',
        'Destinatário',
        'E-mail',
        'Tipo',
        'Documento',
        'Envio',
        'Entrega',
        'Abertura',
        'Prazo',
        'Status',
        'Retorno',
        'Resultado',
        'Responsável',
    ];

    private const ROTULO_STATUS_TECNICO = [
        NotificacaoExtrajudicial::STATUS_TECNICO_GERADA => 'Gerada',
        NotificacaoExtrajudicial::STATUS_TECNICO_ENVIADA => 'Enviada',
        NotificacaoExtrajudicial::STATUS_TECNICO_ENTREGUE => 'Entregue',
        NotificacaoExtrajudicial::STATUS_TECNICO_ABERTA => 'Aberta',
        NotificacaoExtrajudicial::STATUS_TECNICO_COM_ERRO => 'Com erro',
        NotificacaoExtrajudicial::STATUS_TECNICO_REENVIADA => 'Reenviada',
    ];

    private const ROTULO_STATUS_RETORNO = [
        NotificacaoExtrajudicial::STATUS_RETORNO_NAO_RECEBIDO => 'Não recebido',
        NotificacaoExtrajudicial::STATUS_RETORNO_RECEBIDO => 'Recebido',
    ];

    private const ROTULO_PRAZO = [
        NotificacaoExtrajudicial::PRAZO_SEM_PRAZO => 'Sem prazo definido',
        NotificacaoExtrajudicial::PRAZO_ESGOTADO => 'Esgotado',
        NotificacaoExtrajudicial::PRAZO_VENCENDO_HOJE => 'Vence hoje',
        NotificacaoExtrajudicial::PRAZO_VENCENDO_EM_BREVE => 'Vencendo em breve',
        NotificacaoExtrajudicial::PRAZO_DENTRO_DO_PRAZO => 'Dentro do prazo',
    ];

    private const ROTULO_RESULTADO = [
        NotificacaoExtrajudicial::RESULTADO_CUMPRIDA => 'Cumprida',
        NotificacaoExtrajudicial::RESULTADO_CUMPRIMENTO_PARCIAL => 'Cumprimento parcial',
        NotificacaoExtrajudicial::RESULTADO_PROVIDENCIA_NECESSARIA => 'Providência necessária',
        NotificacaoExtrajudicial::RESULTADO_RETORNO_EM_ANALISE => 'Retorno em análise',
        NotificacaoExtrajudicial::RESULTADO_AGUARDANDO_RETORNO => 'Aguardando retorno',
    ];

    /** MIME real -> extensao com que o arquivo e gravado (ver extensaoDoAnexo). */
    private const ANEXO_EXTENSAO_POR_MIME = [
        'application/pdf' => 'pdf',
        'application/x-pdf' => 'pdf',
        'image/jpeg' => 'jpg',
        'image/pjpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
    ];

    /**
     * Cria o registro de acompanhamento e dispara o envio de verdade via
     * GreenSign (reaproveita GreenSignService::enviarDocumentoPorEmail, sem
     * alterar nada nela). Mesmo se o envio falhar, o registro é criado com
     * status_tecnico=com_erro -- dá visibilidade do erro em vez de escondê-lo.
     *
     * "Enviar AR digital" e "Enviar como notificação" são a mesma ação --
     * todo envio via GreenSign é uma notificação, os campos de
     * acompanhamento jurídico (tipo/providência/prazo/responsável/equipe)
     * são só um complemento opcional. Por isso: aceita múltiplos
     * destinatários num envio só (1 e-mail, N cópias), igual o envio
     * avulso antigo -- e gera 1 NotificacaoExtrajudicial POR destinatário
     * (mantendo "1 notificação = 1 destinatário"), todas apontando pro
     * mesmo ar_digital_envio_id.
     */
    public function store(Request $request, int $documentoId): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'notificacoes_extrajudiciais.gerenciar')) {
            return $erro;
        }

        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        if ($resp = $this->exigeModuloGreenSign($empresaId)) {
            return $resp;
        }

        $documento = Documento::where('id', $documentoId)->where('empresa_id', $empresaId)->first();
        if (!$documento) {
            return response()->json(['message' => 'Documento não encontrado'], 404);
        }

        $validated = $request->validate([
            'tipo' => 'nullable|string|max:100',
            'assunto' => 'nullable|string|max:500',
            'corpo' => 'nullable|string',
            'destinatarios' => 'required|array|min:1',
            'destinatarios.*.nome' => 'nullable|string|max:150',
            'destinatarios.*.email' => 'required|email|max:150',
            'destinatarios.*.parte_id' => 'nullable|integer|exists:partes,id',
            'destinatarios.*.origem' => 'nullable|in:parte,conjuge',
            'providencia_exigida' => 'nullable|string',
            'prazo_regra' => 'nullable|in:contado_envio,contado_entrega,contado_abertura,data_fixa',
            'prazo_dias' => 'required_if:prazo_regra,contado_envio,contado_entrega,contado_abertura|nullable|integer|min:1',
            'prazo_data_fixa' => 'required_if:prazo_regra,data_fixa|nullable|date',
            'responsavel_id' => 'nullable|integer|exists:users,id',
            'equipe_ids' => 'nullable|array',
            'equipe_ids.*' => 'integer|exists:users,id',
            'anexos_documento_ids' => 'nullable|array',
            'anexos_documento_ids.*' => 'integer',
        ]);

        $service = GreenSignService::forEmpresa($empresaId);
        if (!$service) {
            return response()->json(['message' => 'GreenSign não configurada ou inativa.'], 400);
        }

        $documentosExtras = [];
        if (!empty($validated['anexos_documento_ids'])) {
            $documentosExtras = Documento::whereIn('id', $validated['anexos_documento_ids'])
                ->where('empresa_id', $empresaId)
                ->get()
                ->all();
        }

        // Resolve a data limite conforme a regra de contagem do prazo. Sem
        // regra definida (campo opcional), fica sem prazo. Contado da
        // entrega/abertura so e conhecida quando esse evento acontecer de
        // verdade (a sincronizacao que faz esse backfill e trabalho de fase
        // futura) -- fica null ate la, e a tela de detalhes/controle mostra
        // "prazo nao iniciado" nesse caso.
        $dataLimite = match ($validated['prazo_regra'] ?? null) {
            'contado_envio' => now()->addDays((int) $validated['prazo_dias'])->toDateString(),
            'data_fixa' => $validated['prazo_data_fixa'],
            default => null,
        };

        $resultadoEnvio = $service->enviarDocumentoPorEmail(
            $documento,
            array_map(fn ($d) => ['nome' => $d['nome'] ?? '', 'email' => $d['email']], $validated['destinatarios']),
            $documentosExtras,
            [
                'assunto' => $validated['assunto'] ?? null,
                'corpo' => $validated['corpo'] ?? null,
            ]
        );

        $enviouComSucesso = $resultadoEnvio['sucesso'] ?? false;
        $usuario = $request->user();
        // A PERSISTENCIA e transacional; o envio acima nao. Um erro no meio do
        // laco (contador de referencia, pivot da equipe, evento) deixava as
        // notificacoes dos destinatarios anteriores gravadas e abortava o
        // resto -- envio unico com metade das notificacoes no banco. O envio
        // GreenSign fica FORA de proposito: e-mail disparado nao volta com
        // rollback, e transacao aberta em volta de chamada de rede segura a
        // conexao do banco pelo tempo que a GreenSign levar para responder.
        try {
            $notificacoesCriadas = DB::transaction(function () use (
                $validated,
                $empresaId,
                $documento,
                $dataLimite,
                $resultadoEnvio,
                $enviouComSucesso,
                $usuario
            ) {
                $criadas = [];

                foreach ($validated['destinatarios'] as $dest) {
                    $notificacao = NotificacaoExtrajudicial::create([
                        'empresa_id' => $empresaId,
                        'referencia' => NotificacaoExtrajudicialContador::proximaReferencia($empresaId),
                        'ano' => (int) now()->format('Y'),
                        // ?? antes do ?: -- os campos abaixo sao `nullable` na
                        // validacao, entao a chave simplesmente NAO VEM quando o
                        // modal manda `undefined` (o caso do envio rapido). Ler a
                        // chave direto virava "Undefined array key" e 500.
                        'tipo' => ($validated['tipo'] ?? null) ?: 'AR Digital',
                        'documento_id' => $documento->id,
                        'ar_digital_envio_id' => $enviouComSucesso ? ($resultadoEnvio['envio_id'] ?? null) : null,
                        'parte_id' => $dest['parte_id'] ?? null,
                        'destinatario_nome' => ($dest['nome'] ?? null) ?: $dest['email'],
                        'destinatario_email' => $dest['email'],
                        'responsavel_id' => $validated['responsavel_id'] ?? null,
                        'providencia_exigida' => $validated['providencia_exigida'] ?? null,
                        'prazo_regra' => $validated['prazo_regra'] ?? null,
                        'prazo_dias' => in_array($validated['prazo_regra'] ?? null, ['contado_envio', 'contado_entrega', 'contado_abertura'], true)
                            ? (int) $validated['prazo_dias'] : null,
                        'prazo_data_fixa' => ($validated['prazo_regra'] ?? null) === 'data_fixa' ? $validated['prazo_data_fixa'] : null,
                        'data_limite' => $dataLimite,
                        'status_tecnico' => $enviouComSucesso
                            ? NotificacaoExtrajudicial::STATUS_TECNICO_ENVIADA
                            : NotificacaoExtrajudicial::STATUS_TECNICO_COM_ERRO,
                        'status_tecnico_atualizado_em' => now(),
                        'created_by' => $usuario?->id,
                    ]);

                    if (!empty($validated['equipe_ids'])) {
                        $notificacao->equipe()->attach($validated['equipe_ids']);
                    }

                    $notificacao->registrarEvento(NotificacaoExtrajudicialEvento::EVENTO_GERADA, $usuario, 'Notificação criada.');

                    if ($enviouComSucesso) {
                        $notificacao->registrarEvento(
                            NotificacaoExtrajudicialEvento::EVENTO_ENVIADA,
                            $usuario,
                            'Enviada via GreenSign para ' . $dest['email'] . '.'
                        );
                    } else {
                        $notificacao->registrarEvento(
                            NotificacaoExtrajudicialEvento::EVENTO_ERRO,
                            $usuario,
                            $resultadoEnvio['mensagem'] ?? 'Falha no envio.'
                        );
                    }

                    $criadas[] = [
                        'id' => $notificacao->id,
                        'referencia' => $notificacao->referencia,
                        'status_tecnico' => $notificacao->status_tecnico,
                    ];
                }

                return $criadas;
            });
        } catch (\Throwable $e) {
            // O rollback e a decisao certa, mas apaga o unico registro do que
            // acabou de sair: quando o envio foi ACEITO, o destinatario recebeu
            // a notificacao e o banco nao tem linha nenhuma dela. Sem esta
            // entrada o vestigio seria o stack trace generico do 500, que
            // ninguem cruza com "fulano recebeu uma notificacao que o sistema
            // nao conhece". O `ar_digital_envio_id` e a ponte: essa linha e
            // criada pelo GreenSignService FORA da transacao e sobrevive ao
            // rollback, com destinatarios, assunto e resposta da API.
            Log::error('Notificacao extrajudicial: falha ao persistir o envio (rollback)', [
                'empresa_id' => $empresaId,
                'documento_id' => $documento->id,
                'envio_aceito' => $enviouComSucesso,
                'ar_digital_envio_id' => $enviouComSucesso ? ($resultadoEnvio['envio_id'] ?? null) : null,
                'identificador_cliente' => $resultadoEnvio['identificador_cliente'] ?? null,
                'destinatarios' => array_map(
                    fn ($d) => $this->emailMascaradoParaLog($d['email'] ?? null),
                    $validated['destinatarios']
                ),
                'user_id' => $usuario?->id,
                'excecao' => $e::class,
                'erro' => $e->getMessage(),
            ]);

            throw $e;
        }

        $plural = count($notificacoesCriadas) > 1;

        return response()->json([
            'sucesso' => $enviouComSucesso,
            'mensagem' => $enviouComSucesso
                ? ($plural ? 'Notificações criadas e enviadas com sucesso.' : 'Notificação criada e enviada com sucesso.')
                : (($plural ? 'Notificações criadas' : 'Notificação criada') . ', mas o envio falhou: ' . ($resultadoEnvio['mensagem'] ?? 'erro desconhecido')),
            'notificacoes' => $notificacoesCriadas,
            'notificacao' => $notificacoesCriadas[0] ?? null,
        ], $enviouComSucesso ? 201 : 422);
    }

    /**
     * Tela "Dashboard" (visão geral do módulo) -- agrega o que o Controle
     * e os Detalhes alimentam: contagens por status/prazo, o "andamento"
     * (enviadas -> entregues -> abertas -> retornos, cruzando com o envio
     * GreenSign vinculado) e as notificações que pedem uma próxima ação.
     * Também serve os chips de resumo da tela de Controle -- mesma consulta,
     * evita duplicar essa agregação em outro endpoint.
     */
    public function dashboard(Request $request): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'notificacoes_extrajudiciais.visualizar')) {
            return $erro;
        }

        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        if ($resp = $this->exigeModuloGreenSign($empresaId)) {
            return $resp;
        }

        $todas = NotificacaoExtrajudicial::where('empresa_id', $empresaId)
            ->with(['responsavel:id,name', 'arDigitalEnvio'])
            ->get();

        // "Vencendo em breve" e a MESMA configuracao que o alerta de prazo do
        // sino le (L3): o maior limiar da empresa, 5 por padrao. Era um
        // `addDays(5)` fixo -- a empresa que pedia aviso com 10 dias via o
        // dashboard discordar do alerta que ela mesma recebia.
        $limiarEmBreve = $this->limiarVencendoEmBreve($empresaId);

        $prazos = [
            'esgotado' => 0,
            'vencendo_hoje' => 0,
            'vencendo_em_breve' => 0,
            'dentro_do_prazo' => 0,
            'sem_prazo' => 0,
        ];
        $entregues = 0;
        $abertas = 0;

        foreach ($todas as $n) {
            // A MESMA regra que o filtro `entrega` do Controle usa -- e ela e
            // CUMULATIVA (quem ja abriu continua contando como entregue).
            // Contar aqui e filtrar por `status_tecnico` (estado atual) la
            // era o descompasso: card 10, lista 6.
            if ($n->foiEntregue()) {
                $entregues++;
            }
            if ($n->foiAberta()) {
                $abertas++;
            }

            // A MESMA regra que o filtro de prazo do Controle usa (null =
            // encerrada, que nao entra em bucket nenhum).
            $situacao = $n->situacaoDePrazo($limiarEmBreve);
            if ($situacao !== null) {
                $prazos[$situacao]++;
            }
        }

        $ativas = $todas->filter(fn ($n) => !$n->estaEncerrada());

        $porResponsavel = $ativas
            ->groupBy(fn ($n) => $n->responsavel_id ?? 0)
            ->map(function ($grupo) {
                $primeiro = $grupo->first();
                return [
                    'responsavel_id' => $primeiro->responsavel_id,
                    'nome' => $primeiro->responsavel?->name ?? 'Sem responsável',
                    'total' => $grupo->count(),
                    'pendentes' => $grupo->whereNotIn('status_cumprimento', [
                        NotificacaoExtrajudicial::STATUS_CUMPRIMENTO_INTEGRAL,
                    ])->count(),
                ];
            })
            ->sortByDesc('total')
            ->values();

        $acoesNecessarias = $todas
            ->map(fn ($n) => ['n' => $n, 'acao' => $this->proximaAcao($n)])
            ->filter(fn ($item) => $item['acao'] !== null)
            ->sortBy(fn ($item) => $item['n']->data_limite ?? '9999-12-31')
            ->take(10)
            ->map(fn ($item) => [
                'id' => $item['n']->id,
                'referencia' => $item['n']->referencia,
                'destinatario_nome' => $item['n']->destinatario_nome,
                'data_limite' => $item['n']->data_limite?->toDateString(),
                'status_cumprimento' => $item['n']->status_cumprimento,
                'status_retorno' => $item['n']->status_retorno,
                'resultado' => $item['n']->resultado,
                'proxima_acao' => $item['acao'],
            ])
            ->values();

        return response()->json([
            'total' => $todas->count(),
            'ativas' => $ativas->count(),
            'encerradas' => $todas->count() - $ativas->count(),
            'entregues' => $entregues,
            'abertas' => $abertas,
            'retornos' => $todas->where('status_retorno', NotificacaoExtrajudicial::STATUS_RETORNO_RECEBIDO)->count(),
            'aguardando_retorno' => $ativas->where('status_retorno', '!=', NotificacaoExtrajudicial::STATUS_RETORNO_RECEBIDO)->count(),
            'por_status_tecnico' => $todas->groupBy('status_tecnico')->map->count(),
            'por_status_cumprimento' => $todas->groupBy('status_cumprimento')->map->count(),
            'por_status_retorno' => $todas->groupBy('status_retorno')->map->count(),
            'por_resultado' => $todas->groupBy('resultado')->map->count(),
            'prazos' => $prazos,
            'limiar_vencendo_em_dias' => $limiarEmBreve,
            // A JANELA do "vencendo em breve" (inclusiva: hoje conta), que é
            // o que o filtro `prazo=vencendo_em_breve` do Controle devolve.
            // `prazos` continua com os baldes EXCLUSIVOS, que são o donut e
            // precisam somar o total exatamente uma vez -- por isso a janela
            // é a união de dois deles, e não uma sexta contagem à parte.
            'vencendo_em_breve_total' => $prazos['vencendo_hoje'] + $prazos['vencendo_em_breve'],
            'por_responsavel' => $porResponsavel,
            'por_tipo' => $todas->groupBy('tipo')->map->count()->sortDesc()->take(8),
            'tipos_disponiveis' => $todas->pluck('tipo')->unique()->sort()->values(),
            'acoes_necessarias' => $acoesNecessarias,
        ]);
    }

    /**
     * Sugestão de próxima ação humana -- nunca automática, porque retorno e
     * cumprimento não têm como ser inferidos da GreenSign (ver comentário no
     * model). Usada tanto no Dashboard ("Ações necessárias") quanto nos
     * Detalhes ("Próxima ação"). Retorna null quando não há nada pendente
     * (encerrada, ou retorno recebido + cumprimento integral).
     */
    private function proximaAcao(NotificacaoExtrajudicial $n): ?array
    {
        if ($n->estaEncerrada()) {
            return null;
        }

        if ($n->status_tecnico === NotificacaoExtrajudicial::STATUS_TECNICO_COM_ERRO) {
            return [
                'tipo' => 'reenviar',
                'texto_curto' => 'Reenviar notificação',
                'texto_longo' => 'O envio anterior falhou -- reenvie a notificação para o destinatário.',
                'botao' => 'Reenviar',
            ];
        }

        if ($n->status_retorno !== NotificacaoExtrajudicial::STATUS_RETORNO_RECEBIDO) {
            return [
                'tipo' => 'retorno',
                'texto_curto' => 'Cobrar retorno',
                'texto_longo' => 'Coletar o retorno do destinatário sobre esta notificação.',
                'botao' => 'Registrar retorno',
            ];
        }

        return match ($n->status_cumprimento) {
            NotificacaoExtrajudicial::STATUS_CUMPRIMENTO_NAO_CUMPRIDA => [
                'tipo' => 'cumprimento',
                'texto_curto' => 'Avaliar medida',
                'texto_longo' => 'A providência não foi cumprida -- avalie a medida cabível.',
                'botao' => 'Registrar cumprimento',
            ],
            NotificacaoExtrajudicial::STATUS_CUMPRIMENTO_PARCIAL => [
                'tipo' => 'cumprimento',
                'texto_curto' => 'Ver documentos',
                'texto_longo' => 'Cumprimento parcial -- verifique os documentos e evidências enviadas.',
                'botao' => 'Registrar cumprimento',
            ],
            NotificacaoExtrajudicial::STATUS_CUMPRIMENTO_PENDENTE => [
                'tipo' => 'cumprimento',
                'texto_curto' => 'Avaliar cumprimento',
                'texto_longo' => 'Avaliar o cumprimento da providência exigida.',
                'botao' => 'Registrar cumprimento',
            ],
            default => null,
        };
    }

    /**
     * Tela "Controle de Notificações" -- lista operacional com busca, filtros,
     * ordenação e paginação. entregue_em/visualizado_em não estão nesta
     * tabela (vivem no destinatario dentro do JSON do envio GreenSign
     * vinculado) -- carrega o envio junto e cruza pelo e-mail.
     */
    public function index(Request $request): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'notificacoes_extrajudiciais.visualizar')) {
            return $erro;
        }

        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        if ($resp = $this->exigeModuloGreenSign($empresaId)) {
            return $resp;
        }

        $perPage = max(1, (int) $request->query('per_page', 20));
        $page = max(1, (int) $request->query('page', 1));

        $linhas = $this->linhasDoControle($request, $empresaId);

        return response()->json([
            'notificacoes' => $linhas->forPage($page, $perPage)->values(),
            'total' => $linhas->count(),
            'per_page' => $perPage,
            'page' => $page,
        ]);
    }

    /**
     * A lista do Controle -- filtrada e ordenada, SEM paginação. Fonte única
     * do `index` (que só recorta a página pedida) e do `exportarPdf` (que
     * leva a lista inteira até o teto): filtro que existisse só num dos dois
     * faria o relatório discordar da tela que o gerou.
     *
     * Ordenação por whitelist: `ordenar` fora dela é IGNORADO (cai no
     * default), nunca erro -- é URL montada à mão, link antigo e cabeçalho
     * renomeado, não ataque; devolver 422 só esconderia a lista de quem
     * ainda pode vê-la. E `direcao` só entende asc/desc.
     *
     * @return \Illuminate\Support\Collection<int, array<string, mixed>>
     */
    private function linhasDoControle(Request $request, int $empresaId): Collection
    {
        $query = NotificacaoExtrajudicial::where('empresa_id', $empresaId)
            ->with(['documento:id,titulo', 'responsavel:id,name', 'arDigitalEnvio', 'tags:id,nome,cor']);

        if ($request->filled('busca')) {
            $busca = trim((string) $request->query('busca'));
            $query->where(function ($q) use ($busca) {
                $q->where('referencia', 'like', "%{$busca}%")
                    ->orWhere('destinatario_nome', 'like', "%{$busca}%")
                    ->orWhere('destinatario_email', 'like', "%{$busca}%")
                    ->orWhere('tipo', 'like', "%{$busca}%")
                    ->orWhereHas('documento', fn ($d) => $d->where('titulo', 'like', "%{$busca}%"))
                    // O assunto do e-mail: o placeholder da busca já o
                    // prometia, e ele mora no envio GreenSign vinculado.
                    ->orWhereHas('arDigitalEnvio', fn ($e) => $e->where('assunto', 'like', "%{$busca}%"));
            });
        }
        if ($request->filled('status_tecnico')) {
            $query->where('status_tecnico', $request->query('status_tecnico'));
        }
        if ($request->filled('tipo')) {
            $query->where('tipo', $request->query('tipo'));
        }
        // O filtro cru de cumprimento saiu da UI (o `resultado` o substituiu),
        // mas continua aceito: quem tem link ou relatorio salvo com o
        // parametro antigo nao pode receber a lista inteira de volta.
        if ($request->filled('status_cumprimento')) {
            $query->where('status_cumprimento', $request->query('status_cumprimento'));
        }
        if ($request->filled('responsavel_id')) {
            $query->where('responsavel_id', $request->query('responsavel_id'));
        }
        if ($request->filled('periodo')) {
            $periodoDias = (int) $request->query('periodo');
            if ($periodoDias > 0) {
                $query->where('created_at', '>=', now()->subDays($periodoDias));
            }
        }
        // `sem_retorno`: ativa e sem retorno registrado -- o recorte que o
        // card "Aguardando" do Dashboard conta.
        //
        // O nome diz o recorte de propósito. Chamá-lo `aguardando_retorno`
        // deixava dois filtros de nome quase igual e sentido diferente:
        // `resultado=aguardando_retorno` é o derivado da tabela 6.3, que
        // exige TAMBÉM cumprimento pendente (e não olha o encerramento).
        // Duas colunas de verdade, então este vai em SQL mesmo.
        if ($request->boolean('sem_retorno')) {
            $query->whereNull('encerrada_em')
                ->where('status_retorno', '!=', NotificacaoExtrajudicial::STATUS_RETORNO_RECEBIDO);
        }

        // Ajustes 09/26 (prioridade especial -- tags): filtro NO SERVIDOR,
        // via whereHas, ANTES do `->get()` -- os outros dois filtros
        // "derivados" desta funcao (resultado/entrega/prazo) so recortam a
        // colecao DEPOIS de carregada porque sao valores calculados sem
        // coluna; tag_ids nao tem esse problema (e uma coluna de verdade via
        // pivot), entao vai em SQL como os filtros comuns acima.
        if ($request->filled('tag_ids')) {
            $tagIds = array_filter((array) $request->query('tag_ids'), fn ($v) => $v !== null && $v !== '');
            if (!empty($tagIds)) {
                $query->whereHas('tags', fn ($q) => $q->whereIn('tags.id', $tagIds));
            }
        }

        $ordenar = $this->parametroTexto($request, 'ordenar');
        $coluna = in_array($ordenar, self::ORDENACAO_PERMITIDA, true) ? $ordenar : 'created_at';
        $direcao = strtolower($this->parametroTexto($request, 'direcao')) === 'asc' ? 'asc' : 'desc';

        // `id` como desempate: sem ele duas linhas do mesmo segundo (ou com o
        // mesmo prazo) trocam de lugar entre uma página e outra, e a linha
        // some da paginação.
        $todas = $query->orderBy($coluna, $direcao)->orderBy('id', $direcao)->get();

        // Os dois filtros DERIVADOS (não são colunas) recortam a coleção já
        // carregada, cada um pelo mesmo código que produz o derivado: o
        // accessor `resultado` e `situacaoDePrazo`. Traduzi-los para `where`
        // duplicaria a regra -- uma no accessor, outra no SQL -- e as duas
        // divergiriam no primeiro ajuste da tabela 6.3.
        if ($request->filled('resultado')) {
            // Valor fora do vocabulário não casa com nada e devolve zero
            // linha, em vez de ser ignorado e trazer a lista inteira de volta.
            $resultadoFiltro = $this->parametroTexto($request, 'resultado');
            $todas = $todas->filter(fn (NotificacaoExtrajudicial $n) => $n->resultado === $resultadoFiltro);
        }

        // `entrega`: o recorte CUMULATIVO que os cards "Entregues" e
        // "Abertas" do Dashboard contam -- "a entrega aconteceu", nao "parou
        // em entregue". Derivado como os outros dois, e pela mesma razao:
        // traduzi-lo para SQL duplicaria a regra que `foiEntregue`/`foiAberta`
        // ja definem, e o card voltaria a discordar da lista.
        //
        // NAO substitui `status_tecnico=entregue`, que continua sendo o estado
        // ATUAL e ainda serve ao filtro da UI e aos links antigos.
        $entregaFiltro = $this->parametroTexto($request, 'entrega');
        if (in_array($entregaFiltro, NotificacaoExtrajudicial::SITUACOES_DE_ENTREGA, true)) {
            $todas = $todas->filter(fn (NotificacaoExtrajudicial $n) => $n->temSituacaoDeEntrega($entregaFiltro));
        }
        // Fora do vocabulario e ignorado (traz tudo), igual ao `prazo`.

        $prazoFiltro = $this->parametroTexto($request, 'prazo');
        if (in_array($prazoFiltro, NotificacaoExtrajudicial::SITUACOES_DE_PRAZO, true)) {
            // A janela do "vencendo em breve" é a limiar configurada da
            // empresa -- a mesma do Dashboard e do sino, nunca um 5 fixo.
            $limiar = $this->limiarVencendoEmBreve($empresaId);
            // "Vencendo em breve" é a JANELA (inclusiva: hoje e o último dia
            // contam), não o balde exclusivo do donut -- quem clica em
            // "vencendo" quer ver primeiro o que vence hoje. `vencendo_hoje`
            // continua existindo como o recorte mais estreito.
            $todas = $prazoFiltro === NotificacaoExtrajudicial::PRAZO_VENCENDO_EM_BREVE
                ? $todas->filter(fn (NotificacaoExtrajudicial $n) => $n->venceEmBreve($limiar))
                : $todas->filter(fn (NotificacaoExtrajudicial $n) => $n->situacaoDePrazo($limiar) === $prazoFiltro);
        }
        // `prazo` fora do vocabulário é ignorado (traz tudo) e não erro: veio
        // assim antes desta tarefa e é o que os links salvos esperam.

        return $todas->values()->map(function (NotificacaoExtrajudicial $n) {
            $destinatarioEnvio = $n->destinatarioNoEnvio();

            return [
                'id' => $n->id,
                'referencia' => $n->referencia,
                'tipo' => $n->tipo,
                'documento_id' => $n->documento_id,
                'documento_titulo' => $n->documento?->titulo,
                'destinatario_nome' => $n->destinatario_nome,
                'destinatario_email' => $n->destinatario_email,
                'enviado_em' => $n->arDigitalEnvio?->enviado_em?->toIso8601String() ?? $n->created_at->toIso8601String(),
                'entregue_em' => $destinatarioEnvio['entregue_em'] ?? null,
                'visualizado_em' => $destinatarioEnvio['visualizado_em'] ?? null,
                'data_limite' => $n->data_limite?->toDateString(),
                'status_tecnico' => $n->status_tecnico,
                'status_retorno' => $n->status_retorno,
                'status_cumprimento' => $n->status_cumprimento,
                'resultado' => $n->resultado,
                'retorno_no_prazo' => $n->retorno_no_prazo,
                'responsavel' => $n->responsavel ? ['id' => $n->responsavel->id, 'name' => $n->responsavel->name] : null,
                // Do model, nao recalculado aqui: "prazo vencido" ja era uma
                // regra da casa (e encerrada nao tem prazo vencendo).
                'prazo_esgotado' => $n->estaComPrazoVencido(),
                'encerrada' => $n->estaEncerrada(),
                'tags' => $n->tags->map(fn ($tag) => ['id' => $tag->id, 'nome' => $tag->nome, 'cor' => $tag->cor])->values(),
            ];
        });
    }

    /**
     * Um parâmetro de query como texto simples. `?ordenar[]=x` chega como
     * array; sem esta porta o cast direto vira "Array to string conversion"
     * no meio da listagem. Valor não-texto some, e o filtro cai no default.
     */
    private function parametroTexto(Request $request, string $chave): string
    {
        $valor = $request->query($chave);

        return is_string($valor) ? trim($valor) : '';
    }

    /**
     * A janela do "vencendo em breve" desta empresa -- uma leitura só da
     * configuração de alertas, compartilhada pelo Dashboard, pelo filtro do
     * Controle e (na origem) pelo sino.
     */
    private function limiarVencendoEmBreve(int $empresaId): int
    {
        return NotificacaoExtrajudicialAvisoService::limiarMaximoDaEmpresa(Empresa::find($empresaId));
    }

    /**
     * Exportação da listagem filtrada, nos MESMOS filtros do `index` e sem
     * paginação (teto de EXPORTACAO_LIMITE_LINHAS).
     *
     * Dois formatos, uma fonte só: `formato=json` devolve as linhas já com os
     * rótulos das colunas para o front montar o XLSX com a lib `xlsx` (o
     * padrão do "Exportar Gestão" de ArquivosPage); sem ele, o mesmo material
     * vai para o dompdf. As colunas são definidas UMA vez
     * (COLUNAS_EXPORTACAO) -- Excel e PDF não podem discordar.
     */
    public function exportarPdf(Request $request): JsonResponse|\Illuminate\Http\Response
    {
        if ($erro = $this->negarSemPermissao($request, 'notificacoes_extrajudiciais.visualizar')) {
            return $erro;
        }

        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        if ($resp = $this->exigeModuloGreenSign($empresaId)) {
            return $resp;
        }

        $todas = $this->linhasDoControle($request, $empresaId);
        $total = $todas->count();
        $linhas = $todas->take(self::EXPORTACAO_LIMITE_LINHAS)
            ->map(fn (array $l) => $this->linhaDaExportacao($l))
            ->values();

        $dados = [
            'empresa' => Empresa::find($empresaId)?->razao_social,
            'gerado_em' => now()->format('d/m/Y H:i'),
            'filtros' => $this->filtrosAplicados($request, $empresaId),
            'colunas' => self::COLUNAS_EXPORTACAO,
            'linhas' => $linhas,
            'total' => $total,
            'limite' => self::EXPORTACAO_LIMITE_LINHAS,
            'truncado' => $total > self::EXPORTACAO_LIMITE_LINHAS,
        ];

        if ($request->query('formato') === 'json') {
            return response()->json($dados);
        }

        // O PDF é lido por gente (padrão do relatório de certidões): além das
        // colunas da exportação, a view recebe as linhas cruas (para os selos)
        // e o resumo do recorte inteiro -- não só das linhas que couberam.
        $limiar = $this->limiarVencendoEmBreve($empresaId);
        $hoje = now()->startOfDay();
        $ativas = $todas->reject(fn (array $l) => $l['encerrada']);
        $vencendo = $ativas->filter(function (array $l) use ($hoje, $limiar) {
            if (!$l['data_limite'] || $l['prazo_esgotado']) {
                return false;
            }
            $dias = $hoje->diffInDays(\Carbon\Carbon::parse($l['data_limite'])->startOfDay(), false);
            return $dias >= 0 && $dias <= $limiar;
        });

        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('pdf.notificacoes-extrajudiciais', $dados + [
            'empresaEmissora' => Empresa::find($empresaId),
            'itens' => $todas->take(self::EXPORTACAO_LIMITE_LINHAS)->values(),
            'limiar' => $limiar,
            'rotuloResultado' => self::ROTULO_RESULTADO,
            'rotuloStatusTecnico' => self::ROTULO_STATUS_TECNICO,
            'resumo' => [
                'total' => $total,
                'aguardando_retorno' => $ativas->where('status_retorno', '!=', NotificacaoExtrajudicial::STATUS_RETORNO_RECEBIDO)->count(),
                'vencendo' => $vencendo->count(),
                'esgotado' => $ativas->where('prazo_esgotado', true)->count(),
                'cumpridas' => $todas->where('resultado', 'cumprida')->count(),
            ],
            'esgotadas' => $ativas->where('prazo_esgotado', true)->sortBy('data_limite')->values(),
            'vencendoLista' => $vencendo->sortBy('data_limite')->values(),
        ])->setPaper('a4', 'landscape');

        $pdf->render();
        $canvas = $pdf->getCanvas();
        $fonte = $pdf->getDomPDF()->getFontMetrics()->getFont('Helvetica');
        $cor = [0.61, 0.64, 0.69]; // #9ca3af
        $y = $canvas->get_height() - 24;
        $canvas->page_text(38, $y, 'Emitido em ' . $dados['gerado_em'], $fonte, 8, $cor);
        $canvas->page_text($canvas->get_width() - 130, $y, 'Página {PAGE_NUM} de {PAGE_COUNT}', $fonte, 8, $cor);

        return response($pdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="notificacoes-extrajudiciais-' . now()->format('Y-m-d') . '.pdf"',
        ]);
    }

    /**
     * Uma linha do Controle traduzida para a linha da exportação -- rótulos em
     * português e datas em pt-BR, porque o destino é uma reunião, não uma API.
     *
     * @param  array<string, mixed>  $l
     * @return array<string, string>
     */
    private function linhaDaExportacao(array $l): array
    {
        $data = fn (?string $iso) => $iso ? \Carbon\Carbon::parse($iso)->format('d/m/Y') : '';

        return [
            'Referência' => (string) $l['referencia'],
            'Destinatário' => (string) $l['destinatario_nome'],
            'E-mail' => (string) $l['destinatario_email'],
            'Tipo' => (string) $l['tipo'],
            'Documento' => (string) ($l['documento_titulo'] ?? ''),
            'Envio' => $data($l['enviado_em']),
            'Entrega' => $data($l['entregue_em']),
            'Abertura' => $data($l['visualizado_em']),
            'Prazo' => $l['encerrada']
                ? 'Encerrada'
                : ($l['data_limite'] ? $data($l['data_limite']) . ($l['prazo_esgotado'] ? ' (esgotado)' : '') : 'Não iniciado'),
            'Status' => self::ROTULO_STATUS_TECNICO[$l['status_tecnico']] ?? (string) $l['status_tecnico'],
            'Retorno' => (self::ROTULO_STATUS_RETORNO[$l['status_retorno']] ?? (string) $l['status_retorno'])
                . ($l['retorno_no_prazo'] === null ? '' : ($l['retorno_no_prazo'] ? ' (no prazo)' : ' (fora do prazo)')),
            'Resultado' => self::ROTULO_RESULTADO[$l['resultado']] ?? (string) $l['resultado'],
            'Responsável' => $l['responsavel']['name'] ?? 'Sem responsável',
        ];
    }

    /**
     * Os filtros da requisição em texto, para o cabeçalho do relatório: quem
     * recebe o PDF por e-mail precisa saber que recorte está lendo.
     *
     * @return array<int, string>
     */
    private function filtrosAplicados(Request $request, int $empresaId): array
    {
        $rotulos = [
            'busca' => 'Busca',
            'status_tecnico' => 'Status',
            'tipo' => 'Tipo',
            'resultado' => 'Resultado',
            'status_cumprimento' => 'Cumprimento',
            'prazo' => 'Prazo',
            'responsavel_id' => 'Responsável',
            'periodo' => 'Período (dias)',
        ];

        // O cabeçalho é lido por gente: o valor sai traduzido quando existe
        // tradução (`vencendo_em_breve` não diz nada numa reunião).
        $traduzir = fn (string $parametro, string $valor) => match ($parametro) {
            'status_tecnico' => self::ROTULO_STATUS_TECNICO[$valor] ?? $valor,
            'resultado' => self::ROTULO_RESULTADO[$valor] ?? $valor,
            'prazo' => self::ROTULO_PRAZO[$valor] ?? $valor,
            // Só um usuário DESTA empresa vira nome: sem o recorte, o
            // cabeçalho do relatório viraria um consultor de nomes por id.
            'responsavel_id' => User::whereKey($valor)
                ->whereHas('empresas', fn ($q) => $q->where('empresas.id', $empresaId))
                ->value('name') ?? $valor,
            default => $valor,
        };

        $aplicados = [];
        foreach ($rotulos as $parametro => $rotulo) {
            $valor = $this->parametroTexto($request, $parametro);
            if ($valor !== '') {
                $aplicados[] = $rotulo . ': ' . $traduzir($parametro, $valor);
            }
        }
        if ($request->boolean('sem_retorno')) {
            $aplicados[] = 'Sem retorno registrado';
        }

        return $aplicados;
    }

    /**
     * Download em lote: um ZIP com uma pasta por notificação, contendo o PDF
     * do documento notificado e o laudo GreenSign quando houver.
     *
     * Id de outra empresa na lista é ignorado EM SILÊNCIO -- o `where` de
     * empresa é o que impede o vazamento, e devolver erro nesse caso
     * transformaria um id velho colado na lista em falha do download inteiro
     * (e ainda confirmaria, pela mensagem, que o id existe em outra empresa).
     */
    public function downloadLote(Request $request): JsonResponse|BinaryFileResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'notificacoes_extrajudiciais.visualizar')) {
            return $erro;
        }

        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        if ($resp = $this->exigeModuloGreenSign($empresaId)) {
            return $resp;
        }

        $validado = $request->validate([
            'ids' => 'required|array|min:1|max:' . self::DOWNLOAD_LOTE_LIMITE,
            'ids.*' => 'integer',
        ]);

        $notificacoes = NotificacaoExtrajudicial::where('empresa_id', $empresaId)
            ->whereIn('id', $validado['ids'])
            ->with(['documento', 'arDigitalEnvio'])
            ->get();

        if ($notificacoes->isEmpty()) {
            return response()->json(['message' => 'Nenhuma notificação encontrada para download.'], 404);
        }

        $diretorio = storage_path('app/temp');
        if (!is_dir($diretorio)) {
            mkdir($diretorio, 0755, true);
        }
        $caminhoZip = $diretorio . '/notificacoes-' . $empresaId . '-' . now()->format('Ymd_His') . '-' . uniqid() . '.zip';

        $zip = new \ZipArchive();
        if ($zip->open($caminhoZip, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            return response()->json(['message' => 'Erro ao criar o arquivo ZIP.'], 500);
        }

        $pdfService = new \App\Services\DocumentoPdfService();
        // Os laudos saem TODOS de uma vez, antes do laço: são buscas de rede
        // (a GreenSign devolve URL, não arquivo) e, em série, 50 delas com o
        // timeout de cada uma dariam mais de um quarto de hora no pior caso --
        // o ZIP morreria no limite de execução antes de existir.
        $laudos = $this->baixarLaudosEmParalelo($notificacoes);

        foreach ($notificacoes as $n) {
            $pasta = preg_replace('/[^A-Za-z0-9_\-\.]/', '_', (string) $n->referencia) ?: ('notificacao-' . $n->id);

            if ($n->documento) {
                // O wrapper da casa: resolve PDF puro, DOCX e modelo HTML --
                // reimplementar a conversão aqui é o que a T7 não faz.
                $bytes = $pdfService->obterPdfBytes($n->documento);
                if ($bytes) {
                    $zip->addFromString("{$pasta}/documento.pdf", $bytes);
                } else {
                    Log::warning('Download em lote: documento sem PDF disponível', [
                        'notificacao' => $n->id,
                        'documento' => $n->documento->id,
                    ]);
                }
            }

            if (isset($laudos[$n->id])) {
                $zip->addFromString("{$pasta}/laudo.pdf", $laudos[$n->id]);
            }
        }

        $arquivos = $zip->numFiles;
        $zip->close();

        if ($arquivos === 0) {
            @unlink($caminhoZip);

            return response()->json([
                'message' => 'Nenhum arquivo disponível para as notificações selecionadas.',
            ], 422);
        }

        return response()->download($caminhoZip, 'notificacoes-' . now()->format('Y-m-d') . '.zip')
            ->deleteFileAfterSend(true);
    }

    /**
     * Os bytes dos laudos GreenSign do lote, indexados pelo id da
     * notificação -- todos buscados NUMA rodada só.
     *
     * O laudo não mora aqui: a GreenSign devolve uma URL no JSON do envio.
     * Em série, um lote cheio multiplicaria o timeout por 50 e estouraria o
     * tempo de execução antes de o ZIP existir; `Http::pool` deixa o pior
     * caso na ordem de um timeout só. Laudo que não vem é ausência normal
     * (a GreenSign publica depois) e nunca derruba o ZIP.
     *
     * @param  \Illuminate\Support\Collection<int, NotificacaoExtrajudicial>  $notificacoes
     * @return array<int, string>
     */
    private function baixarLaudosEmParalelo(Collection $notificacoes): array
    {
        $urls = [];
        foreach ($notificacoes as $n) {
            $destinatario = $n->destinatarioNoEnvio();
            $url = $destinatario['laudo_url'] ?? null;
            if (is_string($url) && $url !== '') {
                $urls[$n->id] = $url;
            }
        }

        if ($urls === []) {
            return [];
        }

        try {
            // Chave textual: `$pool->as()` com id numérico voltaria como
            // índice de array e se confundiria com a ordem das respostas.
            $respostas = Http::pool(function (\Illuminate\Http\Client\Pool $pool) use ($urls) {
                return collect($urls)
                    ->map(fn (string $url, int $id) => $pool->as("laudo-{$id}")->timeout(20)->get($url))
                    ->all();
            });
        } catch (\Throwable $e) {
            Log::warning('Download em lote: falha ao buscar os laudos GreenSign', ['error' => $e->getMessage()]);

            return [];
        }

        $laudos = [];
        foreach ($urls as $id => $url) {
            $resposta = $respostas["laudo-{$id}"] ?? null;

            if ($resposta instanceof \Illuminate\Http\Client\Response) {
                if ($resposta->successful() && $resposta->body() !== '') {
                    $laudos[$id] = $resposta->body();
                }
                continue;
            }

            if ($resposta instanceof \Throwable) {
                Log::warning('Download em lote: falha ao baixar laudo GreenSign', [
                    'notificacao' => $id,
                    'error' => $resposta->getMessage(),
                ]);
            }
        }

        return $laudos;
    }

    /**
     * Tela "Detalhes da Notificação" -- registro completo + linha do tempo
     * (eventos append-only) + equipe + o que o envio GreenSign vinculado
     * sabe sobre este destinatário específico (entrega/abertura/laudo).
     */
    public function show(Request $request, int $notificacao): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'notificacoes_extrajudiciais.visualizar')) {
            return $erro;
        }

        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        if ($resp = $this->exigeModuloGreenSign($empresaId)) {
            return $resp;
        }

        $n = NotificacaoExtrajudicial::where('empresa_id', $empresaId)
            ->with([
                'documento:id,titulo,tipo_arquivo',
                'parte:id,tipo,nome_fantasia,razao_social,documento',
                'responsavel:id,name,email',
                'equipe:id,name,email',
                'arDigitalEnvio',
                'eventos.user:id,name',
                'anexos.uploadedBy:id,name',
                'tags:id,nome,cor',
            ])
            ->find($notificacao);

        if (!$n) {
            return response()->json(['message' => 'Notificação não encontrada'], 404);
        }

        $destinatarioEnvio = $n->destinatarioNoEnvio();

        return response()->json([
            'id' => $n->id,
            'referencia' => $n->referencia,
            'tipo' => $n->tipo,
            'documento' => $n->documento ? ['id' => $n->documento->id, 'titulo' => $n->documento->titulo, 'tipo_arquivo' => $n->documento->tipo_arquivo] : null,
            'ar_digital_envio_id' => $n->ar_digital_envio_id,
            'parte' => $n->parte,
            'destinatario_nome' => $n->destinatario_nome,
            'destinatario_email' => $n->destinatario_email,
            'responsavel' => $n->responsavel,
            'equipe' => $n->equipe,
            'providencia_exigida' => $n->providencia_exigida,
            'prazo_regra' => $n->prazo_regra,
            'prazo_dias' => $n->prazo_dias,
            'prazo_data_fixa' => $n->prazo_data_fixa?->toDateString(),
            'data_limite' => $n->data_limite?->toDateString(),
            // O MESMO limiar que o Dashboard e o filtro do Controle recebem:
            // o badge de prazo desta tela pinta por ele, e nao por um numero
            // proprio.
            'limiar_vencendo_em_dias' => $this->limiarVencendoEmBreve($empresaId),
            'status_tecnico' => $n->status_tecnico,
            'status_tecnico_atualizado_em' => $n->status_tecnico_atualizado_em?->toIso8601String(),
            'status_retorno' => $n->status_retorno,
            'retorno_observacao' => $n->retorno_observacao,
            'retorno_registrado_em' => $n->retorno_registrado_em?->toIso8601String(),
            'status_cumprimento' => $n->status_cumprimento,
            'cumprimento_descricao' => $n->cumprimento_descricao,
            'cumprimento_registrado_em' => $n->cumprimento_registrado_em?->toIso8601String(),
            // Derivados (L6): a leitura consolidada dos dois status crus
            // acima, para a tela não ter de cruzá-los na cabeça do usuário.
            'resultado' => $n->resultado,
            'retorno_no_prazo' => $n->retorno_no_prazo,
            'encerrada_em' => $n->encerrada_em?->toIso8601String(),
            'observacoes' => $n->observacoes,
            'envio' => $n->arDigitalEnvio ? [
                'assunto' => $n->arDigitalEnvio->assunto,
                'corpo' => $n->arDigitalEnvio->corpo,
                'enviado_em' => $n->arDigitalEnvio->enviado_em?->toIso8601String(),
                'entregue_em' => $destinatarioEnvio['entregue_em'] ?? null,
                'visualizado_em' => $destinatarioEnvio['visualizado_em'] ?? null,
                'laudo_url' => $destinatarioEnvio['laudo_url'] ?? null,
                'erro' => $destinatarioEnvio['erro'] ?? null,
            ] : null,
            'anexos' => $n->anexos->map(fn ($a) => $this->resumoDoAnexo($a))->values(),
            'tags' => $n->tags->map(fn ($tag) => ['id' => $tag->id, 'nome' => $tag->nome, 'cor' => $tag->cor])->values(),
            'proxima_acao' => $this->proximaAcao($n),
            'eventos' => $n->eventos->map(fn ($e) => [
                'id' => $e->id,
                'tipo_evento' => $e->tipo_evento,
                'descricao' => $e->descricao,
                'user' => $e->user ? ['id' => $e->user->id, 'name' => $e->user->name] : null,
                'created_at' => $e->created_at->toIso8601String(),
            ]),
        ]);
    }

    /**
     * status_retorno é sempre manual -- a GreenSign não informa se o
     * destinatário respondeu, só se recebeu/abriu o e-mail.
     */
    public function registrarRetorno(Request $request, int $notificacao): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'notificacoes_extrajudiciais.editar')) {
            return $erro;
        }

        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        if ($resp = $this->exigeModuloGreenSign($empresaId)) {
            return $resp;
        }

        $n = NotificacaoExtrajudicial::where('empresa_id', $empresaId)->find($notificacao);
        if (!$n) {
            return response()->json(['message' => 'Notificação não encontrada'], 404);
        }
        if ($n->estaEncerrada()) {
            return response()->json(['message' => 'Notificação encerrada, não é possível alterar o retorno.'], 422);
        }

        $validated = $request->validate([
            'status_retorno' => 'required|in:nao_recebido,recebido',
            'retorno_observacao' => 'nullable|string',
        ]);

        $antes = ['status_retorno' => $n->status_retorno, 'retorno_observacao' => $n->retorno_observacao];

        $n->update([
            'status_retorno' => $validated['status_retorno'],
            'retorno_observacao' => $validated['retorno_observacao'] ?? null,
            'retorno_registrado_em' => now(),
            'retorno_registrado_por_id' => $request->user()?->id,
        ]);

        $n->registrarEvento(
            NotificacaoExtrajudicialEvento::EVENTO_RETORNO_REGISTRADO,
            $request->user(),
            'Retorno registrado manualmente: ' . $validated['status_retorno'] . '.',
            $antes,
            ['status_retorno' => $validated['status_retorno'], 'retorno_observacao' => $validated['retorno_observacao'] ?? null]
        );

        $recebido = $validated['status_retorno'] === NotificacaoExtrajudicial::STATUS_RETORNO_RECEBIDO;
        $destinatario = $n->destinatario_nome ?: ($n->destinatario_email ?: 'o destinatário');

        NotificacaoExtrajudicialAvisoService::avisar(
            $n,
            NotificacaoExtrajudicialAvisoService::TIPO_RETORNO,
            ($n->referencia ?: "#{$n->id}") . ' — ' . ($recebido ? 'retorno recebido' : 'retorno marcado como não recebido'),
            $recebido
                ? "O retorno de {$destinatario} foi registrado e aguarda análise."
                : "O retorno de {$destinatario} foi marcado como não recebido."
        );

        return response()->json(['sucesso' => true, 'status_retorno' => $n->status_retorno]);
    }

    /**
     * status_cumprimento é sempre manual -- a GreenSign não tem noção
     * nenhuma sobre a providência exigida na notificação.
     */
    public function registrarCumprimento(Request $request, int $notificacao): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'notificacoes_extrajudiciais.editar')) {
            return $erro;
        }

        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        if ($resp = $this->exigeModuloGreenSign($empresaId)) {
            return $resp;
        }

        $n = NotificacaoExtrajudicial::where('empresa_id', $empresaId)->find($notificacao);
        if (!$n) {
            return response()->json(['message' => 'Notificação não encontrada'], 404);
        }
        if ($n->estaEncerrada()) {
            return response()->json(['message' => 'Notificação encerrada, não é possível alterar o cumprimento.'], 422);
        }

        $validated = $request->validate([
            'status_cumprimento' => 'required|in:pendente,parcial,integral,nao_cumprida',
            'cumprimento_descricao' => 'nullable|string',
        ]);

        $antes = ['status_cumprimento' => $n->status_cumprimento, 'cumprimento_descricao' => $n->cumprimento_descricao];

        $n->update([
            'status_cumprimento' => $validated['status_cumprimento'],
            'cumprimento_descricao' => $validated['cumprimento_descricao'] ?? null,
            'cumprimento_registrado_em' => now(),
            'cumprimento_registrado_por_id' => $request->user()?->id,
        ]);

        $n->registrarEvento(
            NotificacaoExtrajudicialEvento::EVENTO_CUMPRIMENTO_REGISTRADO,
            $request->user(),
            'Cumprimento registrado manualmente: ' . $validated['status_cumprimento'] . '.',
            $antes,
            ['status_cumprimento' => $validated['status_cumprimento'], 'cumprimento_descricao' => $validated['cumprimento_descricao'] ?? null]
        );

        // Só o que exige providência vira aviso: cumprimento integral e
        // "pendente" (o estado inicial) não são notícia para ninguém.
        $exigeProvidencia = [
            NotificacaoExtrajudicial::STATUS_CUMPRIMENTO_PARCIAL,
            NotificacaoExtrajudicial::STATUS_CUMPRIMENTO_NAO_CUMPRIDA,
        ];

        if (in_array($validated['status_cumprimento'], $exigeProvidencia, true)) {
            $parcial = $validated['status_cumprimento'] === NotificacaoExtrajudicial::STATUS_CUMPRIMENTO_PARCIAL;
            $descricao = trim((string) ($validated['cumprimento_descricao'] ?? ''));

            NotificacaoExtrajudicialAvisoService::avisar(
                $n,
                NotificacaoExtrajudicialAvisoService::TIPO_CUMPRIMENTO,
                ($n->referencia ?: "#{$n->id}") . ' — ' . ($parcial ? 'cumprimento parcial' : 'providência não cumprida'),
                ($parcial
                    ? 'A providência exigida foi cumprida apenas em parte.'
                    : 'A providência exigida não foi cumprida.')
                    . ($descricao !== '' ? "\n\n{$descricao}" : '')
            );
        }

        return response()->json(['sucesso' => true, 'status_cumprimento' => $n->status_cumprimento]);
    }

    /**
     * Troca (ou remove) o responsavel depois da criacao.
     *
     * Ate aqui o responsavel so era escolhido no envio: quem saia de ferias
     * ou deixava o escritorio levava junto o dono da notificacao, e ela
     * ficava orfa -- ninguem era avisado e ninguem sabia de quem era a bola.
     *
     * Gate `.gerenciar` (redistribuir caso nao e trabalho de quem so registra
     * retorno), evento com o antes E o depois na trilha, e aviso SO para o
     * novo responsavel: a equipe inteira nao precisa saber que a bola trocou
     * de mao. Remover (`responsavel_id: null`) registra o evento e nao avisa
     * ninguem -- nao ha novo dono a quem cobrar.
     */
    public function atribuirResponsavel(Request $request, int $notificacao): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'notificacoes_extrajudiciais.gerenciar')) {
            return $erro;
        }

        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        if ($resp = $this->exigeModuloGreenSign($empresaId)) {
            return $resp;
        }

        $n = NotificacaoExtrajudicial::where('empresa_id', $empresaId)->find($notificacao);
        if (!$n) {
            return response()->json(['message' => 'Notificação não encontrada'], 404);
        }
        if ($n->estaEncerrada()) {
            return response()->json(['message' => 'Notificação encerrada, não é possível trocar o responsável.'], 422);
        }

        $validated = $request->validate([
            'responsavel_id' => 'nullable|integer|exists:users,id',
        ]);

        $anteriorId = $n->responsavel_id !== null ? (int) $n->responsavel_id : null;
        $novoId = isset($validated['responsavel_id']) ? (int) $validated['responsavel_id'] : null;

        $novo = null;
        if ($novoId !== null) {
            $novo = User::find($novoId);

            // Vinculo ativo, e nao so "usuario existe": responsavel de fora da
            // empresa nao enxerga a notificacao nem recebe o aviso -- seria
            // uma atribuicao que nasce morta.
            if (!$novo || !PermissaoService::vinculoAtivo($novo, $empresaId)) {
                throw ValidationException::withMessages([
                    'responsavel_id' => 'O responsável precisa ter vínculo ativo com esta empresa.',
                ]);
            }
        }

        // Mesma pessoa de novo: nao houve troca. A trilha nao registra
        // nao-evento, e o sino nao repete um recado que a pessoa ja tem.
        if ($anteriorId === $novoId) {
            return response()->json([
                'sucesso' => true,
                'responsavel' => $this->resumoDoResponsavel($novo),
            ]);
        }

        $n->update(['responsavel_id' => $novoId]);

        $n->registrarEvento(
            NotificacaoExtrajudicialEvento::EVENTO_RESPONSAVEL_ATRIBUIDO,
            $request->user(),
            $novo ? "Responsável definido: {$novo->name}." : 'Responsável removido.',
            ['responsavel_id' => $anteriorId],
            ['responsavel_id' => $novoId]
        );

        if ($novo) {
            $referencia = $n->referencia ?: "#{$n->id}";
            $destinatario = $n->destinatario_nome ?: ($n->destinatario_email ?: 'o destinatário');
            $providencia = $n->providencia_exigida
                ? "\nProvidência exigida: {$n->providencia_exigida}"
                : '';
            $prazo = $n->data_limite
                ? "\n\nPrazo para retorno: " . $n->data_limite->format('d/m/Y') . '.'
                : '';

            NotificacaoExtrajudicialAvisoService::avisar(
                $n,
                NotificacaoExtrajudicialAvisoService::TIPO_RESPONSAVEL,
                "{$referencia} — você é o responsável",
                "A notificação {$referencia}, enviada a {$destinatario}, está sob sua responsabilidade."
                    . $providencia . $prazo,
                apenasUserId: $novo->id
            );
        }

        return response()->json([
            'sucesso' => true,
            'responsavel' => $this->resumoDoResponsavel($novo),
        ]);
    }

    /**
     * O seletor de responsável: quem pode cuidar das notificações desta
     * empresa.
     *
     * Recurso próprio da tela, e não sub-rota da notificação -- por isso a
     * rota literal vem antes de `{notificacao}` no arquivo de rotas.
     *
     * Existe para NÃO fazer a tela ler `GET empresa/usuarios`: aquela rota
     * exige `usuarios.visualizar`, e quem tinha `.gerenciar` sem a permissão
     * do módulo de usuários via a lista vazia -- conseguia remover o
     * responsável e não conseguia atribuir. Permissão de um módulo não governa
     * outro. Espelha `GET societario/responsaveis`, mesmo formato.
     */
    public function responsaveis(Request $request): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'notificacoes_extrajudiciais.visualizar')) {
            return $erro;
        }

        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        if ($resp = $this->exigeModuloGreenSign($empresaId)) {
            return $resp;
        }

        $usuarios = NotificacaoExtrajudicialAvisoService::podemCuidarDasNotificacoes($empresaId);

        return response()->json(
            $usuarios
                ->sortBy(fn (User $user) => mb_strtolower((string) $user->name))
                ->map(fn (User $user) => [
                    'user_id' => $user->id,
                    'nome' => $user->name,
                    'email' => $user->email,
                ])
                ->values()
                ->all()
        );
    }

    /** @return array{id: int, name: string, email: string}|null */
    private function resumoDoResponsavel(?User $user): ?array
    {
        return $user ? ['id' => $user->id, 'name' => $user->name, 'email' => $user->email] : null;
    }

    /**
     * Reenvio = um novo envio GreenSign de verdade (não existe "reenviar" na
     * API deles) -- reaproveita assunto/corpo do envio anterior como default,
     * e passa a apontar ar_digital_envio_id pro envio novo.
     */
    public function reenviar(Request $request, int $notificacao): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'notificacoes_extrajudiciais.gerenciar')) {
            return $erro;
        }

        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        if ($resp = $this->exigeModuloGreenSign($empresaId)) {
            return $resp;
        }

        $n = NotificacaoExtrajudicial::with(['documento', 'arDigitalEnvio'])
            ->where('empresa_id', $empresaId)->find($notificacao);
        if (!$n) {
            return response()->json(['message' => 'Notificação não encontrada'], 404);
        }
        if ($n->estaEncerrada()) {
            return response()->json(['message' => 'Notificação encerrada, não é possível reenviar.'], 422);
        }
        if (!$n->documento) {
            return response()->json(['message' => 'Documento original não encontrado.'], 404);
        }

        // O destinatario e revalidado ANTES de chamar a GreenSign: registro
        // antigo (ou importado) com e-mail vazio/invalido ia para a API, que
        // respondia erro, e a trilha ganhava um `erro_envio` que ninguem sabia
        // interpretar. A mesma regra do `store`, so que agora sobre o dado
        // guardado -- e sem gastar a ida ate a GreenSign para descobrir.
        $email = trim((string) $n->destinatario_email);
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return response()->json([
                'message' => 'Destinatário sem e-mail válido: corrija o cadastro antes de reenviar.',
            ], 422);
        }

        $validated = $request->validate([
            'assunto' => 'nullable|string|max:500',
            'corpo' => 'nullable|string',
        ]);

        $service = GreenSignService::forEmpresa($empresaId);
        if (!$service) {
            return response()->json(['message' => 'GreenSign não configurada ou inativa.'], 400);
        }

        $resultadoEnvio = $service->enviarDocumentoPorEmail(
            $n->documento,
            [['nome' => $n->destinatario_nome, 'email' => $email]],
            [],
            [
                'assunto' => $validated['assunto'] ?? $n->arDigitalEnvio?->assunto,
                'corpo' => $validated['corpo'] ?? $n->arDigitalEnvio?->corpo,
            ]
        );

        $enviouComSucesso = $resultadoEnvio['sucesso'] ?? false;

        if ($enviouComSucesso) {
            $n->update([
                'ar_digital_envio_id' => $resultadoEnvio['envio_id'] ?? $n->ar_digital_envio_id,
                'status_tecnico' => NotificacaoExtrajudicial::STATUS_TECNICO_REENVIADA,
                'status_tecnico_atualizado_em' => now(),
            ]);
            $n->registrarEvento(
                NotificacaoExtrajudicialEvento::EVENTO_REENVIADA,
                $request->user(),
                'Reenviada via GreenSign para ' . $n->destinatario_email . '.'
            );
        } else {
            $n->registrarEvento(
                NotificacaoExtrajudicialEvento::EVENTO_ERRO,
                $request->user(),
                'Falha ao reenviar: ' . ($resultadoEnvio['mensagem'] ?? 'erro desconhecido')
            );
        }

        return response()->json([
            'sucesso' => $enviouComSucesso,
            'mensagem' => $enviouComSucesso
                ? 'Notificação reenviada com sucesso.'
                : ('Falha ao reenviar: ' . ($resultadoEnvio['mensagem'] ?? 'erro desconhecido')),
            'status_tecnico' => $n->status_tecnico,
        ], $enviouComSucesso ? 200 : 422);
    }

    /**
     * Delete de verdade -- diferente de `encerrar` (que preserva o histórico
     * de propósito). Remove a notificação e, por cascade no banco, seus
     * eventos e vínculos de equipe; os anexos são apagados manualmente aqui
     * (arquivo físico + linha) porque cascade de FK não sabe mexer em disco.
     * NÃO mexe no envio GreenSign (DocumentoArDigitalEnvio) nem no Documento
     * -- só a camada de acompanhamento interno criada por este módulo.
     */
    public function destroy(Request $request, int $notificacao): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'notificacoes_extrajudiciais.gerenciar')) {
            return $erro;
        }

        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        if ($resp = $this->exigeModuloGreenSign($empresaId)) {
            return $resp;
        }

        $n = NotificacaoExtrajudicial::where('empresa_id', $empresaId)->find($notificacao);
        if (!$n) {
            return response()->json(['message' => 'Notificação não encontrada'], 404);
        }

        $caminhos = $n->anexos()->pluck('caminho')->filter()->all();

        $n->delete();

        foreach ($caminhos as $caminho) {
            if (Storage::disk(self::ANEXO_DISCO)->exists($caminho)) {
                Storage::disk(self::ANEXO_DISCO)->delete($caminho);
            }
        }

        return response()->json(['sucesso' => true]);
    }

    /**
     * Encerramento é definitivo pra edição (retorno/cumprimento travam),
     * mas o histórico de eventos continua consultável -- nunca é um delete.
     */
    public function encerrar(Request $request, int $notificacao): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'notificacoes_extrajudiciais.gerenciar')) {
            return $erro;
        }

        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        if ($resp = $this->exigeModuloGreenSign($empresaId)) {
            return $resp;
        }

        $n = NotificacaoExtrajudicial::where('empresa_id', $empresaId)->find($notificacao);
        if (!$n) {
            return response()->json(['message' => 'Notificação não encontrada'], 404);
        }
        if ($n->estaEncerrada()) {
            return response()->json(['message' => 'Notificação já está encerrada.'], 422);
        }

        $validated = $request->validate([
            'motivo' => 'nullable|string',
        ]);

        $n->update([
            'encerrada_em' => now(),
            'encerrada_por_id' => $request->user()?->id,
        ]);

        $n->registrarEvento(
            NotificacaoExtrajudicialEvento::EVENTO_ENCERRADA,
            $request->user(),
            $validated['motivo'] ?? 'Notificação encerrada.'
        );

        return response()->json(['sucesso' => true, 'encerrada_em' => $n->encerrada_em->toIso8601String()]);
    }

    // ------------------------------------------------------------- anexos

    /**
     * Anexa a prova do que o destinatario respondeu.
     *
     * Sem isto, a resposta do notificado -- o e-mail de volta, a carta
     * digitalizada, o comprovante de pagamento -- ficava na caixa de entrada
     * de alguem e sumia junto com a pessoa. O anexo e o unico lugar onde a
     * prova do cumprimento fica presa ao caso.
     *
     * A ordem importa: grava o arquivo, confere o retorno do `put` e SO ENTAO
     * cria a linha -- a mesma ordem segura do OnlyOffice e dos documentos do
     * ato societario. Linha gravada com arquivo que falhou produz anexo que
     * aparece na lista e nao baixa.
     */
    public function anexar(Request $request, int $notificacao): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'notificacoes_extrajudiciais.editar')) {
            return $erro;
        }

        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        if ($resp = $this->exigeModuloGreenSign($empresaId)) {
            return $resp;
        }

        $n = NotificacaoExtrajudicial::where('empresa_id', $empresaId)->find($notificacao);
        if (!$n) {
            return response()->json(['message' => 'Notificação não encontrada'], 404);
        }
        if ($n->estaEncerrada()) {
            return response()->json(['message' => 'Notificação encerrada, não é possível anexar arquivos.'], 422);
        }

        $dados = $request->validate([
            'tipo' => ['required', 'string', 'in:' . implode(',', NotificacaoExtrajudicialAnexo::TIPOS)],
            'titulo' => ['required', 'string', 'max:150'],
            'arquivo' => [
                'required',
                'file',
                'mimes:' . implode(',', self::ANEXO_EXTENSOES),
                'max:' . self::ANEXO_TAMANHO_MAXIMO_KB,
            ],
        ], [
            'tipo.in' => 'Tipo de anexo inválido.',
            'titulo.required' => 'Informe um título para o anexo.',
            'arquivo.required' => 'Selecione o arquivo.',
            'arquivo.mimes' => 'Formatos aceitos: ' . implode(', ', self::ANEXO_EXTENSOES) . '.',
            'arquivo.max' => 'O arquivo deve ter no máximo 20 MB.',
        ]);

        $arquivo = $request->file('arquivo');

        // O mesmo porteiro do upload de documento (DocumentoController::
        // uploadArquivo): sem ele o anexo era uma porta de 20 MB por arquivo,
        // sem teto de quantidade, para encher o disco da empresa.
        $espaco = (new \App\Services\StorageQuotaService())->verificarEspacoDisponivel($empresaId, $arquivo->getSize());
        if (!$espaco['permitido']) {
            return response()->json(['message' => $espaco['mensagem']], 422);
        }

        $destino = sprintf(
            'notificacoes-extrajudiciais/%d/notif_%d_%d_%s.%s',
            $empresaId,
            $n->id,
            time(),
            uniqid(),
            $this->extensaoDoAnexo($arquivo)
        );

        if (!Storage::disk(self::ANEXO_DISCO)->put($destino, file_get_contents($arquivo->getRealPath()))) {
            Log::error('Notificação extrajudicial: falha ao gravar o anexo', [
                'notificacao_id' => $n->id,
                'empresa_id' => $empresaId,
                'destino' => $destino,
            ]);

            return response()->json([
                'message' => 'Não foi possível gravar o arquivo. Tente novamente.',
                'codigo' => 'falha_no_upload',
            ], 500);
        }

        $anexo = NotificacaoExtrajudicialAnexo::create([
            'notificacao_extrajudicial_id' => $n->id,
            'empresa_id' => $empresaId,
            'tipo' => $dados['tipo'],
            'titulo' => $dados['titulo'],
            'nome_original' => $arquivo->getClientOriginalName(),
            'caminho' => $destino,
            'tipo_mime' => $arquivo->getClientMimeType(),
            'tamanho' => $arquivo->getSize(),
            'uploaded_by_id' => $request->user()?->id,
        ]);

        // Anexo NAO dispara aviso no sino: subir arquivo é rotina de quem já
        // está com o caso aberto, e um aviso por upload encheria o sino sem
        // acrescentar decisão nenhuma. A trilha registra; o sino não.
        $n->registrarEvento(
            NotificacaoExtrajudicialEvento::EVENTO_ANEXO_ADICIONADO,
            $request->user(),
            "Anexo \"{$anexo->titulo}\" adicionado.",
            null,
            [
                'anexo_id' => $anexo->id,
                'tipo' => $anexo->tipo,
                'titulo' => $anexo->titulo,
                'nome_original' => $anexo->nome_original,
            ]
        );

        return response()->json([
            'message' => 'Anexo adicionado com sucesso!',
            'anexo' => $this->resumoDoAnexo($anexo->load('uploadedBy:id,name')),
        ], 201);
    }

    /**
     * Baixa o anexo. O gate e `.visualizar`: quem enxerga a notificacao
     * enxerga a prova que veio com ela.
     */
    public function baixarAnexo(Request $request, int $notificacao, int $anexo): BinaryFileResponse|JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'notificacoes_extrajudiciais.visualizar')) {
            return $erro;
        }

        // Sem empresa resolvida o `acharAnexo` abaixo ja devolve 404; aqui
        // interessa so barrar a empresa cujo plano nao tem o modulo.
        $empresaId = $this->getEmpresaId($request);
        if ($empresaId && ($resp = $this->exigeModuloGreenSign($empresaId))) {
            return $resp;
        }

        $registro = $this->acharAnexo($request, $notificacao, $anexo);
        if (!$registro) {
            return response()->json(['message' => 'Anexo não encontrado'], 404);
        }

        if (!Storage::disk(self::ANEXO_DISCO)->exists($registro->caminho)) {
            return response()->json(['message' => 'Arquivo do anexo não encontrado no servidor.'], 404);
        }

        return response()->download(
            Storage::disk(self::ANEXO_DISCO)->path($registro->caminho),
            $this->nomeSeguroDoAnexo($registro)
        );
    }

    /**
     * Remove o anexo: o arquivo some do disco, a linha sai do banco -- e a
     * trilha ganha um `anexo_removido` com o titulo do que foi apagado em
     * `dados_antes`. Os eventos sao append-only: nada aqui reescreve o
     * `anexo_adicionado` de antes, ele fica ao lado do de remocao.
     */
    public function removerAnexo(Request $request, int $notificacao, int $anexo): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'notificacoes_extrajudiciais.editar')) {
            return $erro;
        }

        // Sem empresa resolvida o `acharAnexo` abaixo ja devolve 404; aqui
        // interessa so barrar a empresa cujo plano nao tem o modulo.
        $empresaId = $this->getEmpresaId($request);
        if ($empresaId && ($resp = $this->exigeModuloGreenSign($empresaId))) {
            return $resp;
        }

        $registro = $this->acharAnexo($request, $notificacao, $anexo);
        if (!$registro) {
            return response()->json(['message' => 'Anexo não encontrado'], 404);
        }

        $n = $registro->notificacaoExtrajudicial;
        if ($n->estaEncerrada()) {
            return response()->json(['message' => 'Notificação encerrada, não é possível remover anexos.'], 422);
        }

        $antes = [
            'anexo_id' => $registro->id,
            'tipo' => $registro->tipo,
            'titulo' => $registro->titulo,
            'nome_original' => $registro->nome_original,
        ];
        $caminho = $registro->caminho;

        $registro->delete();

        if ($caminho && Storage::disk(self::ANEXO_DISCO)->exists($caminho)) {
            Storage::disk(self::ANEXO_DISCO)->delete($caminho);
        }

        $n->registrarEvento(
            NotificacaoExtrajudicialEvento::EVENTO_ANEXO_REMOVIDO,
            $request->user(),
            "Anexo \"{$antes['titulo']}\" removido.",
            $antes
        );

        return response()->json(['message' => 'Anexo removido com sucesso!']);
    }

    /**
     * O anexo tem de ser DESTA notificacao E DESTA empresa: id de outra
     * empresa devolve null -> 404, nunca 403. A empresa B nao fica sabendo
     * que o anexo da empresa A existe.
     */
    private function acharAnexo(Request $request, int $notificacaoId, int $anexoId): ?NotificacaoExtrajudicialAnexo
    {
        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) {
            return null;
        }

        $n = NotificacaoExtrajudicial::where('empresa_id', $empresaId)->find($notificacaoId);
        if (!$n) {
            return null;
        }

        return $n->anexos()
            ->where('empresa_id', $empresaId)
            ->find($anexoId);
    }

    /**
     * A extensao com que o upload aprovado vai para o disco.
     *
     * Sai do MIME real (o mesmo que a regra `mimes` acabou de aprovar, deduzido
     * do CONTEUDO), nunca do nome enviado pelo cliente -- o nome e campo de
     * texto livre, e um `.pdf` que na verdade e outra coisa viraria arquivo com
     * extensao mentirosa no disco. Cai em `bin` de proposito: melhor sem
     * extensao util do que com extensao executavel.
     */
    private function extensaoDoAnexo(\Illuminate\Http\UploadedFile $arquivo): string
    {
        $mime = strtolower((string) $arquivo->getMimeType());

        if (isset(self::ANEXO_EXTENSAO_POR_MIME[$mime])) {
            return self::ANEXO_EXTENSAO_POR_MIME[$mime];
        }

        $adivinhada = strtolower((string) $arquivo->guessExtension());

        return in_array($adivinhada, self::ANEXO_EXTENSOES, true) ? $adivinhada : 'bin';
    }

    /** Nome de arquivo sem os caracteres que quebram o header de download. */
    private function nomeSeguroDoAnexo(NotificacaoExtrajudicialAnexo $anexo): string
    {
        $nome = $anexo->nome_original ?: ($anexo->titulo ?: 'anexo');

        return str_replace(['/', '\\', ':', '*', '?', '"', '<', '>', '|'], '-', $nome);
    }

    /**
     * O que o front precisa do anexo. O `caminho` fica de fora de proposito:
     * e o layout interno do disco, nao interessa (nem deve vazar) ao cliente.
     *
     * @return array<string, mixed>
     */
    private function resumoDoAnexo(NotificacaoExtrajudicialAnexo $anexo): array
    {
        return [
            'id' => $anexo->id,
            'tipo' => $anexo->tipo,
            'titulo' => $anexo->titulo,
            'nome_original' => $anexo->nome_original,
            'tipo_mime' => $anexo->tipo_mime,
            'tamanho' => $anexo->tamanho,
            'uploaded_by' => $anexo->uploadedBy ? ['id' => $anexo->uploadedBy->id, 'name' => $anexo->uploadedBy->name] : null,
            'created_at' => $anexo->created_at?->toIso8601String(),
        ];
    }

    /**
     * E-mail de destinatario em log vira `pr***@dominio.test`.
     *
     * O destinatario e terceiro -- o notificado, nao usuario do sistema -- e
     * log e o unico lugar do projeto onde dado pessoal sai de tras da
     * autenticacao da empresa. O mesmo criterio do AnonimizacaoService, que
     * grava o dominio e nunca o endereco. O suficiente aqui e distinguir um
     * destinatario do outro na linha: o endereco inteiro continua em
     * `documento_ar_digital_envios`, que sobrevive ao rollback, e o
     * `ar_digital_envio_id` da mesma entrada leva ate ele.
     */
    private function emailMascaradoParaLog(?string $email): string
    {
        $email = trim((string) $email);
        if ($email === '' || !str_contains($email, '@')) {
            return '[sem e-mail]';
        }

        [$local, $dominio] = explode('@', $email, 2);

        return mb_substr($local, 0, 2) . '***@' . $dominio;
    }

    private function exigeModuloGreenSign(int $empresaId): ?JsonResponse
    {
        if (!PermissaoService::planoTemModulo($empresaId, 'greensign')) {
            return response()->json([
                'message' => 'Módulo GreenSign (AR digital) não disponível no plano da empresa.',
            ], 403);
        }

        return null;
    }

    private function getEmpresaId(Request $request): ?int
    {
        $user = $request->user();
        if (!$user) {
            return null;
        }

        $empresaHeader = $request->header('X-Empresa-Id');
        if ($empresaHeader) {
            if (is_numeric($empresaHeader)) {
                $id = (int) $empresaHeader;
            } else {
                $decoded = json_decode($empresaHeader, true);
                $id = is_array($decoded) ? (int) ($decoded['id'] ?? 0) : 0;
            }
            if ($id && $user->empresas()->where('empresa_id', $id)->exists()) {
                return $id;
            }
        }

        $empresaId = $request->query('empresa_id') ?: $request->input('empresa_id');
        if ($empresaId && $user->empresas()->where('empresa_id', (int) $empresaId)->exists()) {
            return (int) $empresaId;
        }

        return $user->empresas()->first()?->id;
    }
}
