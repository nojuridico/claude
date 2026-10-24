<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EmpresaMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (!$user) {
            return response()->json(['message' => 'Não autenticado.'], 401);
        }

        if (!$user->ativo) {
            return response()->json(['message' => 'Usuário inativo.'], 403);
        }

        if ($user->tipo !== 'empresa') {
            return response()->json(['message' => 'Acesso negado. Área restrita para empresas.'], 403);
        }

        return $next($request);
    }
}
