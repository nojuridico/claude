<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\Admin\EmpresaController;
use App\Http\Controllers\Admin\PlanoController;
use App\Http\Controllers\Admin\AssinaturaController;
use App\Http\Controllers\Admin\PagamentoController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\Admin\GrupoController;
use App\Http\Controllers\Admin\HabilidadeController;
use App\Http\Controllers\Admin\ConfiguracaoSaasController;

// Rotas públicas (Auth)
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:login');
Route::post('/cadastro', [AuthController::class, 'cadastroEmpresa'])->middleware('throttle:cadastro');
Route::post('/forgot-password', [AuthController::class, 'forgotPassword'])->middleware('throttle:recuperacao-senha');

// Google OAuth (Socialite)
Route::get('/auth/google/redirect', [\App\Http\Controllers\Auth\GoogleAuthController::class, 'redirect']);
Route::get('/auth/google/callback', [\App\Http\Controllers\Auth\GoogleAuthController::class, 'callback']);

// Confirmação de e-mail por link (público — clicado a partir do cliente de e-mail)
Route::get('/email/verificacao/confirmar/{token}', [\App\Http\Controllers\Auth\EmailVerificacaoController::class, 'confirmarToken'])
    ->middleware('throttle:verificacao-email');

// Configurações SaaS (pública - para login e layouts)
Route::get('/configuracoes-saas', [ConfiguracaoSaasController::class, 'show']);

// Planos públicos (para site institucional)
Route::get('/planos', [PlanoController::class, 'indexPublico']);

// Videos publicos (landing) — soh os ativos
Route::get('/videos', function () {
    $videos = \App\Models\Video::where('ativo', true)
        ->where('local', 'landing')
        ->orderBy('ordem')
        ->orderByDesc('id')
        ->get(['id', 'titulo', 'descricao', 'youtube_id', 'ordem']);
    return response()->json(['videos' => $videos]);
});

// Webhook ClickSign (público, recebe notificações)
Route::post('/webhooks/clicksign', [\App\Http\Controllers\Webhook\ClickSignWebhookController::class, 'handle']);
// Webhook ZapSign (público)
Route::post('/webhooks/zapsign', [\App\Http\Controllers\Webhook\ZapSignWebhookController::class, 'handle']);
// Webhook DocuSign Connect (público)
Route::post('/webhooks/docusign', [\App\Http\Controllers\Webhook\DocuSignWebhookController::class, 'handle']);

// OnlyOffice callbacks (públicos — chamados pelo servidor OnlyOffice)
Route::post('/onlyoffice/callback/{id}', [\App\Http\Controllers\Empresa\OnlyOfficeController::class, 'callback']);
Route::post('/onlyoffice/modelo-callback/{id}', [\App\Http\Controllers\Empresa\OnlyOfficeController::class, 'callbackModelo']);

// Webhook Mercado Pago (publico — PIX)
Route::post('/webhooks/mercadopago', [\App\Http\Controllers\CheckoutController::class, 'webhookMercadoPago']);
// Webhook Stripe (publico — cartao)
Route::post('/webhooks/stripe', [\App\Http\Controllers\CheckoutController::class, 'webhookStripe']);
// Webhook Stripe — pacote avulso de creditos de IA (publico, fora de auth:sanctum)
Route::post('/webhooks/stripe/ia', [\App\Http\Controllers\Webhook\StripeIaWebhookController::class, 'handle']);

// Checkout — exige autenticacao (cadastro feito antes via /cadastro ou Google)
Route::middleware('auth:sanctum')->post('/checkout', [\App\Http\Controllers\CheckoutController::class, 'criar']);
Route::get('/checkout/status/{referencia}', [\App\Http\Controllers\CheckoutController::class, 'status']);
Route::get('/checkout/public-keys', [\App\Http\Controllers\CheckoutController::class, 'publicKeys']);

// Download de anexos de tickets (público, validação via token na query string)
Route::get('/admin/tickets/{id}/anexo/{anexoId}', [\App\Http\Controllers\Admin\TicketController::class, 'downloadAnexo']);
Route::get('/empresa/tickets/{id}/anexo/{anexoId}', [\App\Http\Controllers\Empresa\TicketController::class, 'downloadAnexo']);

// Impersonate - validar token (público para permitir login)
Route::post('/impersonate/validar', [\App\Http\Controllers\Admin\ImpersonateController::class, 'validarToken']);

// Cadastro Externo de Partes (público - via token)
// Publicas e sem `auth:sanctum` -- o throttle e a unica contencao de repeticao
// que existe aqui, e nao ha `throttle:api` por baixo. Formulario e upload tem
// baldes proprios: o upload aceita arquivo de 100 MB, o formulario nao (ver os
// limiters em AppServiceProvider).
Route::get('/cadastro-parte/{token}', [\App\Http\Controllers\ParteCadastroExternoController::class, 'buscarPorToken'])
    ->middleware('throttle:cadastro-parte');
Route::post('/cadastro-parte/{token}', [\App\Http\Controllers\ParteCadastroExternoController::class, 'salvarCadastro'])
    ->middleware('throttle:cadastro-parte');
Route::post('/cadastro-parte/{token}/upload', [\App\Http\Controllers\ParteCadastroExternoController::class, 'uploadDocumento'])
    ->middleware('throttle:cadastro-parte-upload');

// Proxy para APIs externas (evitar CORS no frontend)
Route::get('/proxy/cnpj/{cnpj}', function (string $cnpj) {
    $cnpj = preg_replace('/\D/', '', $cnpj);
    if (strlen($cnpj) !== 14) {
        return response()->json(['message' => 'CNPJ inválido'], 422);
    }
    $response = \Illuminate\Support\Facades\Http::withoutVerifying()->get("https://brasilapi.com.br/api/cnpj/v1/{$cnpj}");
    return response()->json($response->json(), $response->status());
});

Route::get('/proxy/cep/{cep}', function (string $cep) {
    $cep = preg_replace('/\D/', '', $cep);
    if (strlen($cep) !== 8) {
        return response()->json(['message' => 'CEP inválido'], 422);
    }
    $response = \Illuminate\Support\Facades\Http::withoutVerifying()->get("https://viacep.com.br/ws/{$cep}/json/");
    return response()->json($response->json(), $response->status());
});

// Rotas autenticadas
Route::middleware('auth:sanctum')->group(function () {
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/me', [AuthController::class, 'me']);
    Route::post('/email/verificacao/enviar', [\App\Http\Controllers\Auth\EmailVerificacaoController::class, 'enviar'])
        ->middleware('throttle:verificacao-email');
    Route::post('/email/verificacao/confirmar-codigo', [\App\Http\Controllers\Auth\EmailVerificacaoController::class, 'confirmarCodigo'])
        ->middleware('throttle:verificacao-email');

    // Exclusao da propria conta (LGPD). Throttle nos dois passos: a rota e
    // destrutiva e irreversivel.
    Route::get('/conta/exclusao/situacao', [\App\Http\Controllers\ExclusaoContaController::class, 'situacao']);
    Route::post('/conta/exclusao/solicitar', [\App\Http\Controllers\ExclusaoContaController::class, 'solicitar'])
        ->middleware('throttle:exclusao-conta-solicitar');
    Route::post('/conta/exclusao/confirmar', [\App\Http\Controllers\ExclusaoContaController::class, 'confirmar'])
        ->middleware('throttle:exclusao-conta-confirmar');
});

