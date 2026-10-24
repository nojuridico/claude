<?php

namespace App\Console\Commands;

use App\Models\DocumentoArDigitalEnvio;
use App\Models\User;
use App\Services\AvisoService;
use App\Services\GreenSignService;
use App\Services\NotificacaoExtrajudicialAvisoService;
use App\Services\NotificacaoExtrajudicialSyncService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class SincronizarStatusArDigital extends Command
{
    protected $signature = 'ar-digital:sincronizar-status';

    protected $description = 'Sincroniza status de envios AR digital GreenSign pendentes';

    public function handle(): int
    {
        $envios = DocumentoArDigitalEnvio::whereIn('status', [
            DocumentoArDigitalEnvio::STATUS_ENVIADO,
            DocumentoArDigitalEnvio::STATUS_ENTREGUE,
        ])->orderBy('enviado_em')->limit(200)->get();

        $total = 0;

        foreach ($envios as $envio) {
            $service = GreenSignService::forEmpresa($envio->empresa_id);
            if (!$service) {
                continue;
            }

            try {
                $service->sincronizarEnvio($envio);
                $total++;
                // O envio já foi persistido por sincronizarEnvio: o ->fresh()
                // garante que a sincronização das notificações leia o array
                // `destinatarios` recém-gravado, não a cópia em memória.
                NotificacaoExtrajudicialSyncService::sincronizar(
                    $envio->fresh(),
                    NotificacaoExtrajudicialAvisoService::aoSincronizar(...)
                );
                $this->alertarPrazoVencido($envio->fresh());
            } catch (\Throwable $e) {
                Log::error('[ar-digital:sincronizar] erro', [
                    'envio_id' => $envio->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $this->info("Sincronizados {$total} envio(s) AR digital.");
        return self::SUCCESS;
    }

    private function alertarPrazoVencido(DocumentoArDigitalEnvio $envio): void
    {
        if ($envio->prazo_alerta_enviado || !$envio->estaComPrazoVencido()) {
            return;
        }

        $pendentes = collect($envio->destinatarios ?? [])
            ->filter(fn ($d) => ($d['status'] ?? '') !== DocumentoArDigitalEnvio::STATUS_VISUALIZADO)
            ->pluck('email')
            ->implode(', ');

        $empresaId = (int) $envio->empresa_id;

        // Antes esta notificacao nao tinha `user_id` -- virava uma linha de
        // EMPRESA que todo usuario da plataforma via no sino, mesmo quem nao
        // cuida de notificacao extrajudicial, e que marcar como lida/excluir
        // apagava para todo mundo, por ser uma unica linha compartilhada.
        // `podemCuidarDasNotificacoes` e o mesmo publico que o resto do modulo
        // usa (editar/gerenciar); falta so o crivo de recebimento, que
        // `despachar` aplica ao gravar.
        $destinatarios = NotificacaoExtrajudicialAvisoService::podemCuidarDasNotificacoes($empresaId)
            ->filter(fn (User $u) => AvisoService::recebeAvisos($u, $empresaId))
            ->values();

        if ($destinatarios->isEmpty()) {
            Log::info('AR digital: prazo vencido sem destinatario elegivel, notificacao nao criada', [
                'envio_id' => $envio->id,
                'empresa_id' => $empresaId,
            ]);
        } else {
            AvisoService::despachar(
                tipo: 'greensign_prazo_vencido',
                titulo: 'Prazo de retorno vencido',
                mensagem: "O prazo de retorno do envio \"{$envio->assunto}\" venceu e o(s) destinatário(s) {$pendentes} ainda não se manifestou(aram).",
                empresaId: $empresaId,
                sino: $destinatarios,
            );
        }

        // Marca o envio como avisado independente de ter achado destinatario:
        // o alerta e sobre ESTE envio, e refazer a checagem hora apos hora sem
        // nunca conseguir avisar ninguem so repetiria o mesmo log sem ganho.
        $envio->prazo_alerta_enviado = true;
        $envio->save();
    }
}
