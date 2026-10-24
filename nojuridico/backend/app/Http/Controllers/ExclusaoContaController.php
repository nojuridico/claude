<?php

namespace App\Http\Controllers;

use App\Services\AnonimizacaoService;
use App\Services\ExclusaoContaService;
use App\Services\LoginThrottleService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

/**
 * Exclusão da própria conta (LGPD). Rota destrutiva e irreversível — daí a
 * confirmação em duas etapas e o throttle nos dois passos.
 */
class ExclusaoContaController extends Controller
{
    /**
     * O que o usuário precisa saber antes de decidir, e se ele pode prosseguir.
     */
    public function situacao(Request $request)
    {
        $user = $request->user();

        return response()->json([
            'tem_senha' => $user->password !== null,
            'motivo_de_bloqueio' => AnonimizacaoService::motivoDeBloqueio($user),
            'minutos_expiracao_codigo' => ExclusaoContaService::MINUTOS_EXPIRACAO,
        ]);
    }

    public function solicitar(Request $request)
    {
        $user = $request->user();

        if ($minutos = LoginThrottleService::minutosRestantes($user)) {
            return response()->json([
                'message' => "Conta temporariamente bloqueada. Tente novamente em {$minutos} minutos.",
            ], 423);
        }

        if ($motivo = AnonimizacaoService::motivoDeBloqueio($user)) {
            return response()->json(['message' => $motivo], 422);
        }

        // Conta criada pelo Google nao tem senha: para ela o codigo por e-mail e
        // o unico segundo fator possivel, e e o que vale.
        if ($user->password !== null) {
            $dados = $request->validate(['senha' => 'required|string']);

            if (!Hash::check($dados['senha'], $user->password)) {
                LoginThrottleService::registrarFalha($user, $request);

                return response()->json(['message' => 'Senha incorreta.'], 422);
            }

            LoginThrottleService::limpar($user);
        }

        if (!ExclusaoContaService::solicitar($user, $request->ip())) {
            return response()->json([
                'message' => 'Não conseguimos enviar o código de confirmação. Tente novamente em alguns minutos.',
            ], 503);
        }

        return response()->json([
            'message' => 'Enviamos um código de 6 dígitos para o seu e-mail.',
            'minutos_expiracao' => ExclusaoContaService::MINUTOS_EXPIRACAO,
        ]);
    }

    public function confirmar(Request $request)
    {
        $dados = $request->validate(['codigo' => 'required|string|size:6']);

        $user = $request->user();
        $resultado = ExclusaoContaService::confirmar($user, $dados['codigo'], $request->ip());

        if (!$resultado['ok']) {
            return response()->json(['message' => $resultado['erro']], 422);
        }

        return response()->json(['message' => 'Sua conta foi excluída.']);
    }
}
