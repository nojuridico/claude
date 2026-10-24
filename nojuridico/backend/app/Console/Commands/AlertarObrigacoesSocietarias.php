<?php

namespace App\Console\Commands;

use App\Http\Requests\Empresa\Societario\RegraRequest;
use App\Models\Empresa;
use App\Models\Societario\ObrigacaoSocietaria;
use App\Models\Societario\RegraSocietaria;
use App\Services\PermissaoService;
use App\Services\Societario\ObrigacaoAvisoService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * O passe diario dos alertas de obrigacao societaria (secao "Alertas" da spec).
 *
 * Roda as 07:30, UMA HORA DEPOIS do motor (`societario:gerar-obrigacoes`, 06:30):
 * a obrigacao da competencia nova precisa existir antes de alguem poder ser
 * avisado dela.
 *
 * Para cada obrigacao aberta com data limite, calcula quantos dias faltam e
 * dispara quando esse numero e um dos limiares efetivos da obrigacao
 * (`alertas_dias` proprio ?? da regra ?? padrao da plataforma), mais o dia do
 * vencimento (0) e UMA vez depois de vencida (-1).
 *
 * Idempotente: o dedupe por `(obrigacao, usuario, dias)` vive no
 * `ObrigacaoAvisoService`, entao cron duplicado ou reprocessamento nao geram o
 * segundo aviso.
 *
 * Uma obrigacao que estoura NAO derruba as outras: o erro vai para o log com o
 * id e o laco continua -- uma sociedade com dado esquisito nao pode deixar as
 * outras 300 sem alerta.
 */
class AlertarObrigacoesSocietarias extends Command
{
    protected $signature = 'societario:alertar-obrigacoes
                            {--empresa= : Alerta apenas as obrigações desta empresa (id)}';

    protected $description = 'Cria os avisos no sino das obrigações societárias que estão vencendo (ou já venceram)';

    public function handle(): int
    {
        $hoje = Carbon::today();
        $janela = self::janelaMaxima();

        $this->info('Verificando obrigações societárias em ' . $hoje->format('d/m/Y') . '...');

        $query = ObrigacaoSocietaria::query()
            ->abertas()
            // Obrigacao sem prazo (NOJUR-1) nao entra: nao ha data de onde
            // contar dias, e "vence em ? dias" nao e aviso, e ruido. Ela e
            // cobrada na lista, nao no sino.
            ->whereNotNull('data_limite')
            // Teto da varredura: nenhum limiar pode passar do maior alerta
            // aceito pela validacao. Nao ha piso equivalente -- obrigacao
            // vencida ha meses ainda precisa ser vista para o dedupe decidir
            // (e ele, nao a query, garante que o aviso de vencida sai uma vez).
            ->whereDate('data_limite', '<=', $hoje->copy()->addDays($janela)->toDateString())
            ->with([
                'sociedade:id,parte_id',
                'sociedade.parte:id,razao_social,nome_fantasia',
                'responsavel',
                'regraOrigem',
            ])
            ->orderBy('empresa_id')
            ->orderBy('data_limite')
            ->orderBy('id');

        if ($empresaId = $this->option('empresa')) {
            $query->where('empresa_id', (int) $empresaId);
        }

        $avisos = 0;
        $obrigacoes = 0;
        $puladas = 0;
        $falhas = 0;

        // Uma consulta de plano (e uma de config) por empresa, nao uma por
        // obrigacao: a empresa com 300 obrigacoes so responde uma vez.
        $empresaLibera = [];

        foreach ($query->cursor() as $obrigacao) {
            try {
                $idEmpresa = (int) $obrigacao->empresa_id;

                $empresaLibera[$idEmpresa] ??= self::empresaRecebeAlertas($idEmpresa);

                if (! $empresaLibera[$idEmpresa]) {
                    $puladas++;
                    continue;
                }

                $diasAte = (int) $hoje->diffInDays($obrigacao->data_limite, false);
                $limiar = self::limiarDoDia($obrigacao, $diasAte);

                if ($limiar === null) {
                    continue;
                }

                $obrigacoes++;

                $criados = ObrigacaoAvisoService::avisar(
                    $obrigacao,
                    $limiar,
                    self::tituloDoAviso($obrigacao, $limiar),
                    self::mensagemDoAviso($obrigacao, $limiar)
                );

                if ($criados > 0) {
                    $avisos += $criados;
                    $this->line("  ✓ Obrigação #{$obrigacao->id} ({$limiar} dia(s)): {$criados} aviso(s).");
                } else {
                    $this->line("  - Obrigação #{$obrigacao->id} já avisada para {$limiar} dia(s) (ou sem destinatário).");
                }
            } catch (Throwable $e) {
                $falhas++;
                Log::error('Falha ao alertar obrigação societária', [
                    'obrigacao_id' => $obrigacao->id ?? null,
                    'empresa_id' => $obrigacao->empresa_id ?? null,
                    'erro' => $e->getMessage(),
                ]);
                $this->error("  ✗ Obrigação #{$obrigacao->id}: {$e->getMessage()}");
            }
        }

        $this->info("Concluído! {$obrigacoes} obrigação(ões) no limiar, {$avisos} aviso(s) criado(s)"
            . ($puladas ? ", {$puladas} pulada(s)" : '')
            . ($falhas ? ", {$falhas} com falha" : '')
            . '.');

        return self::SUCCESS;
    }