// Rotas Admin (protegidas por middleware admin)
Route::middleware(['auth:sanctum', 'admin'])->prefix('admin')->group(function () {
    // Empresas CRUD
    Route::apiResource('empresas', EmpresaController::class);
    Route::get('empresas/{empresa}/exportar', [EmpresaController::class, 'exportar']);
    Route::get('empresas/{empresa}/exportacoes', [EmpresaController::class, 'exportacoes']);
    Route::get('exportacoes/{exportacao}/baixar', [EmpresaController::class, 'baixarExportacao']);

    // Planos CRUD
    Route::apiResource('planos', PlanoController::class);

    // Assinaturas CRUD
    Route::apiResource('assinaturas', AssinaturaController::class);

    // Pagamentos CRUD
    Route::apiResource('pagamentos', PagamentoController::class);

    // Usuários CRUD
    Route::post('usuarios/{id}/desbloquear', [UserController::class, 'desbloquear']);
    Route::apiResource('usuarios', UserController::class);

    // Grupos CRUD
    Route::apiResource('grupos', GrupoController::class);

    // Habilidades (listagem)
    Route::get('habilidades', [HabilidadeController::class, 'index']);

    // Setores CRUD
    Route::apiResource('setores', \App\Http\Controllers\Admin\SetorController::class);
    Route::get('setores-lista', [\App\Http\Controllers\Admin\SetorController::class, 'listar']);

    // Tickets Admin
    Route::get('tickets', [\App\Http\Controllers\Admin\TicketController::class, 'index']);
    Route::get('tickets/estatisticas', [\App\Http\Controllers\Admin\TicketController::class, 'estatisticas']);
    Route::get('tickets/{id}', [\App\Http\Controllers\Admin\TicketController::class, 'show']);
    Route::post('tickets/{id}/responder', [\App\Http\Controllers\Admin\TicketController::class, 'responder']);
    Route::put('tickets/{id}/status', [\App\Http\Controllers\Admin\TicketController::class, 'atualizarStatus']);
    Route::put('tickets/mensagens/{mensagemId}', [\App\Http\Controllers\Admin\TicketController::class, 'editarMensagem']);
    Route::delete('tickets/mensagens/{mensagemId}', [\App\Http\Controllers\Admin\TicketController::class, 'excluirMensagem']);

    // Notificações Admin
    Route::get('notificacoes', [\App\Http\Controllers\Admin\NotificacaoController::class, 'index']);
    Route::put('notificacoes/marcar-todas-lidas', [\App\Http\Controllers\Admin\NotificacaoController::class, 'marcarTodasLidas']);
    Route::put('notificacoes/{id}/lida', [\App\Http\Controllers\Admin\NotificacaoController::class, 'marcarLida']);

    // Perfil Admin
    Route::get('perfil', [\App\Http\Controllers\Admin\PerfilController::class, 'show']);
    Route::put('perfil', [\App\Http\Controllers\Admin\PerfilController::class, 'update']);

    // Videos (landing)
    Route::get('videos', [\App\Http\Controllers\Admin\VideoController::class, 'index']);
    Route::post('videos', [\App\Http\Controllers\Admin\VideoController::class, 'store']);
    Route::put('videos/{id}', [\App\Http\Controllers\Admin\VideoController::class, 'update']);
    Route::delete('videos/{id}', [\App\Http\Controllers\Admin\VideoController::class, 'destroy']);

    // Configurações SaaS
    Route::get('configuracoes-saas', [ConfiguracaoSaasController::class, 'show']);
    Route::post('configuracoes-saas', [ConfiguracaoSaasController::class, 'update']);
    Route::delete('configuracoes-saas/logo', [ConfiguracaoSaasController::class, 'removeLogo']);
    Route::delete('configuracoes-saas/termos', [ConfiguracaoSaasController::class, 'removeTermos']);
    Route::delete('configuracoes-saas/selo', [ConfiguracaoSaasController::class, 'removeSelo']);
    Route::delete('configuracoes-saas/logo-relatorio', [ConfiguracaoSaasController::class, 'removeLogoRelatorio']);
    Route::delete('configuracoes-saas/politicas-gerais', [ConfiguracaoSaasController::class, 'removePoliticasGerais']);
    Route::delete('configuracoes-saas/politicas-privacidade', [ConfiguracaoSaasController::class, 'removePoliticasPrivacidade']);

    // Impersonate (acessar como usuário de empresa)
    Route::post('impersonate/gerar-token', [\App\Http\Controllers\Admin\ImpersonateController::class, 'gerarToken']);
    Route::get('impersonate/listar', [\App\Http\Controllers\Admin\ImpersonateController::class, 'listar']);

    // Templates de Email (globais)
    Route::get('email-templates', [\App\Http\Controllers\Admin\EmailTemplateController::class, 'index']);
    Route::post('email-templates', [\App\Http\Controllers\Admin\EmailTemplateController::class, 'store']);
    Route::delete('email-templates/{tipo}/restaurar', [\App\Http\Controllers\Admin\EmailTemplateController::class, 'restaurarPadrao']);
    Route::post('email-templates/preview', [\App\Http\Controllers\Admin\EmailTemplateController::class, 'preview']);

    // Categorias dos Modelos (CRUD master)
    Route::apiResource('modelo-categorias', \App\Http\Controllers\Admin\ModeloCategoriaController::class);

    // IA - Configurações (chave global do admin)
    Route::get('ai-configs', [\App\Http\Controllers\Admin\AiConfigController::class, 'index']);
    Route::post('ai-configs', [\App\Http\Controllers\Admin\AiConfigController::class, 'store']);
    Route::put('ai-configs/{id}', [\App\Http\Controllers\Admin\AiConfigController::class, 'update']);
    Route::delete('ai-configs/{id}', [\App\Http\Controllers\Admin\AiConfigController::class, 'destroy']);
    Route::post('ai-configs/{id}/testar', [\App\Http\Controllers\Admin\AiConfigController::class, 'testar']);

    // IA - Painel de consumo por empresa (chamadas, creditos, tokens, custo)
    Route::get('ia/consumo', [\App\Http\Controllers\Admin\IaConsumoController::class, 'index']);

    // IA - Catalogo de creditos (preco por acao e pacotes avulsos), R6
    Route::get('ia/catalogo', [\App\Http\Controllers\Admin\IaCatalogoController::class, 'show']);
    Route::put('ia/catalogo', [\App\Http\Controllers\Admin\IaCatalogoController::class, 'update']);

    // GreenSign - AR digital (credencial unica e global do admin)
    Route::get('greensign-configs', [\App\Http\Controllers\Admin\GreenSignConfigController::class, 'index']);
    Route::get('greensign-configs/{empresaId}', [\App\Http\Controllers\Admin\GreenSignConfigController::class, 'show']);
    Route::post('greensign-configs/{empresaId}', [\App\Http\Controllers\Admin\GreenSignConfigController::class, 'update']);
    Route::post('greensign-configs/{empresaId}/testar', [\App\Http\Controllers\Admin\GreenSignConfigController::class, 'testar']);

    // IA - Assistente (gerar/sugerir/melhorar modelos)
    Route::post('ai/gerar-modelo', [\App\Http\Controllers\Admin\AiController::class, 'gerarModelo']);
    Route::post('ai/sugerir-clausula', [\App\Http\Controllers\Admin\AiController::class, 'sugerirClausula']);
    Route::post('ai/melhorar', [\App\Http\Controllers\Admin\AiController::class, 'melhorar']);
    Route::post('ai/avaliar', [\App\Http\Controllers\Admin\AiController::class, 'avaliar']);
    Route::post('ai/duvida', [\App\Http\Controllers\Admin\AiController::class, 'tirarDuvida']);

    // Modelos (master templates do admin, distribuíveis para empresas)
    Route::post('modelos/analisar-metadados-ia', [\App\Http\Controllers\Admin\ModeloAdminController::class, 'analisarMetadadosIa']);
    Route::get('modelos/categorias', [\App\Http\Controllers\Admin\ModeloAdminController::class, 'categorias']);
    Route::get('modelos/{id}/copias-empresas', [\App\Http\Controllers\Admin\ModeloAdminController::class, 'copiasEmpresas']);
    Route::get('modelos/{id}/download', [\App\Http\Controllers\Admin\ModeloAdminController::class, 'download']);
    Route::get('modelos/{id}/onlyoffice-config', [\App\Http\Controllers\Admin\OnlyOfficeController::class, 'configModeloAdmin']);
    Route::post('modelos/{id}/upload-arquivo', [\App\Http\Controllers\Admin\ModeloAdminController::class, 'uploadArquivo']);
    Route::post('modelos/{id}/campos', [\App\Http\Controllers\Admin\ModeloAdminController::class, 'salvarCampos']);
    Route::post('modelos/{id}/enviar', [\App\Http\Controllers\Admin\ModeloAdminController::class, 'enviarParaEmpresas']);
    Route::post('modelos/{id}/propagar', [\App\Http\Controllers\Admin\ModeloAdminController::class, 'propagarAtualizacao']);
    Route::apiResource('modelos', \App\Http\Controllers\Admin\ModeloAdminController::class);

    // Dashboard administrativo
    Route::get('dashboard/resumo', [\App\Http\Controllers\Admin\AdminDashboardController::class, 'resumo']);

    // Logs de Auditoria
    Route::get('activity-logs', [\App\Http\Controllers\Admin\ActivityLogController::class, 'index']);
    Route::get('activity-logs/entidades', [\App\Http\Controllers\Admin\ActivityLogController::class, 'entidades']);
    Route::get('activity-logs/empresas', [\App\Http\Controllers\Admin\ActivityLogController::class, 'empresas']);
    Route::get('activity-logs/estatisticas', [\App\Http\Controllers\Admin\ActivityLogController::class, 'estatisticas']);
    Route::get('activity-logs/exportar', [\App\Http\Controllers\Admin\ActivityLogController::class, 'exportar']);
    Route::get('activity-logs/{id}', [\App\Http\Controllers\Admin\ActivityLogController::class, 'show']);

    // Demandas & Timesheet
    Route::get('demandas/dashboard', [\App\Http\Controllers\Admin\DemandaController::class, 'dashboard']);
    Route::get('demandas/relatorio', [\App\Http\Controllers\Admin\DemandaController::class, 'relatorio']);
    Route::put('demandas/{id}/concluir', [\App\Http\Controllers\Admin\DemandaController::class, 'concluir']);
    Route::apiResource('demandas', \App\Http\Controllers\Admin\DemandaController::class);
    Route::post('timesheet/iniciar', [\App\Http\Controllers\Admin\TimesheetController::class, 'iniciar']);
    Route::post('timesheet/parar', [\App\Http\Controllers\Admin\TimesheetController::class, 'parar']);
    Route::post('timesheet/pausar', [\App\Http\Controllers\Admin\TimesheetController::class, 'pausar']);
    Route::post('timesheet/manual', [\App\Http\Controllers\Admin\TimesheetController::class, 'manual']);
    Route::get('timesheet/ativo', [\App\Http\Controllers\Admin\TimesheetController::class, 'ativo']);
    Route::get('timesheet/relatorio', [\App\Http\Controllers\Admin\TimesheetController::class, 'relatorio']);
    Route::get('timesheet/relatorio-pdf', [\App\Http\Controllers\Admin\TimesheetController::class, 'relatorioPdf']);
});

