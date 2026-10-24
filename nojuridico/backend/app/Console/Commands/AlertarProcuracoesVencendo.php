<?php

namespace App\Console\Commands;

use App\Models\Notificacao;
use App\Models\Procuracao;
use App\Models\User;
use Illuminate\Console\Command;
use Carbon\Carbon;
use App\Services\AvisoService;
use App\Services\PermissaoService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

class AlertarProcuracoesVencendo extends Command
{
    protected $signature = 'procuracoes:alertar-vencimento';
    protected $description = 'Alerta sobre procurações vencendo via email e notificação (personalizável)';

    private const DIAS_ALERTA_PADRAO = [1, 2, 3, 4, 5, 10, 15, 30, 60, 90];

    public function handle(): int
    {
        $this->info('Verificando procurações próximas do vencimento...');

        $procuracoes = Procuracao::with(['empresa', 'outorgante', 'outorgado'])
            ->where('ativo', true)
            ->whereNotNull('data_validade')
            ->whereDate('data_validade', '>=', Carbon::today()->subDay())
            ->get();

        $this->info("Encontradas {$procuracoes->count()} procurações ativas com datas futuras.");

        $notificadas = 0;

        // Cache de config por empresa
        $configCache = [];

        foreach ($procuracoes as $procuracao) {
            $empresaId = $procuracao->empresa_id;

            // Obter config de alertas + modulos do plano da empresa (com cache)
            if (!isset($configCache[$empresaId])) {
                $empresa = $procuracao->empresa;
                $alertasConfig = $empresa->alertas_config ?? null;
                $procuracoesConfig = $alertasConfig['procuracoes'] ?? null;

                $configCache[$empresaId] = [
                    'ativo' => $procuracoesConfig['ativo'] ?? true,
                    'dias' => $procuracoesConfig['dias'] ?? self::DIAS_ALERTA_PADRAO,
                    'modulos_plano' => PermissaoService::getModulosPlano($empresaId),
                ];
            }

            $empresaConfig = $configCache[$empresaId];

            // Pular se o plano ativo da empresa nao inclui o modulo 'procuracoes'
            $modulosPlano = $empresaConfig['modulos_plano'];
            if (!empty($modulosPlano) && !in_array('procuracoes', $modulosPlano, true)) {
                continue;
            }

            // Pular se alertas de procurações estão desabilitados para esta empresa
            if (!$empresaConfig['ativo']) {
                continue;
            }

            $diasRestantes = (int) Carbon::today()->diffInDays($procuracao->data_validade, false);

            // Adiciona 0 (no dia) e -1 (1 dia apos) como dias obrigatorios sempre
            $diasCandidatos = array_unique(array_merge($empresaConfig['dias'], [0, -1]));

            foreach ($diasCandidatos as $dias) {
                if ($diasRestantes == $dias) {
                    if ($this->criarNotificacao($procuracao, $dias) > 0) {
                        $notificadas++;
                    }
                    break; // Só avalia um limiar por procuração por execução
                }
            }
        }

        $this->info("Verificação concluída! {$notificadas} notificações criadas.");
        return Command::SUCCESS;
    }

    /**
     * Mesmo criterio de AlertarCertidoesVencendo::destinatariosPendentes,
     * agora para o modulo de procuracoes: `procuracoes.editar` (quem cuida)
     * e crivo de recebimento, e a checagem de "ja avisado" e por usuario, nao
     * mais por (procuracao, dias) — senao quem entra na equipe depois da
     * primeira execucao nunca ganha o proprio aviso.
     *
     * @return Collection<int, User>
     */
    private function destinatariosPendentes(Procuracao $procuracao, int $dias): Collection
    {
        $jaAvisados = Notificacao::where('procuracao_id', $procuracao->id)
            ->where('dias_antes_vencimento', $dias)
            ->pluck('user_id')
            ->all();

        return AvisoService::equipeQuePode($procuracao->empresa_id, 'procuracoes.editar')
            ->filter(fn (User $u) => AvisoService::recebeAvisos($u, $procuracao->empresa_id))
            ->reject(fn (User $u) => in_array($u->id, $jaAvisados, true))
            ->values();
    }

    /** @return int Quantas notificações (uma por destinatário) foram criadas. */
    private function criarNotificacao(Procuracao $procuracao, int $dias): int
    {
        $destinatarios = $this->destinatariosPendentes($procuracao, $dias);

        if ($destinatarios->isEmpty()) {
            Log::info('Procuração vencendo: nenhum destinatário elegível para o aviso, notificação não criada', [
                'procuracao_id' => $procuracao->id,
                'empresa_id' => $procuracao->empresa_id,
                'dias_antes_vencimento' => $dias,
            ]);

            return 0;
        }

        $outorgante = $procuracao->outorgante?->nome_fantasia ?? $procuracao->outorgante?->razao_social ?? 'N/A';
        $outorgado = $procuracao->outorgado?->nome_fantasia ?? $procuracao->outorgado?->razao_social ?? 'N/A';
        $dataValidade = $procuracao->data_validade->format('d/m/Y');

        if ($dias > 0) {
            $titulo = "⚠️ Procuração vence em {$dias} dia" . ($dias > 1 ? 's' : '');
            $mensagem = "A procuração de {$outorgante} para {$outorgado} vence em {$dataValidade}.";
        } elseif ($dias === 0) {
            $titulo = "⚠️ Procuração vence HOJE";
            $mensagem = "A procuração de {$outorgante} para {$outorgado} vence hoje ({$dataValidade}).";
        } else {
            $diasAtraso = abs($dias);
            $titulo = "🚨 Procuração venceu há {$diasAtraso} dia" . ($diasAtraso > 1 ? 's' : '');
            $mensagem = "A procuração de {$outorgante} para {$outorgado} venceu em {$dataValidade}.";
        }

        // Por que AvisoService::despachar e nao Notificacao::create direto: o
        // defeito era exatamente esse -- a notificacao nao tinha `user_id`,
        // virava linha de EMPRESA que todo usuario via no sino (mesmo quem
        // nao mexe em procuracoes) e que marcar como lida/excluir apagava
        // para todo mundo, por ser uma unica linha compartilhada.
        AvisoService::despachar(
            tipo: 'procuracao_vencendo',
            titulo: $titulo,
            mensagem: $mensagem,
            empresaId: $procuracao->empresa_id,
            vinculo: ['procuracao_id' => $procuracao->id, 'dias_antes_vencimento' => $dias],
            sino: $destinatarios,
        );

        $this->info("  ✓ Notificação criada para procuração #{$procuracao->id} — {$destinatarios->count()} destinatário(s)");

        return $destinatarios->count();
    }
}
