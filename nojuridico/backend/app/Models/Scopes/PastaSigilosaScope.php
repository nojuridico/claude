<?php

namespace App\Models\Scopes;

use App\Services\PastaAcessoService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * Esconde documentos e pastas que estao em pasta sigilosa sem liberacao.
 *
 * E um GLOBAL SCOPE de proposito: `Documento::` aparece em uma centena de
 * lugares no codigo — listagem, busca, contadores do dashboard, exportacao,
 * vinculos. Filtrar consulta a consulta garantiria que alguma escapasse, e o
 * vazamento apareceria justamente onde ninguem olha, como um contador.
 */
class PastaSigilosaScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $request = request();
        $user = $request?->user();

        // Sem usuario autenticado nao ha para quem filtrar. Isso cobre os
        // comandos de console — que PRECISAM enxergar documento sigiloso, senao
        // deixariam de detectar vencimento; o sigilo desses avisos e aplicado no
        // envio, por destinatario.
        //
        // Tambem cobre as poucas rotas publicas que tocam documento (callbacks
        // do OnlyOffice, preview temporario), que ja se autorizam por token
        // proprio e nao dependem deste scope.
        //
        // Nao da para decidir por `runningInConsole()`: dentro do PHPUnit ele e
        // verdadeiro, e o scope sairia cedo em todo teste — dando confianca
        // falsa justamente onde a regra precisa ser exercitada.
        if (!$user) {
            return;
        }

        $empresaId = $request->attributes->get('empresa_id');

        if (!$empresaId) {
            return;
        }

        $bloqueadas = PastaAcessoService::pastasBloqueadasPara($user, (int) $empresaId);

        if ($bloqueadas === []) {
            return;
        }

        $tabela = $model->getTable();

        if ($tabela === 'pastas') {
            $builder->whereNotIn($tabela . '.id', $bloqueadas);

            return;
        }

        // Documento na raiz tem pasta_id NULO. Um whereNotIn simples o
        // descartaria junto, sumindo com tudo que nao esta em pasta.
        $builder->where(function ($q) use ($tabela, $bloqueadas) {
            $q->whereNull($tabela . '.pasta_id')
              ->orWhereNotIn($tabela . '.pasta_id', $bloqueadas);
        });
    }
}