// Rotas Empresa (protegidas por middleware)
// `empresa.contexto` resolve a empresa da requisicao e confirma o vinculo do
// usuario ANTES de qualquer controller rodar. Sem ele, cada controller
// dependia do proprio getEmpresaId(), que confiava no header do cliente.
Route::middleware(['auth:sanctum', 'empresa.contexto'])->prefix('empresa')->group(function () {
    // Checkout de renovação para empresas existentes
    Route::post('checkout/renovar', [\App\Http\Controllers\CheckoutController::class, 'renovar']);

    // Perfil do usuário
    Route::put('perfil', [\App\Http\Controllers\Empresa\PerfilController::class, 'update']);

    // Permissões
    Route::get('minhas-habilidades', [\App\Http\Controllers\Empresa\PermissaoController::class, 'minhasHabilidades']);
    Route::post('validar-habilidade', [\App\Http\Controllers\Empresa\PermissaoController::class, 'validarHabilidade']);
    Route::get('preferencia-notificacoes', [\App\Http\Controllers\Empresa\PermissaoController::class, 'preferenciaNotificacoes']);
    Route::put('preferencia-notificacoes', [\App\Http\Controllers\Empresa\PermissaoController::class, 'atualizarPreferenciaNotificacoes']);

    // Grupos da empresa
    Route::apiResource('grupos', \App\Http\Controllers\Empresa\GrupoController::class)->parameters(['grupos' => 'grupo'])->names('empresa.grupos');

    // Usuários da empresa
    // A rota explicita do store precisa vir DEPOIS do apiResource abaixo:
    // Illuminate\Routing\RouteCollection::addToCollections() indexa as rotas
    // por metodo+URI, entao duas rotas com o MESMO metodo+URI fazem a
    // registrada por ultimo sobrescrever a primeira no array de matching —
    // aqui e a ultima que vence, nao a primeira. O apiResource nao permite
    // aplicar middleware so ao metodo store, daí a rota explicita.
    Route::apiResource('usuarios', \App\Http\Controllers\Empresa\UserEmpresaController::class)->names('empresa.usuarios');
    Route::post('usuarios', [\App\Http\Controllers\Empresa\UserEmpresaController::class, 'store'])
        ->middleware('email.verificado')
        ->name('empresa.usuarios.store');
    Route::get('usuarios-grupos', [\App\Http\Controllers\Empresa\UserEmpresaController::class, 'grupos']);

    // Partes (PF/PJ)
    Route::post('partes/excluir-em-massa', [\App\Http\Controllers\Empresa\ParteController::class, 'excluirEmMassa']);
    Route::apiResource('partes', \App\Http\Controllers\Empresa\ParteController::class);
    Route::get('partes-modelo-planilha', [\App\Http\Controllers\Empresa\ParteController::class, 'modeloPlanilha']);
    Route::post('partes-importar', [\App\Http\Controllers\Empresa\ParteController::class, 'importar']);
    Route::post('partes/{id}/upload-documento', [\App\Http\Controllers\Empresa\ParteController::class, 'uploadDocumento']);
    Route::post('partes/{id}/remove-documento', [\App\Http\Controllers\Empresa\ParteController::class, 'removeDocumento']);
    Route::get('partes/{id}/download-documento/{tipo}', [\App\Http\Controllers\Empresa\ParteController::class, 'downloadDocumento']);
    Route::post('partes/gerar-link', [\App\Http\Controllers\Empresa\ParteController::class, 'gerarLinkCadastro'])
        ->middleware('email.verificado');
    Route::post('partes/{id}/gerar-link', [\App\Http\Controllers\Empresa\ParteController::class, 'gerarLinkParte'])
        ->middleware('email.verificado');
    Route::post('partes/{id}/aprovar', [\App\Http\Controllers\Empresa\ParteController::class, 'aprovar']);
    Route::post('partes/{id}/reprovar', [\App\Http\Controllers\Empresa\ParteController::class, 'reprovar']);

    // Procurações
    Route::apiResource('procuracoes', \App\Http\Controllers\Empresa\ProcuracaoController::class);
    Route::post('procuracoes/{id}/upload-anexo', [\App\Http\Controllers\Empresa\ProcuracaoController::class, 'uploadAnexo']);
    Route::post('procuracoes/{id}/remove-anexo', [\App\Http\Controllers\Empresa\ProcuracaoController::class, 'removeAnexo']);
    Route::get('procuracoes/{id}/download-anexo', [\App\Http\Controllers\Empresa\ProcuracaoController::class, 'downloadAnexo']);
    Route::get('procuracoes/{id}/download', [\App\Http\Controllers\Empresa\ProcuracaoController::class, 'downloadAnexo']);
    Route::post('procuracoes/download-lote', [\App\Http\Controllers\Empresa\ProcuracaoController::class, 'downloadLote']);
    Route::get('procuracoes-relatorio-pdf', [\App\Http\Controllers\Empresa\ProcuracaoController::class, 'relatorioPdf']);

    // Categorias de Certidões
    Route::apiResource('certidao-categorias', \App\Http\Controllers\Empresa\CertidaoCategoriaController::class);

    // Categorias de Operação (Tarefa 4 / decisao 2 do plano Ajustes Finais)
    Route::apiResource('operacao-categorias', \App\Http\Controllers\Empresa\OperacaoCategoriaController::class);

    // Tags (Ajustes 09/26 -- prioridade especial: slides 4/5/7 do pptx de
    // comentarios pediram tags transversais a documentos/procuracoes/
    // notificacoes. Sistema NOVO, em paralelo as categorias acima, que
    // continuam como estao. `tags/vinculos` precisa vir ANTES de
    // `tags/{id}`: senao o PUT bate no `{id}` com id="vinculos" primeiro
    // (mesmo problema de ordenacao ja documentado acima, no apiResource de
    // usuarios).
    Route::get('tags', [\App\Http\Controllers\Empresa\TagController::class, 'index']);
    Route::post('tags', [\App\Http\Controllers\Empresa\TagController::class, 'store']);
    Route::put('tags/vinculos', [\App\Http\Controllers\Empresa\TagController::class, 'vincular']);
    Route::put('tags/{id}', [\App\Http\Controllers\Empresa\TagController::class, 'update']);
    Route::delete('tags/{id}', [\App\Http\Controllers\Empresa\TagController::class, 'destroy']);

    // Certidões
    // `titulares` e as demais rotas ESTATICAS de `certidoes/...` tem de vir
    // ANTES do `apiResource`: `GET/POST certidoes/{certidao}` (show/update)
    // casa com QUALQUER segmento, "titulares" incluso, e quem registrou
    // primeiro e quem atende a requisicao.
    Route::get('certidoes/categorias', [\App\Http\Controllers\Empresa\CertidaoController::class, 'categorias']);
    Route::get('certidoes/stats', [\App\Http\Controllers\Empresa\CertidaoController::class, 'stats']);
    Route::get('certidoes/envolvidos', [\App\Http\Controllers\Empresa\CertidaoController::class, 'envolvidos']);
    // Titulares estruturados (D5/D2): substitui `envolvidos` na tela, sem
    // remove-lo (D5: "nao quebrar links").
    Route::get('certidoes/titulares', [\App\Http\Controllers\Empresa\CertidaoController::class, 'titulares']);
    Route::post('certidoes/titulares', [\App\Http\Controllers\Empresa\CertidaoController::class, 'criarTitular']);
    Route::post('certidoes/download-lote', [\App\Http\Controllers\Empresa\CertidaoController::class, 'downloadLote']);
    Route::post('certidoes/excluir-em-massa', [\App\Http\Controllers\Empresa\CertidaoController::class, 'excluirEmMassa']);

    // Certidoes v3 (dossie de regularidade) -- TAMBEM estaticas, e por isso
    // TAMBEM antes do apiResource abaixo: "painel"/"matriz"/"tipos" colidem
    // com `certidoes/{certidao}` (GET/PUT/DELETE, 2 segmentos) exatamente
    // como "categorias"/"stats"/"envolvidos" acima.
    Route::get('certidoes/painel', [\App\Http\Controllers\Empresa\CertidaoDossieController::class, 'painel']);
    Route::get('certidoes/matriz', [\App\Http\Controllers\Empresa\CertidaoDossieController::class, 'matriz']);
    Route::get('certidoes/tipos', [\App\Http\Controllers\Empresa\CertidaoTipoController::class, 'index']);
    Route::post('certidoes/tipos', [\App\Http\Controllers\Empresa\CertidaoTipoController::class, 'store']);
    Route::put('certidoes/tipos/{id}', [\App\Http\Controllers\Empresa\CertidaoTipoController::class, 'update']);
    Route::delete('certidoes/tipos/{id}', [\App\Http\Controllers\Empresa\CertidaoTipoController::class, 'destroy']);
    Route::get('certidoes/dossie/{parteId}', [\App\Http\Controllers\Empresa\CertidaoDossieController::class, 'dossie']);
    Route::get('certidoes/dossie/{parteId}/relatorio', [\App\Http\Controllers\Empresa\CertidaoDossieController::class, 'relatorio']);
    Route::get('certidoes/dossie/{parteId}/pacote', [\App\Http\Controllers\Empresa\CertidaoDossieController::class, 'pacote']);

    Route::apiResource('certidoes', \App\Http\Controllers\Empresa\CertidaoController::class);
    Route::post('certidoes/{id}/upload-anexo', [\App\Http\Controllers\Empresa\CertidaoController::class, 'uploadAnexo']);
    Route::post('certidoes/{id}/remove-anexo', [\App\Http\Controllers\Empresa\CertidaoController::class, 'removeAnexo']);
    Route::post('certidoes/{id}/analisar-ia', [\App\Http\Controllers\Empresa\CertidaoController::class, 'analisarAnexoComIa']);
    Route::post('certidoes/analisar-arquivo-ia', [\App\Http\Controllers\Empresa\CertidaoController::class, 'analisarArquivoComIa']);
    // Visualizar o arquivo inline (D6) -- painel lateral na tela, sem forçar download.
    Route::get('certidoes/{id}/arquivo', [\App\Http\Controllers\Empresa\CertidaoController::class, 'arquivo']);
    Route::get('certidoes-relatorio-pdf', [\App\Http\Controllers\Empresa\CertidaoController::class, 'relatorioPdf']);

    // Configuração de Alertas
    Route::get('alertas-config', [\App\Http\Controllers\Empresa\AlertaConfigController::class, 'show']);
    Route::put('alertas-config', [\App\Http\Controllers\Empresa\AlertaConfigController::class, 'update']);

    Route::get('risco-config', [\App\Http\Controllers\Empresa\RiscoConfigController::class, 'show']);
    Route::put('risco-config', [\App\Http\Controllers\Empresa\RiscoConfigController::class, 'update']);

    Route::get('armazenamento', [\App\Http\Controllers\Empresa\ArmazenamentoController::class, 'show']);

    // Branding (logo + cores do link público de cadastro)
    Route::get('branding', [\App\Http\Controllers\Empresa\BrandingController::class, 'show']);
    Route::post('branding', [\App\Http\Controllers\Empresa\BrandingController::class, 'update']);
    Route::delete('branding/logo', [\App\Http\Controllers\Empresa\BrandingController::class, 'removeLogo']);

    // Apontamentos de Certidões
    Route::get('certidoes/{certidaoId}/apontamentos', [\App\Http\Controllers\Empresa\CertidaoController::class, 'listarApontamentos']);
    Route::post('certidoes/{certidaoId}/apontamentos', [\App\Http\Controllers\Empresa\CertidaoController::class, 'criarApontamento']);
    Route::put('certidoes/{certidaoId}/apontamentos/{apontamentoId}', [\App\Http\Controllers\Empresa\CertidaoController::class, 'atualizarApontamento']);
    Route::delete('certidoes/{certidaoId}/apontamentos/{apontamentoId}', [\App\Http\Controllers\Empresa\CertidaoController::class, 'excluirApontamento']);

    // Modelos de Contrato
    Route::apiResource('modelos', \App\Http\Controllers\Empresa\ModeloController::class);
    Route::post('modelos/{id}/upload-arquivo', [\App\Http\Controllers\Empresa\ModeloController::class, 'uploadArquivo']);
    Route::post('modelos/{id}/converter-para-docx', [\App\Http\Controllers\Empresa\ModeloController::class, 'converterParaDocx']);
    Route::post('modelos/{id}/regenerar-docx', [\App\Http\Controllers\Empresa\ModeloController::class, 'regenerarDocx']);
    Route::get('modelos/{id}/conteudo-html-atual', [\App\Http\Controllers\Empresa\ModeloController::class, 'conteudoHtmlAtual']);
    Route::get('modelos/{id}/download', [\App\Http\Controllers\Empresa\ModeloController::class, 'download']);
    Route::post('modelos/{id}/campos', [\App\Http\Controllers\Empresa\ModeloController::class, 'salvarCampos']);
    Route::get('modelos-campos-disponiveis', [\App\Http\Controllers\Empresa\ModeloController::class, 'camposDisponiveis']);
    Route::post('modelos/analisar-metadados-ia', [\App\Http\Controllers\Empresa\ModeloController::class, 'analisarMetadadosIa']);

    // Biblioteca de minutas — vitrine e adocao
    Route::get('biblioteca', [\App\Http\Controllers\Empresa\BibliotecaController::class, 'index']);
    Route::get('biblioteca/{id}', [\App\Http\Controllers\Empresa\BibliotecaController::class, 'show']);
    Route::post('biblioteca/{id}/adotar', [\App\Http\Controllers\Empresa\BibliotecaController::class, 'adotar']);

    // IA - Assistente
    Route::post('ai/gerar-modelo', [\App\Http\Controllers\Empresa\AiController::class, 'gerarModelo']);
    Route::post('ai/sugerir-clausula', [\App\Http\Controllers\Empresa\AiController::class, 'sugerirClausula']);
    Route::post('ai/melhorar', [\App\Http\Controllers\Empresa\AiController::class, 'melhorar']);
    Route::post('ai/sugerir-funcao-partes', [\App\Http\Controllers\Empresa\AiController::class, 'sugerirFuncaoPartes']);

    // IA - Chat nativo (historico por usuario, nunca por empresa)
    Route::get('ia/conversas', [\App\Http\Controllers\Empresa\IaChatController::class, 'index']);
    Route::post('ia/conversas', [\App\Http\Controllers\Empresa\IaChatController::class, 'store']);
    Route::get('ia/conversas/{id}/mensagens', [\App\Http\Controllers\Empresa\IaChatController::class, 'mensagens']);
    Route::post('ia/conversas/{id}/mensagens', [\App\Http\Controllers\Empresa\IaChatController::class, 'enviarMensagem']);

    // IA - Pacote avulso de creditos (Stripe)
    Route::get('ia/pacotes', [\App\Http\Controllers\Empresa\PacoteCreditoController::class, 'index']);
    Route::post('ia/pacotes/{chave}/comprar', [\App\Http\Controllers\Empresa\PacoteCreditoController::class, 'comprar'])
        ->where('chave', '[a-z0-9_]+');

    // IA - Painel de consumo
    Route::get('ia/consumo/meu', [\App\Http\Controllers\Empresa\IaConsumoController::class, 'meu']);
    Route::get('ia/consumo', [\App\Http\Controllers\Empresa\IaConsumoController::class, 'index']);

    // IA - Modelo hibrido: chave propria ou creditos da plataforma
    Route::get('ia/origem', [\App\Http\Controllers\Empresa\AiConfigController::class, 'origem']);
    Route::put('ia/origem', [\App\Http\Controllers\Empresa\AiConfigController::class, 'definirOrigem']);

    // IA - Configurações
    Route::get('ai-configs', [\App\Http\Controllers\Empresa\AiConfigController::class, 'index']);
    Route::post('ai-configs', [\App\Http\Controllers\Empresa\AiConfigController::class, 'store']);
    Route::put('ai-configs/{id}', [\App\Http\Controllers\Empresa\AiConfigController::class, 'update']);
    Route::delete('ai-configs/{id}', [\App\Http\Controllers\Empresa\AiConfigController::class, 'destroy']);
    Route::post('ai-configs/{id}/testar', [\App\Http\Controllers\Empresa\AiConfigController::class, 'testar']);

    // Contratos (deprecated - redirects to documentos)
    // Route::apiResource('contratos', \App\Http\Controllers\Empresa\ContratoController::class);
    // Route::post('contratos/{id}/finalizar', [\App\Http\Controllers\Empresa\ContratoController::class, 'finalizar']);
    // Route::get('contratos/{id}/download', [\App\Http\Controllers\Empresa\ContratoController::class, 'download']);
    // Route::get('contratos/{id}/download-pdf', [\App\Http\Controllers\Empresa\ContratoController::class, 'downloadPdf']);
    // Route::post('contratos/migrar-para-documentos', [\App\Http\Controllers\Empresa\ContratoController::class, 'migrarParaDocumentos']);

    // Arquivos Digitais - Pastas
    Route::apiResource('pastas', \App\Http\Controllers\Empresa\PastaController::class);
    Route::post('pastas/{pasta}/mover', [\App\Http\Controllers\Empresa\PastaController::class, 'mover']);
    Route::get('pastas/{pasta}/acessos', [\App\Http\Controllers\Empresa\PastaController::class, 'acessos']);
    Route::post('pastas/{pasta}/acessos', [\App\Http\Controllers\Empresa\PastaController::class, 'adicionarAcesso']);
    Route::delete('pastas/{pasta}/acessos/{acesso}', [\App\Http\Controllers\Empresa\PastaController::class, 'removerAcesso']);

    // Arquivos Digitais - Documentos
    Route::post('documentos/gerar', [\App\Http\Controllers\Empresa\DocumentoController::class, 'storeFromTemplate']);
    Route::post('documentos/preview', [\App\Http\Controllers\Empresa\DocumentoController::class, 'preview']);
    Route::post('documentos/preview-temp', [\App\Http\Controllers\Empresa\DocumentoController::class, 'previewTemp']);
    Route::get('documentos/preview-temp/{token}/onlyoffice-config', [\App\Http\Controllers\Empresa\DocumentoController::class, 'previewTempOnlyOfficeConfig']);
    Route::get('documentos/estatisticas', [\App\Http\Controllers\Empresa\DocumentoController::class, 'estatisticas']);
    Route::get('documentos/stats', [\App\Http\Controllers\Empresa\DocumentoController::class, 'stats']);
    Route::post('documentos/analisar-upload-ia', [\App\Http\Controllers\Empresa\DocumentoController::class, 'analisarUploadComIa']);
    Route::post('documentos/sugerir-obrigacoes-ia', [\App\Http\Controllers\Empresa\DocumentoController::class, 'sugerirObrigacoesIa']);
    Route::post('documentos/{id}/finalizar', [\App\Http\Controllers\Empresa\DocumentoController::class, 'finalizar']);
    Route::post('documentos/{id}/baixa-financeira', [\App\Http\Controllers\Empresa\DocumentoController::class, 'baixaFinanceira']);
    Route::apiResource('documentos', \App\Http\Controllers\Empresa\DocumentoController::class);
    Route::post('documentos/{documento}/upload', [\App\Http\Controllers\Empresa\DocumentoController::class, 'uploadArquivo']);
    Route::get('documentos/{documento}/conteudo', [\App\Http\Controllers\Empresa\DocumentoController::class, 'getConteudoHtml']);
    Route::put('documentos/{documento}/conteudo', [\App\Http\Controllers\Empresa\DocumentoController::class, 'salvarConteudo']);
    Route::post('documentos/preview-html', [\App\Http\Controllers\Empresa\DocumentoController::class, 'previewFromHtml']);
    Route::post('documentos/{id}/status', [\App\Http\Controllers\Empresa\DocumentoController::class, 'alterarStatus']);
    Route::post('documentos/{documento}/aditivo', [\App\Http\Controllers\Empresa\DocumentoController::class, 'gerarAditivo']);
    Route::get('documentos/{documento}/download', [\App\Http\Controllers\Empresa\DocumentoController::class, 'download']);
    Route::get('documentos/{documento}/variaveis-pendentes', [\App\Http\Controllers\Empresa\DocumentoController::class, 'variaveisPendentes']);
    // IA que le e busca dentro dos documentos, fatia C ("perguntar a um
    // documento" -- spec 2026-09-22-ia-busca-em-documentos.md). Controller
    // proprio (DocumentoPerguntaController), separado de DocumentoController.
    Route::get('documentos/{id}/texto-status', [\App\Http\Controllers\Empresa\DocumentoPerguntaController::class, 'status']);
    Route::post('documentos/{id}/perguntar', [\App\Http\Controllers\Empresa\DocumentoPerguntaController::class, 'perguntar']);
    Route::post('documentos/{documento}/notificacoes-extrajudiciais', [\App\Http\Controllers\Empresa\NotificacaoExtrajudicialController::class, 'store']);
    Route::get('notificacoes-extrajudiciais', [\App\Http\Controllers\Empresa\NotificacaoExtrajudicialController::class, 'index']);
    Route::get('notificacoes-extrajudiciais/dashboard', [\App\Http\Controllers\Empresa\NotificacaoExtrajudicialController::class, 'dashboard']);
    // O seletor de responsavel da tela de Detalhes. Antes de `{notificacao}`:
    // URIs sao casadas na ordem de registro, e a rota literal precisa vir
    // primeiro -- senao `responsaveis` chegaria em `show` como id.
    Route::get('notificacoes-extrajudiciais/responsaveis', [\App\Http\Controllers\Empresa\NotificacaoExtrajudicialController::class, 'responsaveis']);
    // Exportacao e download em lote: rotas literais, pela mesma razao que
    // `responsaveis` -- antes de `{notificacao}`, senao o parametro as captura
    // e "exportar-pdf" chega ao `show` como id.
    Route::get('notificacoes-extrajudiciais/exportar-pdf', [\App\Http\Controllers\Empresa\NotificacaoExtrajudicialController::class, 'exportarPdf']);
    Route::post('notificacoes-extrajudiciais/download-lote', [\App\Http\Controllers\Empresa\NotificacaoExtrajudicialController::class, 'downloadLote']);
    Route::get('notificacoes-extrajudiciais/{notificacao}', [\App\Http\Controllers\Empresa\NotificacaoExtrajudicialController::class, 'show']);
    Route::delete('notificacoes-extrajudiciais/{notificacao}', [\App\Http\Controllers\Empresa\NotificacaoExtrajudicialController::class, 'destroy']);
    Route::post('notificacoes-extrajudiciais/{notificacao}/retorno', [\App\Http\Controllers\Empresa\NotificacaoExtrajudicialController::class, 'registrarRetorno']);
    Route::post('notificacoes-extrajudiciais/{notificacao}/cumprimento', [\App\Http\Controllers\Empresa\NotificacaoExtrajudicialController::class, 'registrarCumprimento']);
    Route::post('notificacoes-extrajudiciais/{notificacao}/reenviar', [\App\Http\Controllers\Empresa\NotificacaoExtrajudicialController::class, 'reenviar']);
    Route::post('notificacoes-extrajudiciais/{notificacao}/encerrar', [\App\Http\Controllers\Empresa\NotificacaoExtrajudicialController::class, 'encerrar']);
    Route::put('notificacoes-extrajudiciais/{notificacao}/responsavel', [\App\Http\Controllers\Empresa\NotificacaoExtrajudicialController::class, 'atribuirResponsavel']);
    Route::post('notificacoes-extrajudiciais/{notificacao}/anexos', [\App\Http\Controllers\Empresa\NotificacaoExtrajudicialController::class, 'anexar']);
    Route::get('notificacoes-extrajudiciais/{notificacao}/anexos/{anexo}/download', [\App\Http\Controllers\Empresa\NotificacaoExtrajudicialController::class, 'baixarAnexo']);
    Route::delete('notificacoes-extrajudiciais/{notificacao}/anexos/{anexo}', [\App\Http\Controllers\Empresa\NotificacaoExtrajudicialController::class, 'removerAnexo']);
    Route::get('documentos/{documento}/baixar/{formato}', [\App\Http\Controllers\Empresa\DocumentoController::class, 'downloadFormato']);
    Route::post('documentos/download-lote', [\App\Http\Controllers\Empresa\DocumentoController::class, 'downloadLote']);
    Route::get('documentos/{documento}/conteudo-edicao-texto', [\App\Http\Controllers\Empresa\DocumentoController::class, 'conteudoEdicaoTexto']);
    Route::put('documentos/{documento}/salvar-docx-texto', [\App\Http\Controllers\Empresa\DocumentoController::class, 'salvarDocxTexto']);
    Route::get('documentos/{documento}/download-assinado', [\App\Http\Controllers\Empresa\DocumentoController::class, 'downloadAssinado']);
    Route::get('documentos/{documento}/preview-assinado', [\App\Http\Controllers\Empresa\DocumentoController::class, 'previewAssinado']);
    Route::get('documentos/{documento}/prepare-assinado-temp', [\App\Http\Controllers\Empresa\DocumentoController::class, 'prepareAssinadoTemp']);
    Route::post('documentos/{documento}/mover-pasta', [\App\Http\Controllers\Empresa\DocumentoController::class, 'moverPasta']);
    Route::post('documentos/{documento}/vincular', [\App\Http\Controllers\Empresa\DocumentoController::class, 'vincular']);
    Route::delete('documentos/{documento}/vincular/{vinculo}', [\App\Http\Controllers\Empresa\DocumentoController::class, 'desvincular']);
    Route::get('documentos/{documento}/disponiveis-vincular', [\App\Http\Controllers\Empresa\DocumentoController::class, 'documentosDisponiveisVincular']);
    Route::get('documentos-status-options', [\App\Http\Controllers\Empresa\DocumentoController::class, 'getStatusOptions']);

    // Obrigações - Documentos (unified)
    Route::get('obrigacoes', [\App\Http\Controllers\Empresa\ObrigacaoController::class, 'indexEmpresa']);
    // Antes de qualquer obrigacoes/{obrigacao}: URIs diferentes sao casadas
    // na ordem de registro, entao a rota literal precisa vir primeiro.
    Route::get('obrigacoes/destinatarios', [\App\Http\Controllers\Empresa\ObrigacaoController::class, 'destinatarios']);
    Route::get('documentos/{documento}/obrigacoes', [\App\Http\Controllers\Empresa\ObrigacaoController::class, 'indexDocumento']);
    Route::post('documentos/{documento}/obrigacoes', [\App\Http\Controllers\Empresa\ObrigacaoController::class, 'storeDocumento']);

    // Obrigações - CRUD genérico
    Route::put('obrigacoes/{obrigacao}', [\App\Http\Controllers\Empresa\ObrigacaoController::class, 'update']);
    Route::post('obrigacoes/{obrigacao}/concluir', [\App\Http\Controllers\Empresa\ObrigacaoController::class, 'concluir']);
    Route::delete('obrigacoes/{obrigacao}', [\App\Http\Controllers\Empresa\ObrigacaoController::class, 'destroy']);

    // Habilidades disponíveis
    Route::get('habilidades', [\App\Http\Controllers\Admin\HabilidadeController::class, 'index']);

    // Módulo de Riscos (IR-NJ)
    Route::prefix('riscos')->group(function () {
        Route::get('score', [\App\Http\Controllers\Empresa\RiscoController::class, 'score']);
        Route::get('detalhes', [\App\Http\Controllers\Empresa\RiscoController::class, 'detalhes']);
        Route::get('alertas', [\App\Http\Controllers\Empresa\RiscoController::class, 'alertas']);
    });

    // Módulo Societário (fatia A) — habilidades societario.*, módulo de plano
    // `societario`. A empresa é a do contexto (`empresa.contexto`); toda query
    // do controller é escopada por ela e id alheio devolve 404.
    //
    // `whereNumber` em TODO parâmetro do módulo, de uma vez: os controllers
    // recebem `int $id`, e um id não numérico na URL (`atos/abc`) estouraria um
    // TypeError — 500 — antes de qualquer consulta. Com a restrição a rota
    // simplesmente não casa e o Laravel devolve 404, que é a resposta certa
    // para "esse id não existe". Rota nova do módulo com parâmetro novo entra
    // nesta lista.
    Route::prefix('societario')->whereNumber([
        'sociedade', 'participacao', 'administracao', 'ato',
        'documento', 'alteracao', 'versao', 'parte',
        // Fatia B: a obrigacao societaria e os itens do seu checklist.
        'obrigacao', 'item',
        // Fatia C: a geracao de alteracao/ata com IA.
        'geracao',
    ])->group(function () {
        // Catalogo de documentos societarios (fatia C, C5, §16.2): a fonte
        // unica que C1 e C4 consomem, agora tambem por API -- sem
        // `prompt_base`, que e conteudo interno da geracao.
        Route::get('catalogo-documentos', [\App\Http\Controllers\Empresa\Societario\CatalogoController::class, 'documentos']);

        Route::get('visao-geral', [\App\Http\Controllers\Empresa\Societario\SociedadeController::class, 'visaoGeral']);
        Route::get('sociedades/{sociedade}/ficha', [\App\Http\Controllers\Empresa\Societario\SociedadeController::class, 'ficha']);
        Route::get('sociedades', [\App\Http\Controllers\Empresa\Societario\SociedadeController::class, 'index']);
        Route::post('sociedades', [\App\Http\Controllers\Empresa\Societario\SociedadeController::class, 'store']);
        Route::get('sociedades/{sociedade}', [\App\Http\Controllers\Empresa\Societario\SociedadeController::class, 'show']);
        Route::put('sociedades/{sociedade}', [\App\Http\Controllers\Empresa\Societario\SociedadeController::class, 'update']);
        Route::delete('sociedades/{sociedade}', [\App\Http\Controllers\Empresa\Societario\SociedadeController::class, 'destroy']);

        // Quadro societário e administração: registros TEMPORAIS. Encerrar tem
        // rota própria porque não é edição — é datar o fim de um período, e é o
        // único caminho para `status = encerrada`. `?historico=1` inclui os
        // encerrados; `posicao?data=` reconstrói a sociedade numa data passada.
        Route::get('sociedades/{sociedade}/posicao', [\App\Http\Controllers\Empresa\Societario\ParticipacaoController::class, 'posicao']);

        Route::get('sociedades/{sociedade}/participacoes', [\App\Http\Controllers\Empresa\Societario\ParticipacaoController::class, 'index']);
        Route::post('sociedades/{sociedade}/participacoes', [\App\Http\Controllers\Empresa\Societario\ParticipacaoController::class, 'store']);
        Route::put('participacoes/{participacao}', [\App\Http\Controllers\Empresa\Societario\ParticipacaoController::class, 'update']);
        Route::delete('participacoes/{participacao}', [\App\Http\Controllers\Empresa\Societario\ParticipacaoController::class, 'destroy']);
        Route::post('participacoes/{participacao}/encerrar', [\App\Http\Controllers\Empresa\Societario\ParticipacaoController::class, 'encerrar']);

        Route::get('sociedades/{sociedade}/administracoes', [\App\Http\Controllers\Empresa\Societario\AdministracaoController::class, 'index']);
        Route::post('sociedades/{sociedade}/administracoes', [\App\Http\Controllers\Empresa\Societario\AdministracaoController::class, 'store']);
        Route::put('administracoes/{administracao}', [\App\Http\Controllers\Empresa\Societario\AdministracaoController::class, 'update']);
        Route::delete('administracoes/{administracao}', [\App\Http\Controllers\Empresa\Societario\AdministracaoController::class, 'destroy']);
        Route::post('administracoes/{administracao}/encerrar', [\App\Http\Controllers\Empresa\Societario\AdministracaoController::class, 'encerrar']);

        // Atos societarios: a unidade de mudanca da sociedade. O workflow anda
        // um passo por vez (`transicao`); `concluido` NAO e alcancavel por aqui
        // -- quem conclui e a validacao do registro. Cancelar tem rota propria
        // porque exige motivo e fecha o ato para sempre.
        Route::get('sociedades/{sociedade}/atos', [\App\Http\Controllers\Empresa\Societario\AtoController::class, 'index']);
        Route::post('sociedades/{sociedade}/atos', [\App\Http\Controllers\Empresa\Societario\AtoController::class, 'store']);
        Route::get('atos/{ato}', [\App\Http\Controllers\Empresa\Societario\AtoController::class, 'show']);
        Route::put('atos/{ato}', [\App\Http\Controllers\Empresa\Societario\AtoController::class, 'update']);
        Route::post('atos/{ato}/transicao', [\App\Http\Controllers\Empresa\Societario\AtoController::class, 'transicao']);
        Route::post('atos/{ato}/cancelar', [\App\Http\Controllers\Empresa\Societario\AtoController::class, 'cancelar']);
        Route::delete('atos/{ato}', [\App\Http\Controllers\Empresa\Societario\AtoController::class, 'destroy']);

        // Documentos do ato, por papel. `minuta` nao entra por upload: ela e um
        // Documento do modulo Documentos, vinculado pela rota propria.
        Route::post('atos/{ato}/documentos', [\App\Http\Controllers\Empresa\Societario\AtoDocumentoController::class, 'store']);
        Route::post('atos/{ato}/minuta', [\App\Http\Controllers\Empresa\Societario\AtoDocumentoController::class, 'minuta']);
        Route::get('atos/{ato}/documentos/{documento}/download', [\App\Http\Controllers\Empresa\Societario\AtoDocumentoController::class, 'download']);
        Route::delete('atos/{ato}/documentos/{documento}', [\App\Http\Controllers\Empresa\Societario\AtoDocumentoController::class, 'destroy']);

        // Alteracoes estruturadas: o que o ato muda, em forma de dados. E o
        // que a validacao le para mexer no quadro -- por isso o conteudo e
        // conferido no cadastro, e nada muda depois de aplicado.
        Route::get('atos/{ato}/alteracoes', [\App\Http\Controllers\Empresa\Societario\AlteracaoController::class, 'index']);
        Route::post('atos/{ato}/alteracoes', [\App\Http\Controllers\Empresa\Societario\AlteracaoController::class, 'store']);
        Route::put('alteracoes/{alteracao}', [\App\Http\Controllers\Empresa\Societario\AlteracaoController::class, 'update']);
        Route::delete('alteracoes/{alteracao}', [\App\Http\Controllers\Empresa\Societario\AlteracaoController::class, 'destroy']);

        // A validacao do registro (secao 15): a UNICA acao que muda a posicao
        // societaria oficial a partir de um ato. Habilidade propria.
        Route::post('atos/{ato}/validar', [\App\Http\Controllers\Empresa\Societario\AtoController::class, 'validar']);

        // Conferencia do registrado x minuta (fatia C, C3): a IA aponta
        // divergencias, so para aviso -- nunca muda status nem versao.
        // Habilidade `societario.editar`, mesma de anexar documento.
        Route::post('atos/{ato}/conferir', [\App\Http\Controllers\Empresa\Societario\AtoController::class, 'conferir']);

        // Versoes societarias: leitura. Quem cria versao e a validacao.
        Route::get('sociedades/{sociedade}/versoes', [\App\Http\Controllers\Empresa\Societario\VersaoController::class, 'index']);
        Route::get('versoes/{versao}', [\App\Http\Controllers\Empresa\Societario\VersaoController::class, 'show']);

        // Geracao de alteracao/ata com IA (fatia C, C1): a IA PROPOE (grava em
        // ato_geracoes_ia), nunca escreve posicao societaria. So `aprovar`
        // cria o ato -- pelo mesmo caminho do cadastro manual.
        Route::post('sociedades/{sociedade}/geracoes', [\App\Http\Controllers\Empresa\Societario\GeracaoIaController::class, 'store']);
        Route::get('geracoes/{geracao}', [\App\Http\Controllers\Empresa\Societario\GeracaoIaController::class, 'show']);
        Route::post('geracoes/{geracao}/aprovar', [\App\Http\Controllers\Empresa\Societario\GeracaoIaController::class, 'aprovar']);
        Route::post('geracoes/{geracao}/regenerar', [\App\Http\Controllers\Empresa\Societario\GeracaoIaController::class, 'regenerar']);

        // Obrigacoes societarias (fatia B): o compromisso com prazo da
        // sociedade. A listagem da empresa inteira e a tela principal da aba;
        // `?calendario=AAAA-MM` troca a pagina pelo mes agrupado por dia.
        //
        // Estado NAO entra por PUT: `status` anda entre pendente e em
        // andamento, `concluir` cobra o checklist (ou motivo) e `cancelar`
        // cobra motivo -- cada um com a sua guarda e o seu evento. O
        // responsavel tem rota propria porque e a unica escrita que uma
        // obrigacao ja encerrada ainda aceita.
        Route::get('obrigacoes', [\App\Http\Controllers\Empresa\Societario\ObrigacaoController::class, 'index']);
        // O seletor de responsavel: quem pode cuidar do societario da empresa.
        // Fica antes de `obrigacoes/{obrigacao}` so por higiene -- `responsaveis`
        // nao e sub-rota da obrigacao, e um recurso proprio da tela.
        Route::get('responsaveis', [\App\Http\Controllers\Empresa\Societario\ObrigacaoController::class, 'responsaveis']);
        Route::get('sociedades/{sociedade}/obrigacoes', [\App\Http\Controllers\Empresa\Societario\ObrigacaoController::class, 'indexSociedade']);
        Route::post('sociedades/{sociedade}/obrigacoes', [\App\Http\Controllers\Empresa\Societario\ObrigacaoController::class, 'store']);
        Route::get('obrigacoes/{obrigacao}', [\App\Http\Controllers\Empresa\Societario\ObrigacaoController::class, 'show']);
        Route::put('obrigacoes/{obrigacao}', [\App\Http\Controllers\Empresa\Societario\ObrigacaoController::class, 'update']);
        Route::post('obrigacoes/{obrigacao}/status', [\App\Http\Controllers\Empresa\Societario\ObrigacaoController::class, 'status']);
        Route::post('obrigacoes/{obrigacao}/concluir', [\App\Http\Controllers\Empresa\Societario\ObrigacaoController::class, 'concluir']);
        Route::post('obrigacoes/{obrigacao}/cancelar', [\App\Http\Controllers\Empresa\Societario\ObrigacaoController::class, 'cancelar']);
        Route::put('obrigacoes/{obrigacao}/responsavel', [\App\Http\Controllers\Empresa\Societario\ObrigacaoController::class, 'responsavel']);

        // Atas a partir da obrigacao (fatia C, C4, §17, criterio 13): o
        // documento nasce ja sabendo sociedade, socios, capital e
        // administracao -- so pede a deliberacao. Gate `gerar_documentos`,
        // igual a geracao da tarefa 3.
        Route::get('obrigacoes/{obrigacao}/documentos-disponiveis', [\App\Http\Controllers\Empresa\Societario\ObrigacaoController::class, 'documentosDisponiveis']);
        Route::post('obrigacoes/{obrigacao}/gerar-documentos', [\App\Http\Controllers\Empresa\Societario\ObrigacaoController::class, 'gerarDocumentos']);

        // Checklist da obrigacao. `ordem` antes de `{item}`: URIs sao casadas
        // na ordem de registro, e a rota literal precisa vir primeiro.
        Route::post('obrigacoes/{obrigacao}/checklist', [\App\Http\Controllers\Empresa\Societario\ObrigacaoChecklistController::class, 'store']);
        Route::put('obrigacoes/{obrigacao}/checklist/ordem', [\App\Http\Controllers\Empresa\Societario\ObrigacaoChecklistController::class, 'ordem']);
        Route::put('obrigacoes/{obrigacao}/checklist/{item}', [\App\Http\Controllers\Empresa\Societario\ObrigacaoChecklistController::class, 'update']);
        Route::delete('obrigacoes/{obrigacao}/checklist/{item}', [\App\Http\Controllers\Empresa\Societario\ObrigacaoChecklistController::class, 'destroy']);
        Route::post('obrigacoes/{obrigacao}/checklist/{item}/toggle', [\App\Http\Controllers\Empresa\Societario\ObrigacaoChecklistController::class, 'toggle']);

        // Documentos da obrigacao: VINCULO, nao upload. `{documento}` aqui e o
        // id do vinculo -- desvincular nunca apaga o arquivo.
        Route::post('obrigacoes/{obrigacao}/documentos', [\App\Http\Controllers\Empresa\Societario\ObrigacaoDocumentoController::class, 'store']);
        Route::delete('obrigacoes/{obrigacao}/documentos/{documento}', [\App\Http\Controllers\Empresa\Societario\ObrigacaoDocumentoController::class, 'destroy']);

        // Regras societarias (fatia B, secao 9): o estatuto operacional da
        // sociedade -- 1:1, por isso PUT e upsert e nao ha POST de criacao.
        // Salvar TAMBEM roda o motor: configurar a regra e ter de esperar a
        // madrugada para ver a primeira obrigacao seria a tela nao funcionar.
        // `previa` nao grava nada, entao pede so `visualizar`.
        Route::get('sociedades/{sociedade}/regras', [\App\Http\Controllers\Empresa\Societario\RegraController::class, 'show']);
        Route::put('sociedades/{sociedade}/regras', [\App\Http\Controllers\Empresa\Societario\RegraController::class, 'update']);
        Route::get('sociedades/{sociedade}/regras/previa', [\App\Http\Controllers\Empresa\Societario\RegraController::class, 'previa']);
        Route::post('sociedades/{sociedade}/regras/gerar', [\App\Http\Controllers\Empresa\Societario\RegraController::class, 'gerar']);

        // Organograma (secao 10): o grafo de participacoes numa data, com a
        // indireta calculada no servidor. `data` e `raiz` sao query string --
        // o `whereNumber` do grupo so alcanca parametro de rota, entao quem
        // valida `raiz` e o controller.
        Route::get('organograma', [\App\Http\Controllers\Empresa\Societario\OrganogramaController::class, 'index']);

        // Pessoas (secao 7): leitura da base unica, que E a tabela `partes`.
        // Os papeis sao DERIVADOS das relacoes vigentes -- nao ha o que
        // escrever aqui, so cruzar.
        Route::get('pessoas', [\App\Http\Controllers\Empresa\Societario\PessoaController::class, 'index']);
        Route::get('pessoas/{parte}', [\App\Http\Controllers\Empresa\Societario\PessoaController::class, 'show']);
    });

    // Integração ClickSign
    Route::prefix('clicksign')->group(function () {
        Route::get('config', [\App\Http\Controllers\Empresa\ClickSignController::class, 'getConfig']);
        Route::post('config', [\App\Http\Controllers\Empresa\ClickSignController::class, 'saveConfig']);
        Route::post('testar', [\App\Http\Controllers\Empresa\ClickSignController::class, 'testarConexao']);
    });

    // Integração ZapSign
    Route::prefix('zapsign')->group(function () {
        Route::get('config', [\App\Http\Controllers\Empresa\ZapSignController::class, 'getConfig']);
        Route::post('config', [\App\Http\Controllers\Empresa\ZapSignController::class, 'saveConfig']);
        Route::post('testar', [\App\Http\Controllers\Empresa\ZapSignController::class, 'testarConexao']);
        Route::post('enviar', [\App\Http\Controllers\Empresa\ZapSignController::class, 'enviarParaAssinatura']);
    });

    // Integração DocuSign
    Route::prefix('docusign')->group(function () {
        Route::get('config', [\App\Http\Controllers\Empresa\DocuSignController::class, 'getConfig']);
        Route::post('config', [\App\Http\Controllers\Empresa\DocuSignController::class, 'saveConfig']);
        Route::post('testar', [\App\Http\Controllers\Empresa\DocuSignController::class, 'testarConexao']);
        Route::post('enviar', [\App\Http\Controllers\Empresa\DocuSignController::class, 'enviarParaAssinatura']);
    });

    // Integração GreenSign — envio avulso de documento por e-mail com AR digital
    Route::prefix('greensign')->group(function () {
        Route::get('disponivel', [\App\Http\Controllers\Empresa\GreenSignController::class, 'disponivel']);
        Route::post('documentos/{id}/enviar-ar', [\App\Http\Controllers\Empresa\GreenSignController::class, 'enviarAr'])
            ->middleware('email.verificado');
        Route::get('documentos/{id}/ar-digital', [\App\Http\Controllers\Empresa\GreenSignController::class, 'listarEnvios']);
        Route::post('documentos/{id}/ar-digital/{envioId}/atualizar', [\App\Http\Controllers\Empresa\GreenSignController::class, 'atualizarStatus']);
        Route::post('documentos/{id}/ar-digital/{envioId}/laudo', [\App\Http\Controllers\Empresa\GreenSignController::class, 'baixarLaudo']);
        Route::get('documentos/{id}/ar-digital/{envioId}/laudo/arquivo', [\App\Http\Controllers\Empresa\GreenSignController::class, 'baixarLaudoArquivo']);
        Route::get('documentos/{id}/ar-digital/{envioId}/laudo/onlyoffice-config', [\App\Http\Controllers\Empresa\GreenSignController::class, 'laudoOnlyofficeConfig']);
    });

    // Assinatura de documentos
    // Listagem dos provedores configurados+ativos da empresa
    Route::get('assinadores', [\App\Http\Controllers\Empresa\DocumentoController::class, 'assinadoresDisponiveis']);
    // Lista sugerida de signatarios (partes + conjuges com ancora) pro modal "Enviar para Assinatura Digital"
    Route::get('documentos/{id}/signatarios-sugeridos', [\App\Http\Controllers\Empresa\DocumentoController::class, 'signatariosSugeridos']);
    // Endpoint unificado: roteia para clicksign|zapsign|docusign + multi-doc
    Route::post('documentos/enviar-assinatura-multi', [\App\Http\Controllers\Empresa\DocumentoController::class, 'enviarAssinaturaMulti'])
        ->middleware('email.verificado');
    Route::post('documentos/{id}/cancelar-assinatura-multi', [\App\Http\Controllers\Empresa\DocumentoController::class, 'cancelarAssinaturaMulti']);
    Route::post('documentos/{id}/reenviar-notificacao-multi', [\App\Http\Controllers\Empresa\DocumentoController::class, 'reenviarNotificacaoMulti']);
    Route::get('documentos/{id}/atualizar-status-multi', [\App\Http\Controllers\Empresa\DocumentoController::class, 'atualizarStatusMulti']);
    Route::post('documentos/enviar-assinatura-lote', [\App\Http\Controllers\Empresa\ClickSignController::class, 'enviarLoteParaAssinatura'])
        ->middleware('email.verificado');
    Route::post('documentos/{id}/enviar-assinatura', [\App\Http\Controllers\Empresa\ClickSignController::class, 'enviarParaAssinatura'])
        ->middleware('email.verificado');
    Route::get('documentos/{id}/status-assinatura', [\App\Http\Controllers\Empresa\ClickSignController::class, 'statusAssinatura']);
    Route::post('documentos/{id}/converter-pdf', [\App\Http\Controllers\Empresa\ClickSignController::class, 'converterParaPdf']);
    Route::get('documentos/{id}/pdf', [\App\Http\Controllers\Empresa\ClickSignController::class, 'servirPdf']);
    Route::get('documentos/{id}/eventos-assinatura', [\App\Http\Controllers\Empresa\ClickSignController::class, 'eventosAssinatura']);
    Route::post('documentos/{id}/cancelar-assinatura', [\App\Http\Controllers\Empresa\ClickSignController::class, 'cancelarAssinatura']);
    Route::post('documentos/{id}/reenviar-notificacao', [\App\Http\Controllers\Empresa\ClickSignController::class, 'reenviarNotificacao']);

    // OnlyOffice — config do editor (autenticado)
    Route::get('documentos/{id}/onlyoffice-config', [\App\Http\Controllers\Empresa\OnlyOfficeController::class, 'config']);
    Route::get('modelos/{id}/onlyoffice-config', [\App\Http\Controllers\Empresa\OnlyOfficeController::class, 'configModelo']);

    // Tickets Empresa
    Route::get('tickets', [\App\Http\Controllers\Empresa\TicketController::class, 'index']);
    Route::get('tickets/setores', [\App\Http\Controllers\Empresa\TicketController::class, 'setores']);
    Route::post('tickets', [\App\Http\Controllers\Empresa\TicketController::class, 'store']);
    Route::get('tickets/{id}', [\App\Http\Controllers\Empresa\TicketController::class, 'show']);
    Route::post('tickets/{id}/responder', [\App\Http\Controllers\Empresa\TicketController::class, 'responder']);
    Route::put('tickets/mensagens/{mensagemId}', [\App\Http\Controllers\Empresa\TicketController::class, 'editarMensagem']);
    Route::delete('tickets/mensagens/{mensagemId}', [\App\Http\Controllers\Empresa\TicketController::class, 'excluirMensagem']);
    Route::delete('tickets/{id}', [\App\Http\Controllers\Empresa\TicketController::class, 'destroy']);

    // Notificações Empresa
    Route::get('notificacoes', [\App\Http\Controllers\Empresa\NotificacaoController::class, 'index']);
    Route::put('notificacoes/marcar-todas-lidas', [\App\Http\Controllers\Empresa\NotificacaoController::class, 'marcarTodasLidas']);
    Route::put('notificacoes/{id}/lida', [\App\Http\Controllers\Empresa\NotificacaoController::class, 'marcarLida']);
    Route::delete('notificacoes/limpar', [\App\Http\Controllers\Empresa\NotificacaoController::class, 'excluirTodas']);
    Route::delete('notificacoes/{id}', [\App\Http\Controllers\Empresa\NotificacaoController::class, 'excluir']);

    // Templates de Email
    Route::get('email-templates', [\App\Http\Controllers\Empresa\EmailTemplateController::class, 'index']);
    Route::post('email-templates', [\App\Http\Controllers\Empresa\EmailTemplateController::class, 'store']);
    Route::delete('email-templates/{tipo}/restaurar', [\App\Http\Controllers\Empresa\EmailTemplateController::class, 'restaurarPadrao']);
    Route::post('email-templates/preview', [\App\Http\Controllers\Empresa\EmailTemplateController::class, 'preview']);
});
