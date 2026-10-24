<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Notificação de obrigação carrega o título do documento na mensagem. Se o
 * documento está numa pasta sigilosa, a própria notificação vaza o sigilo —
 * no sino, no digest diário e no aviso de cadastro. Aqui é onde ela deixa de
 * vazar.
 *
 * Só obrigações têm vínculo com documento (e portanto com pasta). Certidões,
 * procurações e tickets não moram em pasta e passam sempre.
 */
class NotificacaoSigiloService
{
    /**
     * Remove da coleção as notificações presas a documento que este usuário
     * não alcança.
     */
    public static function filtrarPara(Collection $notificacoes, User $user, int $empresaId): Collection
    {
        $bloqueadas = PastaAcessoService::pastasBloqueadasPara($user, $empresaId);

        if ($bloqueadas === []) {
            return $notificacoes;
        }

        $pastaPorObrigacao = self::pastaPorObrigacao(
            $notificacoes->pluck('obrigacao_id')->filter()->unique()->values()->all()
        );

        return $notificacoes->reject(function ($n) use ($pastaPorObrigacao, $bloqueadas) {
            if (!$n->obrigacao_id) {
                return false;
            }

            $pastaId = $pastaPorObrigacao[$n->obrigacao_id] ?? null;

            return $pastaId !== null && in_array($pastaId, $bloqueadas, true);
        })->values();
    }

    /**
     * Pasta do documento de cada obrigação.
     *
     * Query builder cru de propósito: o scope global de sigilo em Documento
     * esconderia justamente as linhas que precisamos consultar para decidir.
     *
     * @param  array<int>  $obrigacaoIds
     * @return array<int, int|null>
     */
    public static function pastaPorObrigacao(array $obrigacaoIds): array
    {
        if ($obrigacaoIds === []) {
            return [];
        }

        return DB::table('obrigacoes')
            ->leftJoin('documentos', 'documentos.id', '=', 'obrigacoes.documento_id')
            ->whereIn('obrigacoes.id', $obrigacaoIds)
            ->pluck('documentos.pasta_id', 'obrigacoes.id')
            ->map(fn ($v) => $v === null ? null : (int) $v)
            ->all();
    }
}
