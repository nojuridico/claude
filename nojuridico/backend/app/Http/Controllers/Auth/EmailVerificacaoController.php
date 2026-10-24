<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Services\EmailVerificacaoService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class EmailVerificacaoController extends Controller
{
    public function enviar(Request $request): JsonResponse
    {
        $user = $request->user();

        if ($user->email_verified_at !== null) {
            return response()->json(['message' => 'Este e-mail já está confirmado.'], 200);
        }

        $enviado = EmailVerificacaoService::enviar($user);

        return response()->json([
            'message' => $enviado
                ? 'Enviamos um novo link de confirmação para o seu e-mail.'
                : 'Não foi possível enviar agora. Tente novamente em alguns minutos.',
        ], $enviado ? 200 : 503);
    }

    public function confirmarCodigo(Request $request): JsonResponse
    {
        $request->validate(['codigo' => ['required', 'string', 'size:6']]);

        $user = $request->user();

        if ($user->email_verified_at !== null) {
            return response()->json(['message' => 'E-mail já confirmado.', 'email_verificado' => true]);
        }

        if (!EmailVerificacaoService::confirmarPorCodigo($user, $request->codigo)) {
            return response()->json([
                'message' => 'Código inválido ou expirado. Solicite um novo envio.',
                'errors' => ['codigo' => ['Código inválido ou expirado.']],
            ], 422);
        }

        return response()->json(['message' => 'E-mail confirmado com sucesso.', 'email_verificado' => true]);
    }

    public function confirmarToken(string $token): JsonResponse
    {
        if (!EmailVerificacaoService::confirmarPorToken($token)) {
            return response()->json([
                'message' => 'Link inválido ou expirado. Solicite um novo e-mail de confirmação.',
            ], 422);
        }

        return response()->json(['message' => 'E-mail confirmado com sucesso.']);
    }
}
