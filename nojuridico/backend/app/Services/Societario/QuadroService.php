<?php

namespace App\Services\Societario;

use App\Models\Societario\AdministracaoSocietaria;
use App\Models\Societario\AtoSocietario;
use App\Models\Societario\ParticipacaoSocietaria;
use App\Models\Societario\Sociedade;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use RuntimeException;

/**
 * O quadro societario e a administracao como REGISTROS TEMPORAIS.
 *
 * Nada aqui apaga historia: encerrar uma linha e datar o fim dela, nunca
 * remove-la. E isso que permite reconstruir a posicao da sociedade numa data
 * passada (`posicaoNaData`) e o que a validacao de um ato (T5) usa para trocar
 * o quadro sem perder o anterior.
 *
 * ## As duas nocoes de "vigente" (elas NAO sao iguais)
 *
 * - **Participacao**: invariante `status = vigente` <=> `data_fim IS NULL`. Uma
 *   participacao com data de fim esta encerrada, ponto.
 * - **Administracao**: `data_fim` pode ser a data PREVISTA do fim do mandato e
 *   conviver com `status = vigente` — o administrador continua no cargo ate
 *   alguem encerrar (a fatia B usa exatamente isso para "renovacao de
 *   mandato"). Para saber se um administrador esta em exercicio HOJE olhe
 *   `status`, nunca so `data_fim`. `encerrar()` e o unico caminho para
 *   `encerrada`.
 *
 * `posicaoNaData` e a excecao a essa diferenca: ali a pergunta e "quem estava
 * no cargo naquele dia", e a resposta sai das datas nos dois casos — um mandato
 * a prazo cujo termino ja passou na data consultada nao aparece.
 */
class QuadroService
{
    /**
     * A soma dos percentuais das participacoes VIGENTES da sociedade.
     *
     * Extraida do `SociedadeController` da T2 quando as participacoes ganharam
     * endpoints proprios e a conta passou a ter varios chamadores.
     */
    public static function somaVigente(Sociedade $sociedade): float
    {
        return self::somaDosPercentuais(
            $sociedade->participacoes()->vigentes()->get(['id', 'percentual'])
        );
    }

    /** O quadro vigente fecha em 100% dentro da tolerancia. */
    public static function fecha(Sociedade $sociedade): bool
    {
        return self::fechaEm100(self::somaVigente($sociedade));
    }

    /**
     * A soma de um conjunto ja carregado de participacoes.
     *
     * Serve a ficha (que ja tem os socios em maos) e a posicao numa data, que
     * somam recortes diferentes do mesmo quadro.
     *
     * @param iterable<ParticipacaoSocietaria> $participacoes
     */
    public static function somaDosPercentuais(iterable $participacoes): float
    {
        $soma = 0.0;

        foreach ($participacoes as $participacao) {
            $soma += (float) $participacao->percentual;
        }

        return round($soma, 4);
    }

    /**
     * Fecha em 100,0000% dentro da tolerancia de 0,01 ponto percentual.
     *
     * A tolerancia existe porque quadros reais tem dizimas (tres socios em
     * 33,3333%): exigir igualdade exata reprovaria contratos validos.
     */
    public static function fechaEm100(float $soma): bool
    {
        return abs($soma - 100.0) <= ParticipacaoSocietaria::TOLERANCIA_PERCENTUAL;
    }

    /** A soma como a API a devolve: string com as 4 casas do `decimal(8,4)`. */
    public static function formatarSoma(float $soma): string
    {
        return number_format($soma, 4, '.', '');
    }

    /**
     * Reconstroi o quadro e a administracao como estavam numa data (criterio 9).
     *
     * Vale o registro que ja tinha comecado (`data_inicio <= data`) e que ainda
     * nao tinha terminado (`data_fim IS NULL` ou `data_fim > data`) — no proprio
     * dia do encerramento a linha ja nao conta, que e a leitura do "ate" nos
     * documentos societarios.
     *
     * @return array{participacoes: Collection<int, ParticipacaoSocietaria>, administracoes: Collection<int, AdministracaoSocietaria>}
     */
    public static function posicaoNaData(Sociedade $sociedade, Carbon $data): array
    {
        $dia = $data->toDateString();

        $vigenteNoDia = fn ($query) => $query
            ->where('data_inicio', '<=', $dia)
            ->where(fn ($q) => $q->whereNull('data_fim')->orWhere('data_fim', '>', $dia));

        return [
            'participacoes' => $sociedade->participacoes()
                ->with('socio:id,tipo,documento,razao_social,nome_fantasia')
                ->where($vigenteNoDia)
                ->orderByDesc('percentual')
                ->get(),
            'administracoes' => $sociedade->administracoes()
                ->with('pessoa:id,tipo,documento,razao_social,nome_fantasia')
                ->where($vigenteNoDia)
                ->orderBy('cargo')
                ->get(),
        ];
    }

    /**
     * Encerra um registro do quadro ou da administracao.
     *
     * Caminho unico para `status = encerrada` nos dois casos: sem ele a
     * administracao com mandato a prazo ficaria "encerrada" por engano so por
     * ter uma data de fim prevista. `$ato` vem preenchido quando quem encerra e
     * a validacao de um ato (T5) — no cadastro manual e null e a coluna de ato
     * fica como estava.
     *
     * @throws RuntimeException `registro_encerrado` ou `data_fim_anterior`
     */
    public static function encerrar(
        ParticipacaoSocietaria|AdministracaoSocietaria $registro,
        Carbon $dataFim,
        ?AtoSocietario $ato = null
    ): void {
        if (!$registro->estaVigente()) {
            throw new RuntimeException('registro_encerrado');
        }

        if ($registro->data_inicio && $dataFim->startOfDay()->lt($registro->data_inicio->copy()->startOfDay())) {
            throw new RuntimeException('data_fim_anterior');
        }

        $registro->data_fim = $dataFim->toDateString();
        $registro->status = $registro::STATUS_ENCERRADA;

        if ($ato) {
            // Participacao guarda o ato que a encerrou; administracao, o que
            // destituiu -- mesma ideia, nomes que o direito societario usa.
            if ($registro instanceof ParticipacaoSocietaria) {
                $registro->ato_encerramento_id = $ato->id;
            } else {
                $registro->ato_destituicao_id = $ato->id;
            }
        }

        $registro->save();
    }
}
