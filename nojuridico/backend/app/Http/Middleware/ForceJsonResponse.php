<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ForceJsonResponse
{
    /**
     * Força requisições API a esperar JSON como resposta.
     */
    public function handle(Request $request, Closure $next): Response
    {
        // Força o Accept header para JSON em requisições API
        $request->headers->set('Accept', 'application/json');

        return $next($request);
    }
}
