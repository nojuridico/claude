<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Models\UserEmpresa;
use App\Services\PermissaoService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Resolve a empresa do contexto da requisicao e CONFIRMA que o usuario
 * pertence a ela antes de deixar passar.
 *
 * Antes disto, cada controller tinha seu proprio `getEmpresaId()` lendo o
 * header `X-Empresa-Id` — que e enviado pelo cliente — e 11 deles consultavam
 * o banco com esse valor sem nunca conferir o vinculo. Bastava trocar o header
 * para ler dado de outra empresa.
 *
 * A validacao mora aqui para que nenhum controller precise lembrar de fazer.
 * O id ja validado fica em `$request->attributes->get('empresa_id')`.
 */
class EmpresaContextoMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (!$user) {
            return response()->json([
                'message' => 'Não autenticado.',
                'codigo' => 'nao_autenticado',
            ], 401);
        }

        $empresaId = $this->resolverEmpresaId($request, $user);

        if (!$empresaId) {
            return response()->json([
                'message' => 'Empresa não identificada.',
                'codigo' => 'empresa_nao_identificada',
            ], 403);
        }

        if (!PermissaoService::pertenceAEmpresa($user, $empresaId)) {
            return response()->json([
                'message' => 'Você não tem acesso a esta empresa.',
                'codigo' => 'empresa_nao_autorizada',
            ], 403);
        }

        $request->attributes->set('empresa_id', $empresaId);

        return $next($request);
    }

    /**
     * Ordem de resolucao, igual a que os controllers ja usavam. O valor daqui
     * e apenas um CANDIDATO: quem autoriza e o `pertenceAEmpresa` acima.
     */
    private function resolverEmpresaId(Request $request, User $user): ?int
    {
        $header = $request->header('X-Empresa-Id');

        if ($header) {
            if (is_numeric($header)) {
                return (int) $header;
            }

            $decoded = json_decode($header, true);
            if (is_array($decoded) && isset($decoded['id']) && is_numeric($decoded['id'])) {
                return (int) $decoded['id'];
            }
        }

        $informado = $request->input('empresa_id') ?? $request->query('empresa_id');
        if (is_numeric($informado)) {
            return (int) $informado;
        }

        // Sem indicacao explicita: usa o vinculo ativo do usuario. Com mais de
        // um, mantem o comportamento anterior de pegar o primeiro — a escolha
        // e ambigua, mas nunca insegura, porque so considera vinculos dele.
        $vinculos = UserEmpresa::where('user_id', $user->id)
            ->where(function ($q) {
                $q->where('ativo', true)->orWhereNull('ativo');
            })
            ->orderBy('id')
            ->limit(2)
            ->get();

        // Com mais de uma empresa, "a primeira" pode nao ser a que a tela
        // mostra -- foi assim que o assistente de IA consultou outra empresa
        // do mesmo usuario em 24/09. O frontend agora sempre manda o
        // cabecalho (src/lib/empresaAtivaNoFetch.ts); este aviso aponta
        // qualquer chamada que ainda escape.
        if ($vinculos->count() > 1) {
            Log::warning('Requisicao de empresa sem X-Empresa-Id para usuario com varias empresas', [
                'user_id' => $user->id,
                'rota' => $request->method() . ' ' . $request->path(),
                'empresa_usada' => $vinculos->first()->empresa_id,
            ]);
        }

        return $vinculos->first()?->empresa_id;
    }
}
