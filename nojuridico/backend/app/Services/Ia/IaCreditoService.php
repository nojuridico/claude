<?php

namespace App\Services\Ia;

use App\Models\IaConsumo;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Creditos de IA: catalogo, ciclo, saldo e o lancamento no extrato.
 *
 * O saldo e calculado, nunca guardado. Um saldo materializado exige transacao
 * em todo consumo e diverge do extrato no primeiro bug; a soma sobre um indice
 * e barata e nunca mente.
 */
class IaCreditoService
{
    public static function custoDaAcao(string $acao): int
    {
        return IaCatalogo::credito($acao);
    }

    /**
     * Inicio do ciclo corrente: o aniversario mensal mais recente da data de
     * inicio da assinatura. Nao e o dia 1o — quem assina dia 20 nao pode
     * receber cota cheia por 10 dias.
     *
     * Sem assinatura, cai no mes-calendario: e o unico palpite honesto.
     */
    public static function cicloAtual(int $empresaId): CarbonInterface
    {
        $inicio = DB::table('assinaturas')
            ->where('empresa_id', $empresaId)
            ->where('ativo', true)
            ->orderByDesc('data_inicio')
            ->value('data_inicio');

        if (!$inicio) {
            return now()->startOfMonth();
        }

        $inicio = Carbon::parse($inicio);
        $hoje = now();

        // Candidato no mes atual, clampado ao tamanho DESTE mes (dia 31 em
        // fevereiro vira 28/29, nunca "dia 31 que estoura pro mes seguinte").
        $candidato = $hoje->copy()->startOfMonth()->addDays(min($inicio->day, $hoje->daysInMonth) - 1);

        if ($candidato->greaterThan($hoje)) {
            // Ainda nao chegou o aniversario deste mes: o ciclo comecou no mes
            // anterior, clampado ao tamanho DAQUELE mes — nunca ao tamanho do
            // mes atual, senao o ciclo muda de valor um dia depois de comecar.
            $mesAnterior = $hoje->copy()->subMonthNoOverflow()->startOfMonth();
            $candidato = $mesAnterior->addDays(min($inicio->day, $mesAnterior->daysInMonth) - 1);
        }

        return $candidato->lessThan($inicio) ? $inicio->copy()->startOfDay() : $candidato->startOfDay();
    }

    /** null = plano sem IA. */
    public static function cotaDoPlano(int $empresaId): ?int
    {
        $cota = DB::table('assinaturas')
            ->join('planos', 'planos.id', '=', 'assinaturas.plano_id')
            ->where('assinaturas.empresa_id', $empresaId)
            ->where('assinaturas.ativo', true)
            ->orderByDesc('assinaturas.data_inicio')
            ->value('planos.creditos_ia_mensais');

        return $cota === null ? null : (int) $cota;
    }

    /**
     * Duas contas, para que o credito comprado nao expire enquanto a cota do
     * plano renova a cada ciclo:
     *
     * - `cota` = cota do plano − consumo do CICLO CORRENTE com origem 'cota'.
     * - `comprado` = compras (todos os ciclos) − consumo com origem 'compra'
     *   (todos os ciclos). Como a compra grava `creditos` negativo e o
     *   consumo grava positivo, a soma de `creditos` sobre toda linha com
     *   `origem_credito = 'compra'` ja da o saldo comprado com o sinal
     *   invertido — nao precisa de duas somas separadas.
     *
     * Plano sem IA (`cotaDoPlano() === null`): as DUAS contas voltam `0`, nao
     * so a cota. `IaExecutor` recusa a acao com `plano_sem_ia` e `saldo: 0`
     * antes mesmo de chegar aqui — se `comprado` continuasse somado, o 402
     * diria saldo 0 mas o painel mostraria saldo > 0 pra mesma empresa no
     * mesmo instante. O credito comprado nao e apagado (a linha continua no
     * ledger), so fica congelado emquanto o plano nao tiver IA — volta a
     * contar se a empresa reassinar um plano com IA.
     */
    public static function saldoDetalhado(int $empresaId): array
    {
        $cota = self::cotaDoPlano($empresaId);

        if ($cota === null) {
            return ['cota' => 0, 'comprado' => 0];
        }

        $gastoCota = (int) IaConsumo::where('empresa_id', $empresaId)
            ->where('ciclo_inicio', self::cicloAtual($empresaId)->toDateString())
            ->where('origem_credito', 'cota')
            ->sum('creditos');

        $saldoComprado = -1 * (int) IaConsumo::where('empresa_id', $empresaId)
            ->where('origem_credito', 'compra')
            ->sum('creditos');

        return [
            'cota' => $cota - $gastoCota,
            'comprado' => $saldoComprado,
        ];
    }

