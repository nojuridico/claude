<?php

namespace App\Services\Certidoes;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * C4 da spec de certidoes v3: a situacao e a regularidade sao SEMPRE
 * calculadas em PHP a partir de hoje (`now()`/`Carbon`, para dar para testar
 * com `Carbon::setTestNow`) -- nunca gravadas em coluna. Uma certidao valida
 * hoje e vencida amanha sem ninguem editar nada.
 */
class SituacaoCertidoes
{
    public const VENCIDA = 'vencida';
    public const VENCENDO = 'vencendo';
    public const VALIDA = 'valida';
    public const FALTANDO = 'faltando';

    /**
     * A situacao de UMA data de vencimento. Sem data (certidao sem
     * data_emissao nem data_vencimento -- caso raro, so quando nem a IA nem o
     * usuario informaram nenhuma das duas) e tratada como `valida`: nao ha
     * como dizer "vencida" de algo sem prazo conhecido.
     *
     * `$janelaDias` e a janela de "vencendo" do TIPO da certidao
     * (`aviso_vencimento_dias`); null cai no padrao do sistema. 0 = so passa
     * a vencendo no proprio dia do vencimento.
     */
    public function situacaoData(?CarbonInterface $vencimento, ?int $janelaDias = null): string
    {
        if ($vencimento === null) {
            return self::VALIDA;
        }

        $hoje = Carbon::now()->startOfDay();
        $venc = $vencimento->copy()->startOfDay();

        if ($venc->lt($hoje)) {
            return self::VENCIDA;
        }

        $janela = $janelaDias ?? (int) config('certidoes.janela_vencendo_dias', 15);
        if ($venc->lte($hoje->copy()->addDays($janela))) {
            return self::VENCENDO;
        }

        return self::VALIDA;
    }

    /**
     * Quantos dias faltam para vencer (negativo = dias desde que venceu).
     * Null quando nao ha data.
     */
    public function diasParaVencer(?CarbonInterface $vencimento): ?int
    {
        if ($vencimento === null) {
            return null;
        }

        $hoje = Carbon::now()->startOfDay();

        return $hoje->diffInDays($vencimento->copy()->startOfDay(), false);
    }

    /**
     * Regularidade da empresa (ou de um titular dentro dela) a partir dos
     * itens dos tipos EXIGIDOS -- so eles contam, ver a spec.
     *
     * @param  array<int, array{situacao: string, resultado: ?string}>  $itensExigidos  um item por tipo exigido (situacao inclui 'faltando'; resultado e o da certidao vigente, ou null quando faltando)
     * @return array{regularidade: string, percentual: int, exigidas_total: int, exigidas_em_dia: int}
     */
    public function regularidadeEmpresa(array $itensExigidos): array
    {
        $total = count($itensExigidos);
        $emDia = 0;
        $temIrregularidade = false;
        $temVencendo = false;

        foreach ($itensExigidos as $item) {
            $situacao = $item['situacao'];
            $resultado = $item['resultado'] ?? null;

            // 'positiva_efeito_negativa' conta como regular -- so 'positiva'
            // (sem o efeito) e alerta.
            if ($resultado === 'positiva') {
                $temIrregularidade = true;
            }

            if (in_array($situacao, [self::VENCIDA, self::FALTANDO], true)) {
                $temIrregularidade = true;
            } elseif ($situacao === self::VENCENDO) {
                $temVencendo = true;
            }

            if (in_array($situacao, [self::VALIDA, self::VENCENDO], true)) {
                $emDia++;
            }
        }

        $regularidade = $temIrregularidade ? 'irregular' : ($temVencendo ? 'atencao' : 'regular');
        $percentual = $total > 0 ? (int) round($emDia / $total * 100) : 100;

        return [
            'regularidade' => $regularidade,
            'percentual' => $percentual,
            'exigidas_total' => $total,
            'exigidas_em_dia' => $emDia,
        ];
    }
}
