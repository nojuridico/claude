<?php

namespace App\Console\Commands;

use App\Models\Notificacao;
use App\Models\Obrigacao;
use App\Models\User;
use Illuminate\Console\Command;
use Carbon\Carbon;
use App\Services\AvisoService;
use App\Services\PermissaoService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

class AlertarObrigacoesVencendo extends Command
{
    protected $signature = 'obrigacoes:alertar-vencimento';
    protected $description = 'Alerta sobre obrigações próximas do vencimento via email e notificação no sistema';

    public function handle(): int
    {
        $this->info('Verificando obrigações próximas do vencimento...');

        // Buscar todas as obrigações não notificadas cujos dias de alerta correspondem.
        // Inclui obrigacoes vencidas no dia anterior (para enviar aviso "1 dia apos").
        $obrigacoes = Obrigacao::with(['empresa', 'contrato', 'documento'])
            ->whereNotNull('data_validade')
            ->where('notificado', false)
            ->where('concluido', false)
            ->whereDate('data_validade', '>=', Carbon::today()->subDay())
            ->get();

        $this->info("Encontradas {$obrigacoes->count()} obrigações com datas futuras.");

        $notificadas = 0;

        // Cache de config por empresa
        $configCache = [];

        // Cache de modulos do plano por empresa (separado do ativo p/ legibilidade)
        $modulosCache = [];

        foreach ($obrigacoes as $obrigacao) {
            $empresaId = $obrigacao->empresa_id;

            // Pular se o plano ativo nao inclui o modulo de obrigacoes (= 'contratos').
            // Obrigacoes vivem dentro de Documentos/Contratos.
            if (!isset($modulosCache[$empresaId])) {
                $modulosCache[$empresaId] = PermissaoService::getModulosPlano($empresaId);
            }
            $modulosPlano = $modulosCache[$empresaId];
            if (!empty($modulosPlano) && !in_array('contratos', $modulosPlano, true)) {
                continue;
            }

            // Verificar se alertas de obrigações estão habilitados na empresa
            if (!isset($configCache[$empresaId])) {
                $empresa = $obrigacao->empresa;
                $alertasConfig = $empresa ? ($empresa->alertas_config ?? null) : null;
                $obrigacoesConfig = $alertasConfig['obrigacoes'] ?? null;
                $configCache[$empresaId] = $obrigacoesConfig['ativo'] ?? true;
            }

            if (!$configCache[$empresaId]) {
                continue;
            }

            $diasRestantes = (int) Carbon::today()->diffInDays($obrigacao->data_validade, false);

            // Dias configurados pelo usuario + 0 (no dia) e -1 (1 dia apos) sempre obrigatorios
            $diasAlerta = $obrigacao->alerta_dias ?? [];
            $diasObrigatorios = [0, -1];
            $candidatos = array_unique(array_merge($diasAlerta, $diasObrigatorios));

            if (empty($candidatos)) {
                continue;
            }

            foreach ($candidatos as $dias) {
                if ($diasRestantes == $dias) {
                    if ($this->criarNotificacao($obrigacao, $dias) > 0) {
                        $notificadas++;
                    }
                    break; // Só avalia um limiar por obrigação por execução
                }
            }
        }

        $this->info("Verificação concluída! {$notificadas} notificações criadas.");
        return Command::SUCCESS;
    }

    /**
     * `obrigacoes.receber_aviso` e a habilidade que ja existe para isto -- foi
     * criada para o aviso de CADASTRO da obrigacao (`ObrigacaoEmailService`) e
     * e a mesma pergunta aqui: quem quer saber de obrigacao. Mesma checagem
     * "ja avisado" por USUARIO do resto deste lote de correcao: por (obrigacao,
     * dias) sozinho travava a obrigacao inteira e deixava de fora quem ganhou
     * a habilidade depois da primeira execucao.
     *
     * @return Collection<int, User>
     */
    private function destinatariosPendentes(Obrigacao $obrigacao, int $dias): Collection
    {
        $jaAvisados = Notificacao::where('obrigacao_id', $obrigacao->id)
            ->where('dias_antes_vencimento', $dias)
            ->pluck('user_id')
            ->all();

        return AvisoService::equipeQuePode($obrigacao->empresa_id, 'obrigacoes.receber_aviso')
            ->filter(fn (User $u) => AvisoService::recebeAvisos($u, $obrigacao->empresa_id))
            ->reject(fn (User $u) => in_array($u->id, $jaAvisados, true))
            ->values();
    }

    /** @return int Quantas notificações (uma por destinatário) foram criadas. */
    private function criarNotificacao(Obrigacao $obrigacao, int $dias): int
    {
        $destinatarios = $this->destinatariosPendentes($obrigacao, $dias);

        if ($destinatarios->isEmpty()) {
            Log::info('Obrigação vencendo: nenhum destinatário elegível para o aviso, notificação não criada', [
                'obrigacao_id' => $obrigacao->id,
                'empresa_id' => $obrigacao->empresa_id,
                'dias_antes_vencimento' => $dias,
            ]);

            return 0;
        }

        $descricao = $obrigacao->descricao;
        $dataValidade = $obrigacao->data_validade->format('d/m/Y');
        $tipoVinculo = $obrigacao->contrato_id ? 'Documento' : 'Arquivo';
        $nomeVinculo = $obrigacao->contrato?->nome ?? $obrigacao->documento?->titulo ?? 'N/A';

        if ($dias > 0) {
            $titulo = "⚠️ Obrigação vence em {$dias} dia" . ($dias > 1 ? 's' : '');
        } elseif ($dias === 0) {
            $titulo = "⚠️ Obrigação vence HOJE";
        } else {
            $diasAtraso = abs($dias);
            $titulo = "🚨 Obrigação venceu há {$diasAtraso} dia" . ($diasAtraso > 1 ? 's' : '');
        }

        $mensagem = "{$descricao}\n\n{$tipoVinculo}: {$nomeVinculo}\nVencimento: {$dataValidade}";

        // AvisoService::despachar grava uma linha por destinatario. Antes a
        // linha nao tinha `user_id` -- virava aviso de EMPRESA que todo mundo
        // via no sino, mesmo quem nao tem `obrigacoes.receber_aviso`, e que
        // marcar como lida/excluir apagava para todo mundo, por ser uma unica
        // linha compartilhada.
        AvisoService::despachar(
            tipo: 'obrigacao_vencendo',
            titulo: $titulo,
            mensagem: $mensagem,
            empresaId: $obrigacao->empresa_id,
            vinculo: ['obrigacao_id' => $obrigacao->id, 'dias_antes_vencimento' => $dias],
            sino: $destinatarios,
        );

        $this->info("  ✓ Notificação criada para obrigação #{$obrigacao->id} ({$descricao}) — {$destinatarios->count()} destinatário(s)");

        return $destinatarios->count();
    }
}