    public static function saldo(int $empresaId): int
    {
        $detalhado = self::saldoDetalhado($empresaId);

        return $detalhado['cota'] + $detalhado['comprado'];
    }

    /**
     * `$origem` decide de qual conta o debito sai — quem decide e o
     * `IaExecutor`, com base em `saldoDetalhado()`: cota primeiro, comprado
     * depois. O default 'cota' preserva quem ainda chama sem o 5o parametro.
     *
     * `'propria'` e a origem da empresa que usa a propria chave da OpenAI: a
     * linha entra no extrato com tokens, modelo e custo, mas com
     * `creditos = 0`. E medicao, nao debito — quem pagou o provedor foi ela.
     * O zero fica aqui, e nao no chamador, para que nao exista caminho que
     * grave 'propria' cobrando credito.
     */
    public static function registrar(int $empresaId, ?int $userId, string $acao, RespostaIA $r, string $origem = 'cota'): IaConsumo
    {
        return IaConsumo::create([
            'empresa_id' => $empresaId,
            'user_id' => $userId,
            'acao' => $acao,
            'tokens_entrada' => $r->tokensEntrada,
            'tokens_saida' => $r->tokensSaida,
            'creditos' => $origem === 'propria' ? 0 : self::custoDaAcao($acao),
            'origem_credito' => $origem,
            'modelo' => $r->modelo,
            'custo_centavos' => self::custoEmCentavos($r),
            'medicao' => $r->medicaoDoProvedor ? 'provedor' : 'estimada',
            'ciclo_inicio' => self::cicloAtual($empresaId)->toDateString(),
        ]);
    }

    /**
     * Credito comprado. `referencia` e unica no banco: reentrega do webhook do
     * Stripe nao pode creditar duas vezes. Sempre sai da conta 'compra' — e o
     * unico jeito de um credito entrar nela.
     *
     * `$pacoteChave` e opcional (compatibilidade com quem ja chamava sem o 5o
     * parametro) e guarda qual chave do catalogo gerou este credito — e o que
     * permite ao Admin recusar a remocao de um pacote com compra recente
     * (ver IaCatalogo::salvar).
     */
    public static function lancarCredito(int $empresaId, int $creditos, string $referencia, int $custoCentavos = 0, ?string $pacoteChave = null): IaConsumo
    {
        return IaConsumo::create([
            'empresa_id' => $empresaId,
            'user_id' => null,
            'acao' => 'compra_pacote',
            'creditos' => -abs($creditos),
            'origem_credito' => 'compra',
            'pacote_chave' => $pacoteChave,
            'custo_centavos' => $custoCentavos,
            'medicao' => 'provedor',
            'referencia' => $referencia,
            'ciclo_inicio' => self::cicloAtual($empresaId)->toDateString(),
        ]);
    }

    /**
     * `tokensEntrada` e o total (cache + nao-cache, e assim que a OpenAI
     * reporta `usage.prompt_tokens`); quando `tokensCacheEntrada` vem
     * preenchido, a fatia em cache sai pelo preco de cache (bem mais barato
     * no Luna -- 10 centavos/milhao contra 100) e so o resto pelo preco
     * cheio de entrada. Sem essa informacao (`null` -- provedor nao
     * informou, ou modelo antigo que nao manda esse bloco), cai no calculo
     * de sempre: tudo pelo preco cheio de entrada. Sem isso o relatorio de
     * margem do Admin SUPERESTIMA o custo real sempre que o provedor
     * reaproveitou contexto em cache.
     */
    private static function custoEmCentavos(RespostaIA $r): int
    {
        $tabela = config('ia.custo_centavos_por_milhao');

        $cache = min($r->tokensCacheEntrada ?? 0, $r->tokensEntrada);
        $entradaCheia = $r->tokensEntrada - $cache;

        return (int) round(
            $entradaCheia / 1_000_000 * ($tabela['entrada'] ?? 0)
            + $cache / 1_000_000 * ($tabela['cache_entrada'] ?? ($tabela['entrada'] ?? 0))
            + $r->tokensSaida / 1_000_000 * ($tabela['saida'] ?? 0)
        );
    }
}
