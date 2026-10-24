<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EmailVerificadoMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user && $user->email_verified_at === null) {
            return response()->json([
                'message' => 'Confirme seu e-mail para liberar esta ação.',
                'codigo' => 'email_nao_verificado',
            ], 403);
        }

        return $next($request);
    }
}
