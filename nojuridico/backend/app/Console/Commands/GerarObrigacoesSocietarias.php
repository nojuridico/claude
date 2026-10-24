<?php

namespace App\Console\Commands;

use App\Models\Societario\Sociedade;
use App\Services\PermissaoService;
use App\Services\Societario\ObrigacaoGeradorService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * O passe diario do motor de obrigacoes (secao 9 da spec).
 *
 * Roda para toda sociedade ATIVA que ja tenha regra salva e cria as
 * competencias que ainda nao existem. E idempotente por natureza -- a chave e
 * `(sociedade_id, tipo, competencia)` --, entao rodar duas vezes no mesmo dia,
 * ou reprocessar depois de uma falha, nao duplica nada.
 *
 * Agendado as 06:30 em `routes/console.php`, uma hora antes dos alertas
 * (07:30): a obrigacao precisa existir antes de alguem poder ser avisado dela.
 *
 * Uma sociedade que estoura NAO derruba as outras: o erro vai para o log com o
 * id da sociedade e o laco continua. Um contrato social com data esquisita numa
 * empresa nao pode deixar as outras 300 sem agenda.
 */
class GerarObrigacoesSocietarias extends Command
{
    protected $signature = 'societario:gerar-obrigacoes
                            {--sociedade= : Gera apenas para esta sociedade (id)}';

    protected $description = 'Gera as obrigações societárias das competências ainda não criadas, a partir das regras de cada sociedade';

    public function handle(): int
    {
        $hoje = Carbon::today();

        $this->info('Gerando obrigações societárias para ' . $hoje->format('d/m/Y') . '...');

        $query = Sociedade::query()
            ->where('status', Sociedade::STATUS_ATIVA)
            ->whereHas('regra')
            ->with('regra')
            ->orderBy('empresa_id')
            ->orderBy('id');

        if ($id = $this->option('sociedade')) {
            $query->where('id', (int) $id);
        }

        $sociedades = 0;
        $criadas = 0;
        $puladas = 0;
        $falhas = 0;

        // Uma consulta de plano por empresa, nao uma por sociedade. O autor NAO
        // e cacheado assim de proposito: o segundo degrau da cascata e "quem
        // criou ESTA sociedade", que varia dentro da mesma empresa.
        $planoLibera = [];

        foreach ($query->cursor() as $sociedade) {
            $empresaId = (int) $sociedade->empresa_id;

            $planoLibera[$empresaId] ??= PermissaoService::planoTemModulo($empresaId, 'societario');

            if (! $planoLibera[$empresaId]) {
                $puladas++;
                continue;
            }

            // Sem usuario ativo na empresa nao ha autor para a obrigacao (e a
            // trilha exige um). Pular e avisar e melhor do que inventar autor.
            $autor = ObrigacaoGeradorService::autorPara($sociedade);

            if (! $autor) {
                $puladas++;
                $this->warn("  - Sociedade #{$sociedade->id}: empresa #{$empresaId} sem usuário ativo — pulada.");
                continue;
            }

            $sociedades++;

            try {
                $novas = ObrigacaoGeradorService::gerar($sociedade, $hoje, $autor);
            } catch (Throwable $e) {
                $falhas++;
                Log::error('Falha ao gerar obrigações societárias', [
                    'sociedade_id' => $sociedade->id,
                    'empresa_id' => $empresaId,
                    'erro' => $e->getMessage(),
                ]);
                $this->error("  ✗ Sociedade #{$sociedade->id}: {$e->getMessage()}");
                continue;
            }

            if ($novas->isNotEmpty()) {
                $criadas += $novas->count();
                $this->line("  ✓ Sociedade #{$sociedade->id}: {$novas->count()} obrigação(ões) gerada(s).");
            }
        }

        $this->info("Concluído! {$sociedades} sociedade(s) processada(s), {$criadas} obrigação(ões) criada(s)"
            . ($puladas ? ", {$puladas} pulada(s)" : '')
            . ($falhas ? ", {$falhas} com falha" : '')
            . '.');

        return self::SUCCESS;
    }
}
