<?php

namespace App\Console\Commands;

use App\Models\Certidao;
use App\Models\Notificacao;
use App\Models\User;
use Illuminate\Console\Command;
use Carbon\Carbon;
use App\Services\AvisoService;
use App\Services\PermissaoService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

class AlertarCertidoesVencendo extends Command
{
    protected $signature = 'certidoes:alertar-vencimento';
    protected $description = 'Alerta sobre certidões próximas do vencimento via email e notificação no sistema (personalizável)';

    // Dias padrão caso a empresa não tenha configuração
    private const DIAS_ALERTA_PADRAO = [1, 2, 3, 4, 5, 10, 15, 30, 60, 90];

    public function handle(): int
    {
        $this->info('Verificando certidões próximas do vencimento...');

        // Buscar certidões ativas com data de vencimento futura ou ate 1 dia atras
        // (para enviar aviso "1 dia apos" do vencimento).
        $certidoes = Certidao::with(['empresa'])
            ->whereNotNull('data_vencimento')
            ->where('ativa', true)
            ->whereDate('data_vencimento', '>=', Carbon::today()->subDay())
            ->get();

        $this->info("Encontradas {$certidoes->count()} certidões ativas com datas futuras.");

        $notificadas = 0;

        // Cache de config por empresa
        $configCache = [];

        foreach ($certidoes as $certidao) {
            $empresaId = $certidao->empresa_id;

            // Obter config de alertas + modulos do plano da empresa (com cache)
            if (!isset($configCache[$empresaId])) {
                $empresa = $certidao->empresa;
                $alertasConfig = $empresa->alertas_config ?? null;
                $certidoesConfig = $alertasConfig['certidoes'] ?? null;

                $configCache[$empresaId] = [
                    'ativo' => $certidoesConfig['ativo'] ?? true,
                    'dias' => $certidoesConfig['dias'] ?? self::DIAS_ALERTA_PADRAO,
                    'modulos_plano' => PermissaoService::getModulosPlano($empresaId),
                ];
            }

            $empresaConfig = $configCache[$empresaId];

            // Pular se o plano ativo da empresa nao inclui o modulo 'certidoes'.
            // (Lista vazia = compat: empresa sem plano com modulos, libera tudo)
            $modulosPlano = $empresaConfig['modulos_plano'];
            if (!empty($modulosPlano) && !in_array('certidoes', $modulosPlano, true)) {
                continue;
            }

            // Pular se alertas de certidões estão desabilitados para esta empresa
            if (!$empresaConfig['ativo']) {
                continue;
            }

            $diasRestantes = (int) Carbon::today()->diffInDays($certidao->data_vencimento, false);

            // Adiciona 0 (no dia) e -1 (1 dia apos) como dias obrigatorios sempre
            $diasCandidatos = array_unique(array_merge($empresaConfig['dias'], [0, -1]));

            foreach ($diasCandidatos as $dias) {
                if ($diasRestantes == $dias) {
                    if ($this->criarNotificacao($certidao, $dias) > 0) {
                        $notificadas++;
                    }
                    break; // Só avalia um limiar por certidão por execução
                }
            }
        }

        $this->info("Verificação concluída! {$notificadas} notificações criadas.");
        return Command::SUCCESS;
    }

    /**
     * Quem ja tem a notificacao deste limiar para esta certidao, menos quem
     * nao cuida de certidoes ou desligou os avisos.
     *
     * O defeito que isto corrige: a notificacao nao tinha `user_id`, virava
     * uma linha de EMPRESA que todo usuario da plataforma via no sino --
     * mesmo perfil sem a habilidade de mexer em certidoes -- e que marcar
     * como lida ou excluir apagava para todo mundo, por ser uma unica linha
     * compartilhada.
     *
     * A checagem de "ja avisado" agora e por USUARIO: antes bastava existir
     * UMA linha (certidao, dias) para travar a certidao inteira. Um usuario
     * que ganhou a habilidade depois da primeira execucao (ex.: entrou na
     * equipe) nunca receberia o proprio aviso, porque a linha da empresa ja
     * existia.
     *
     * @return Collection<int, User>
     */
    private function destinatariosPendentes(Certidao $certidao, int $dias): Collection
    {
        $jaAvisados = Notificacao::where('certidao_id', $certidao->id)
            ->where('dias_antes_vencimento', $dias)
            ->pluck('user_id')
            ->all();

        return AvisoService::equipeQuePode($certidao->empresa_id, 'certidoes.editar')
            ->filter(fn (User $u) => AvisoService::recebeAvisos($u, $certidao->empresa_id))
            ->reject(fn (User $u) => in_array($u->id, $jaAvisados, true))
            ->values();
    }

    /** @return int Quantas notificações (uma por destinatário) foram criadas. */
    private function criarNotificacao(Certidao $certidao, int $dias): int
    {
        $destinatarios = $this->destinatariosPendentes($certidao, $dias);

        if ($destinatarios->isEmpty()) {
            // Sem ninguem elegivel (ou todos ja avisados): nao cria linha
            // orfa nenhuma. Silencio aqui e esperado no dia a dia (empresa
            // sem ninguem com a habilidade de certidoes); o log serve para
            // diagnosticar o caso real de defeito.
            Log::info('Certidão vencendo: nenhum destinatário elegível para o aviso, notificação não criada', [
                'certidao_id' => $certidao->id,
                'empresa_id' => $certidao->empresa_id,
                'dias_antes_vencimento' => $dias,
            ]);

            return 0;
        }

        $dataValidade = $certidao->data_vencimento->format('d/m/Y');

        if ($dias > 0) {
            $titulo = "⚠️ Certidão vence em {$dias} dia" . ($dias > 1 ? 's' : '');
        } elseif ($dias === 0) {
            $titulo = "⚠️ Certidão vence HOJE";
        } else {
            $diasAtraso = abs($dias);
            $titulo = "🚨 Certidão venceu há {$diasAtraso} dia" . ($diasAtraso > 1 ? 's' : '');
        }

        $mensagem = "{$certidao->nome}\n\nÓrgão: {$certidao->orgao_emissor}\nCategoria: {$certidao->categoria}\nVencimento: {$dataValidade}";

        AvisoService::despachar(
            tipo: 'certidao_vencendo',
            titulo: $titulo,
            mensagem: $mensagem,
            empresaId: $certidao->empresa_id,
            vinculo: ['certidao_id' => $certidao->id, 'dias_antes_vencimento' => $dias],
            sino: $destinatarios,
        );

        $this->info("  ✓ Notificação criada para certidão #{$certidao->id} ({$certidao->nome}) — {$destinatarios->count()} destinatário(s)");

        return $destinatarios->count();
    }
}