    // -------------------------------------------------------------- decisao

    /**
     * O limiar que ESTA obrigacao dispara hoje, ou null se hoje nao e dia dela.
     *
     * Vencida vem primeiro e vale por si: passado o vencimento nao importa mais
     * qual limiar estava configurado, e o dedupe garante o aviso unico.
     */
    private static function limiarDoDia(ObrigacaoSocietaria $obrigacao, int $diasAte): ?int
    {
        if ($diasAte < 0) {
            return ObrigacaoAvisoService::DIAS_VENCIDA;
        }

        if ($diasAte === 0) {
            return 0;
        }

        return in_array($diasAte, $obrigacao->alertasEfetivos(), true) ? $diasAte : null;
    }

    /**
     * O plano da empresa inclui o Societario E a empresa nao desligou estes
     * alertas.
     *
     * A chave `societario` em `alertas_config` ainda nao tem campo na tela de
     * configuracoes (que valida chave a chave e descartaria o que nao conhece);
     * ela e lida aqui para que ligar o interruptor mais tarde seja so mexer na
     * tela, e a ausencia significa "ligado".
     */
    private static function empresaRecebeAlertas(int $empresaId): bool
    {
        if (! PermissaoService::planoTemModulo($empresaId, 'societario')) {
            return false;
        }

        $config = Empresa::find($empresaId)?->alertas_config ?? [];

        return (bool) ($config['societario']['ativo'] ?? true);
    }

    /**
     * O maior numero de dias que ainda pode virar alerta.
     *
     * A validacao (`RegraRequest::ALERTA_MAXIMO`) e o teto de tudo que se salva
     * hoje; o padrao da plataforma entra no `max` porque ele vem de config e
     * pode ser trocado sem passar por validacao nenhuma.
     */
    private static function janelaMaxima(): int
    {
        $padrao = RegraSocietaria::normalizarAlertas(config('societario.alertas_padrao', []));

        return max(RegraRequest::ALERTA_MAXIMO, $padrao ? max($padrao) : 0);
    }

    // --------------------------------------------------------------- textos

    private static function tituloDoAviso(ObrigacaoSocietaria $obrigacao, int $limiar): string
    {
        $sociedade = self::nomeDaSociedade($obrigacao);

        $prazo = match (true) {
            $limiar < 0 => 'está VENCIDA',
            $limiar === 0 => 'vence HOJE',
            $limiar === 1 => 'vence amanhã',
            default => "vence em {$limiar} dias",
        };

        return "{$obrigacao->titulo} — {$sociedade} {$prazo}";
    }

    private static function mensagemDoAviso(ObrigacaoSocietaria $obrigacao, int $limiar): string
    {
        $sociedade = self::nomeDaSociedade($obrigacao);
        $data = $obrigacao->data_limite?->format('d/m/Y') ?? 'sem data';

        $abertura = $limiar < 0
            ? "A obrigação societária venceu em {$data} e continua em aberto."
            : "A obrigação societária tem data limite em {$data}.";

        return "{$abertura}\n\nSociedade: {$sociedade}\nObrigação: {$obrigacao->titulo}";
    }

    private static function nomeDaSociedade(ObrigacaoSocietaria $obrigacao): string
    {
        $parte = $obrigacao->sociedade?->parte;

        return $parte?->razao_social
            ?: ($parte?->nome_fantasia ?: 'Sociedade #' . $obrigacao->sociedade_id);
    }
}
