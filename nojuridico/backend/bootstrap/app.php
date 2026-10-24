<?php

use App\Exceptions\CreditosIaEsgotadosException;
use App\Exceptions\DataRegistroFuturaException;
use App\Exceptions\DataRegistroRetroativaException;
use App\Exceptions\QuadroNaoFechaException;
use App\Services\Societario\QuadroService;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Validation\ValidationException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__ . '/../routes/web.php',
        api: __DIR__ . '/../routes/api.php',
        commands: __DIR__ . '/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'admin' => \App\Http\Middleware\AdminMiddleware::class,
            'empresa' => \App\Http\Middleware\EmpresaMiddleware::class,
            'email.verificado' => \App\Http\Middleware\EmailVerificadoMiddleware::class,
            'empresa.contexto' => \App\Http\Middleware\EmpresaContextoMiddleware::class,
        ]);

        // Força requisições API a sempre esperar JSON
        $middleware->api(prepend: [
            \App\Http\Middleware\ForceJsonResponse::class,
        ]);

        // Nao trimar strings na rota de edicao de texto do .docx — espacos
        // no comeco/fim das runs sao significativos para preservar formatacao.
        $middleware->trimStrings(except: [
            fn (Request $request) => $request->is('api/empresa/documentos/*/salvar-docx-texto'),
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $ehApi = fn (Request $request) => $request->is('api/*') || $request->expectsJson();

        // Garante que ValidationException retorna JSON para requisições API.
        //
        // A mensagem do Laravel junta a primeira falha com um sufixo em ingles
        // ("(and 2 more errors)") montado com string fixa, fora do sistema de
        // traducao — as mensagens em si ja vem de lang/pt_BR/validation.php.
        $exceptions->render(function (ValidationException $e, Request $request) use ($ehApi) {
            if (!$ehApi($request)) {
                return null;
            }

            $erros = $e->errors();
            $primeira = (string) collect($erros)->flatten()->first();
            $restantes = max(0, collect($erros)->flatten()->count() - 1);

            $mensagem = $restantes > 0
                ? $primeira . ' (e mais ' . $restantes . ($restantes === 1 ? ' erro)' : ' erros)')
                : $primeira;

            return response()->json([
                'message' => $mensagem ?: 'Dados inválidos.',
                'errors' => $erros,
            ], 422);
        });

        // As tres excecoes abaixo carregam texto fixo em ingles no proprio
        // construtor do framework, entao nao passam por lang/. A traducao
        // precisa acontecer aqui, na renderizacao.

        // "Unauthenticated."
        $exceptions->render(function (AuthenticationException $e, Request $request) use ($ehApi) {
            if (!$ehApi($request)) {
                return null;
            }

            return response()->json([
                'message' => 'Sessão expirada ou inexistente. Entre novamente.',
                'codigo' => 'nao_autenticado',
            ], 401);
        });

        // "This action is unauthorized."
        $exceptions->render(function (AuthorizationException $e, Request $request) use ($ehApi) {
            if (!$ehApi($request)) {
                return null;
            }

            return response()->json([
                'message' => 'Você não tem permissão para esta ação.',
                'codigo' => 'sem_permissao',
            ], 403);
        });

        // "Too Many Attempts."
        $exceptions->render(function (ThrottleRequestsException $e, Request $request) use ($ehApi) {
            if (!$ehApi($request)) {
                return null;
            }

            $segundos = (int) ($e->getHeaders()['Retry-After'] ?? 60);
            $minutos = (int) ceil($segundos / 60);
            $quando = $segundos <= 90
                ? "{$segundos} segundos"
                : "{$minutos} minuto" . ($minutos === 1 ? '' : 's');

            return response()->json([
                'message' => "Muitas tentativas seguidas. Aguarde {$quando} e tente de novo.",
                'codigo' => 'muitas_tentativas',
                'segundos_restantes' => $segundos,
            ], 429, $e->getHeaders());
        });

        // Sem saldo (ou plano sem IA): recusa antes de gastar com o provedor.
        // 429 do provedor de IA: limite por minuto (passa em segundos) ou
        // conta da chave sem saldo -- ver ProvedorIaLimiteException.
        $exceptions->render(function (\App\Exceptions\ProvedorIaLimiteException $e, Request $request) use ($ehApi) {
            if (!$ehApi($request)) {
                return null;
            }

            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
                'codigo' => $e->semSaldo ? 'ia_provedor_sem_saldo' : 'ia_limite_provedor',
                'tentar_em_segundos' => $e->tentarEmSegundos,
            ], $e->semSaldo ? 503 : 429, $e->tentarEmSegundos ? ['Retry-After' => (string) $e->tentarEmSegundos] : []);
        });

        $exceptions->render(function (CreditosIaEsgotadosException $e, Request $request) use ($ehApi) {
            if (!$ehApi($request)) {
                return null;
            }

            return response()->json([
                'message' => $e->getMessage(),
                'codigo' => $e->planoSemIa ? 'plano_sem_ia' : 'creditos_esgotados',
                'saldo' => $e->saldo,
                'custo_da_acao' => $e->custoDaAcao,
                'renova_em' => $e->renovaEm,
            ], 402);
        });

        // Validação de ato societário abortada porque o quadro resultante não
        // fecha em 100% (§15). A transação já voltou atrás; o que o usuário
        // precisa saber é QUANTO deu, para achar a linha que falta.
        $exceptions->render(function (QuadroNaoFechaException $e, Request $request) use ($ehApi) {
            if (!$ehApi($request)) {
                return null;
            }

            return response()->json([
                'message' => $e->getMessage(),
                'erro' => 'quadro_nao_fecha',
                'codigo' => 'quadro_nao_fecha',
                'soma' => QuadroService::formatarSoma($e->soma),
            ], 422);
        });

        // Validação de ato societário abortada porque a data de registro é
        // anterior ao início da versão vigente (§15). Devolve a data da versão
        // para a tela poder dizer "este ato é de 2024, mas a V2 vale desde
        // 2025" em vez de só "data inválida".
        $exceptions->render(function (DataRegistroRetroativaException $e, Request $request) use ($ehApi) {
            if (!$ehApi($request)) {
                return null;
            }

            return response()->json([
                'message' => $e->getMessage(),
                'erro' => 'data_registro_retroativa',
                'codigo' => 'data_registro_retroativa',
                'vigente_desde' => $e->vigenteDesde,
                'versao_numero' => $e->versaoNumero,
            ], 422);
        });

        // Validação de ato societário abortada porque a data de registro está
        // no futuro (§15). É o eixo simétrico da retroativa: um ano digitado
        // errado gravaria a versão vigente a partir de uma data que ainda não
        // chegou e trancaria todos os atos seguintes da sociedade.
        $exceptions->render(function (DataRegistroFuturaException $e, Request $request) use ($ehApi) {
            if (!$ehApi($request)) {
                return null;
            }

            return response()->json([
                'message' => $e->getMessage(),
                'erro' => 'data_registro_futura',
                'codigo' => 'data_registro_futura',
                'data_registro' => $e->dataRegistro,
                'hoje' => $e->hoje,
            ], 422);
        });

        // "No query results for model [...]" — vaza nome de classe e id.
        $exceptions->render(function (ModelNotFoundException $e, Request $request) use ($ehApi) {
            if (!$ehApi($request)) {
                return null;
            }

            return response()->json([
                'message' => 'Registro não encontrado.',
                'codigo' => 'nao_encontrado',
            ], 404);
        });

        $exceptions->render(function (NotFoundHttpException $e, Request $request) use ($ehApi) {
            if (!$ehApi($request)) {
                return null;
            }

            return response()->json([
                'message' => 'Endereço não encontrado.',
                'codigo' => 'nao_encontrado',
            ], 404);
        });

        $exceptions->render(function (MethodNotAllowedHttpException $e, Request $request) use ($ehApi) {
            if (!$ehApi($request)) {
                return null;
            }

            return response()->json([
                'message' => 'Método não permitido para este endereço.',
                'codigo' => 'metodo_nao_permitido',
            ], 405);
        });
    })->create();
