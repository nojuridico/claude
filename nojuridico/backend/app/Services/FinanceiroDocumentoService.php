<?php

namespace App\Services;

use App\Models\Documento;

/**
 * Agregado financeiro do dashboard.
 *
 * Mora fora do DocumentoController de proposito: o controller ja passa de 1500
 * linhas, e uma agregacao que soma dinheiro merece um lugar onde caiba na
 * cabeca de quem for revisar.
 *
 * Todas as consultas passam pelo model Documento, nunca por query builder cru:
 * o scope global de pastas sigilosas precisa continuar valendo. Somar por fora
 * dele vazaria valor de pasta que a pessoa nao alcanca.
 */
class FinanceiroDocumentoService
{
    /**
     * @return array<string, array{total: string, documentos: int}>|null
     *         null quando a empresa nao tem nenhum documento com direcao.
     */
    public static function resumo(int $empresaId): ?array
    {
        $base = fn () => Documento::where('empresa_id', $empresaId)
            ->whereNotNull('financeiro_direcao');

        if (!$base()->exists()) {
            return null;
        }

        $emAberto = fn (string $direcao) => $base()
            ->where('financeiro_direcao', $direcao)
            ->where('financeiro_status', 'em_aberto');

        $liquidado = $base()
            ->where('financeiro_status', 'concluido')
            ->whereBetween('financeiro_liquidado_em', [
                now()->startOfMonth()->toDateString(),
                now()->endOfMonth()->toDateString(),
            ]);

        // Vencido e derivado, nunca coluna: em aberto com vencimento no passado.
        $vencido = $base()
            ->where('financeiro_status', 'em_aberto')
            ->whereNotNull('data_vencimento')
            ->whereDate('data_vencimento', '<', now()->toDateString());

        return [
            'a_receber_em_aberto' => self::soma($emAberto('a_receber')),
            'a_pagar_em_aberto' => self::soma($emAberto('a_pagar')),
            'liquidado_no_ciclo' => self::soma($liquidado),
            'vencido_sem_baixa' => self::soma($vencido),
        ];
    }

    /**
     * @param  \Illuminate\Database\Eloquent\Builder  $query
     * @return array{total: string, documentos: int}
     */
    private static function soma($query): array
    {
        return [
            // String com duas casas: decimal em JSON vira float e perde centavo.
            'total' => number_format((float) (clone $query)->sum('valor_contrato'), 2, '.', ''),
            'documentos' => (clone $query)->count(),
        ];
    }
}
