<?php

namespace App\Console\Commands;

use App\Models\Empresa;
use App\Models\NotificacaoExtrajudicial;
use App\Services\NotificacaoExtrajudicialAvisoService;
use App\Services\PermissaoService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * O passe diario dos prazos de notificacao extrajudicial (L3 da spec).
 *
 * Sem ele, o prazo vence e ninguem fica sabendo: o `status_tecnico` para de
 * andar quando o destinatario abre o e-mail, e a providencia exigida nunca
 * cobra ninguem sozinha.
 *
 * Para cada notificacao aberta com `data_limite`, calcula quantos dias faltam
 * (corridos) e dispara quando esse numero e um dos limiares da empresa, mais o
 * dia do vencimento (0) e UMA vez depois de esgotado (-1).
 *
 * Idempotente: o dedupe por (notificacao, dias) vive no
 * `NotificacaoExtrajudicialAvisoService`, entao cron duplicado ou
 * reprocessamento nao geram o segundo aviso.
 *
 * Uma notificacao que estoura NAO derruba as outras: o erro vai para o log com
 * o id e o laco continua.
 */
class AlertarPrazosNotificacaoExtrajudicial extends Command
{
    protected $signature = 'notificacoes-extrajudiciais:alertar-prazos
                            {--empresa= : Alerta apenas as notificações desta empresa (id)}';

    protected $description = 'Cria os avisos no sino das notificações extrajudiciais com prazo vencendo (ou vencido)';

    public function handle(): int
    {
        $hoje = Carbon::today();

        $this->info('Verificando prazos de notificação extrajudicial em ' . $hoje->format('d/m/Y') . '...');

        $query = NotificacaoExtrajudicial::query()
            ->whereNull('encerrada_em')
            ->whereNotNull('data_limite')
            ->orderBy('empresa_id')
            ->orderBy('data_limite')
            ->orderBy('id');

        if ($empresaId = $this->option('empresa')) {
            $query->where('empresa_id', (int) $empresaId);
        }

        $avisadas = 0;
        $puladas = 0;
        $falhas = 0;

        // Uma consulta de empresa (plano + config) por empresa, nao uma por
        // notificacao: quem tem 300 notificacoes responde uma vez so.
        $limiaresPorEmpresa = [];

        foreach ($query->cursor() as $n) {
            try {
                $idEmpresa = (int) $n->empresa_id;

                if (! array_key_exists($idEmpresa, $limiaresPorEmpresa)) {
                    $limiaresPorEmpresa[$idEmpresa] = self::limiaresDaEmpresa($idEmpresa);
                }

                $limiares = $limiaresPorEmpresa[$idEmpresa];

                if ($limiares === null) {
                    $puladas++;
                    continue;
                }

                // Prazo que ja tinha vencido antes de o modulo entrar no ar
                // nao e noticia: o backfill de `data_limite` acende de uma vez
                // os vencidos da base historica, e "o prazo venceu em 15/07"
                // dito no dia do deploy so ensina o usuario a ignorar o sino.
                // A regra do corte mora no servico de avisos, uma so, lida
                // tambem pelo gancho do sync.
                if (NotificacaoExtrajudicialAvisoService::anteriorAoCorte($n->data_limite?->copy()->endOfDay())) {
                    $puladas++;
                    continue;
                }

                $diasAte = (int) $hoje->diffInDays($n->data_limite, false);
                $limiar = self::limiarDoDia($diasAte, $limiares);

                if ($limiar === null) {
                    continue;
                }

                if (NotificacaoExtrajudicialAvisoService::jaAvisadoDoPrazo($n, $limiar)) {
                    $this->line("  - Notificação #{$n->id} já avisada para {$limiar} dia(s).");
                    continue;
                }

                NotificacaoExtrajudicialAvisoService::avisar(
                    $n,
                    NotificacaoExtrajudicialAvisoService::TIPO_PRAZO,
                    self::tituloDoAviso($n, $limiar),
                    self::mensagemDoAviso($n, $limiar),
                    diasAntes: $limiar
                );

                $avisadas++;
                $this->line("  ✓ Notificação #{$n->id} ({$n->referencia}): aviso de {$limiar} dia(s).");
            } catch (Throwable $e) {
                $falhas++;
                Log::error('Falha ao alertar prazo de notificação extrajudicial', [
                    'notificacao_extrajudicial_id' => $n->id ?? null,
                    'empresa_id' => $n->empresa_id ?? null,
                    'erro' => $e->getMessage(),
                ]);
                $this->error("  ✗ Notificação #{$n->id}: {$e->getMessage()}");
            }
        }

        $this->info("Concluído! {$avisadas} notificação(ões) avisada(s)"
            . ($puladas ? ", {$puladas} pulada(s)" : '')
            . ($falhas ? ", {$falhas} com falha" : '')
            . '.');

        return self::SUCCESS;
    }

    // -------------------------------------------------------------- decisao

    /**
     * O limiar que ESTA notificacao dispara hoje, ou null se hoje nao e dia
     * dela.
     *
     * Esgotado vem primeiro e vale por si: passado o vencimento nao importa
     * mais qual limiar estava configurado, e o dedupe garante o aviso unico.
     *
     * @param  array<int, int>  $limiares
     */
    private static function limiarDoDia(int $diasAte, array $limiares): ?int
    {
        if ($diasAte < 0) {
            return NotificacaoExtrajudicialAvisoService::DIAS_ESGOTADO;
        }

        if ($diasAte === 0) {
            return NotificacaoExtrajudicialAvisoService::DIAS_VENCE_HOJE;
        }

        return in_array($diasAte, $limiares, true) ? $diasAte : null;
    }

    /**
     * Os limiares configurados da empresa, ou null quando ela nao deve receber
     * alerta nenhum (plano sem GreenSign, ou alertas desligados).
     *
     * @return array<int, int>|null
     */
    private static function limiaresDaEmpresa(int $empresaId): ?array
    {
        if (! PermissaoService::planoTemModulo($empresaId, 'greensign')) {
            return null;
        }

        $empresa = Empresa::find($empresaId);

        if (! NotificacaoExtrajudicialAvisoService::empresaRecebeAlertas($empresa)) {
            return null;
        }

        return NotificacaoExtrajudicialAvisoService::limiaresDaEmpresa($empresa);
    }

    // --------------------------------------------------------------- textos

    private static function tituloDoAviso(NotificacaoExtrajudicial $n, int $limiar): string
    {
        $referencia = $n->referencia ?: "#{$n->id}";

        $prazo = match (true) {
            $limiar < 0 => 'com prazo ESGOTADO',
            $limiar === 0 => 'vence HOJE',
            $limiar === 1 => 'vence amanhã',
            default => "vence em {$limiar} dias",
        };

        return "{$referencia} — prazo {$prazo}";
    }

    private static function mensagemDoAviso(NotificacaoExtrajudicial $n, int $limiar): string
    {
        $data = $n->data_limite?->format('d/m/Y') ?? 'sem data';
        $destinatario = $n->destinatario_nome ?: ($n->destinatario_email ?: 'destinatário não informado');

        $abertura = $limiar < 0
            ? "O prazo da notificação venceu em {$data} e ela continua em aberto."
            : "A notificação tem prazo até {$data}.";

        $providencia = $n->providencia_exigida
            ? "\nProvidência exigida: {$n->providencia_exigida}"
            : '';

        return "{$abertura}\n\nDestinatário: {$destinatario}{$providencia}";
    }
}
