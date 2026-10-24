<?php

namespace App\Console\Commands;

use App\Http\Controllers\Empresa\DocumentoController;
use App\Models\DocumentoAssinatura;
use App\Services\ClickSignService;
use App\Services\DocuSignService;
use App\Services\ZapSignService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class SincronizarStatusAssinaturas extends Command
{
    protected $signature = 'assinaturas:sincronizar-status';
    protected $description = 'Sincroniza automaticamente o status de assinaturas pendentes com ClickSign, ZapSign e DocuSign';

    /**
     * Teto de assinaturas pendentes processadas por provider em cada execução —
     * evita que um acúmulo grande prenda o cron por muito tempo (roda a cada
     * 15 min, então o que sobrar é pego na próxima passada).
     */
    private const TETO_POR_EXECUCAO = 100;

    private const PROVIDERS_SUPORTADOS = [
        DocumentoAssinatura::PROVIDER_CLICKSIGN,
        DocumentoAssinatura::PROVIDER_ZAPSIGN,
        DocumentoAssinatura::PROVIDER_DOCUSIGN,
    ];

    public function handle(): int
    {
        $this->sincronizarClickSign();
        $this->sincronizarZapSign();
        $this->sincronizarDocuSign();
        $this->alertarProvidersNaoSuportados();

        return self::SUCCESS;
    }

    /**
     * Pontos de extensão para os testes substituírem por dublês — por padrão
     * delegam para o mesmo factory estático (::forEmpresa) usado em todo o
     * resto da aplicação (inclusive no botão manual "Atualizar status").
     */
    protected function resolverClickSign(int $empresaId): ?ClickSignService
    {
        return ClickSignService::forEmpresa($empresaId);
    }

    protected function resolverZapSign(int $empresaId): ?ZapSignService
    {
        return ZapSignService::forEmpresa($empresaId);
    }

    protected function resolverDocuSign(int $empresaId): ?DocuSignService
    {
        return DocuSignService::forEmpresa($empresaId);
    }

    private function sincronizarClickSign(): void
    {
        $this->info('Sincronizando status de assinaturas pendentes (ClickSign)...');

        // Busca assinaturas ClickSign com status "enviado" (aguardando assinaturas)
        $assinaturas = DocumentoAssinatura::where('provider', DocumentoAssinatura::PROVIDER_CLICKSIGN)
            ->where('status', DocumentoAssinatura::STATUS_ENVIADO)
            ->whereNotNull('clicksign_envelope_id')
            ->with('documento')
            ->limit(self::TETO_POR_EXECUCAO)
            ->get();

        if ($assinaturas->isEmpty()) {
            $this->info('Nenhuma assinatura pendente encontrada.');
            return;
        }

        $this->info("Encontradas {$assinaturas->count()} assinatura(s) pendente(s).");

        $controller = new DocumentoController();
        // Agrupa pela empresa DONA DO DOCUMENTO — DocumentoAssinatura não tem
        // coluna empresa_id própria, só existe em Documento.
        $porEmpresa = $assinaturas
            ->filter(function (DocumentoAssinatura $ass) {
                if (!$ass->documento) {
                    Log::warning('[assinaturas:sincronizar-status] assinatura sem documento vinculado — pulando', [
                        'assinatura_id' => $ass->id,
                    ]);
                    return false;
                }
                return true;
            })
            ->groupBy(fn (DocumentoAssinatura $ass) => $ass->documento->empresa_id);

        $atualizados = 0;
        $erros = 0;

        foreach ($porEmpresa as $empresaId => $assinaturasEmpresa) {
            $service = $this->resolverClickSign((int) $empresaId);
            if (!$service) {
                $this->warn("Empresa {$empresaId}: integração ClickSign não configurada — pulando.");
                continue;
            }

            // Agrupa por envelope para evitar consultas duplicadas no mesmo envelope (lotes)
            $porEnvelope = $assinaturasEmpresa->groupBy('clicksign_envelope_id');

            foreach ($porEnvelope as $envelopeId => $assinaturasEnvelope) {
                try {
                    $envelope = $service->consultarEnvelope($envelopeId);
                    $eventos  = $service->consultarEventosEnvelope($envelopeId);

                    if (!$envelope) {
                        $this->warn("Envelope {$envelopeId}: não encontrado na ClickSign.");
                        continue;
                    }

                    $statusClickSign = $envelope['data']['attributes']['status'] ?? null;
                    // Guarda status + signatarios (nao só status): o branch "running"
                    // do ClickSign só mexe em signatarios (assinatura parcial), então
                    // comparar só o status escondia esse progresso da contagem/log.
                    $estadoAntes = $assinaturasEnvelope->mapWithKeys(fn ($a) => [
                        $a->id => $a->status . '|' . json_encode($a->signatarios),
                    ])->all();

                    // Reusa o mesmo método aplicado pelo botão manual "Atualizar
                    // status" — evita duplicar a lógica de transição de status.
                    $controller->aplicarStatusClickSign($assinaturasEnvelope, $statusClickSign, $eventos['data'] ?? []);

                    foreach ($assinaturasEnvelope as $ass) {
                        $antes = $estadoAntes[$ass->id] ?? null;
                        $statusAntesDoAss = $antes !== null ? explode('|', $antes, 2)[0] : null;
                        $depois = $ass->status . '|' . json_encode($ass->signatarios);

                        if ($depois === $antes) {
                            continue;
                        }

                        $atualizados++;
                        if ($ass->status !== $statusAntesDoAss) {
                            $this->info("Envelope {$envelopeId}: documento #{$ass->documento_id} atualizado para {$ass->status}.");
                        } else {
                            $this->info("Envelope {$envelopeId}: signatários do documento #{$ass->documento_id} atualizados.");
                        }
                    }
                } catch (\Throwable $e) {
                    $erros++;
                    Log::error('[assinaturas:sincronizar-status] Erro ao processar envelope', [
                        'envelope_id' => $envelopeId,
                        'empresa_id'  => $empresaId,
                        'error'       => $e->getMessage(),
                    ]);
                    $this->error("Envelope {$envelopeId}: erro — {$e->getMessage()}");
                }
            }
        }

        $this->info("Concluído. Atualizados: {$atualizados} | Erros: {$erros}");

        Log::info('[assinaturas:sincronizar-status] Sincronização concluída (ClickSign)', [
            'pendentes'   => $assinaturas->count(),
            'atualizados' => $atualizados,
            'erros'       => $erros,
        ]);
    }

    private function sincronizarZapSign(): void
    {
        $this->info('Sincronizando status de assinaturas pendentes (ZapSign)...');

        $assinaturas = DocumentoAssinatura::where('provider', DocumentoAssinatura::PROVIDER_ZAPSIGN)
            ->where('status', DocumentoAssinatura::STATUS_ENVIADO)
            ->whereNotNull('provider_document_id')
            ->with('documento')
            ->limit(self::TETO_POR_EXECUCAO)
            ->get();

        if ($assinaturas->isEmpty()) {
            $this->info('Nenhuma assinatura pendente encontrada.');
            return;
        }

        $this->info("Encontradas {$assinaturas->count()} assinatura(s) pendente(s).");

        $controller = new DocumentoController();
        $atualizados = 0;
        $erros = 0;

        $porEmpresa = $assinaturas
            ->filter(function (DocumentoAssinatura $ass) {
                if (!$ass->documento) {
                    Log::warning('[assinaturas:sincronizar-status] assinatura sem documento vinculado — pulando', [
                        'assinatura_id' => $ass->id,
                    ]);
                    return false;
                }
                return true;
            })
            ->groupBy(fn (DocumentoAssinatura $ass) => $ass->documento->empresa_id);

        foreach ($porEmpresa as $empresaId => $assinaturasEmpresa) {
            $service = $this->resolverZapSign((int) $empresaId);
            if (!$service) {
                $this->warn("Empresa {$empresaId}: integração ZapSign não configurada — pulando.");
                continue;
            }

            foreach ($assinaturasEmpresa as $ass) {
                try {
                    $data = $service->consultarStatus((string) $ass->provider_document_id);
                    if (!$data) {
                        $this->warn("Documento {$ass->provider_document_id}: não encontrado na ZapSign.");
                        continue;
                    }

                    $statusAntes = $ass->status;
                    $controller->aplicarStatusZapSign($ass, $data);
                    $ass->refresh();

                    if ($ass->status !== $statusAntes) {
                        $atualizados++;
                        $this->info("Documento #{$ass->documento_id}: status atualizado para {$ass->status}.");
                    }
                } catch (\Throwable $e) {
                    $erros++;
                    Log::error('[assinaturas:sincronizar-status] Erro ao processar documento ZapSign', [
                        'provider_document_id' => $ass->provider_document_id,
                        'empresa_id' => $empresaId,
                        'error' => $e->getMessage(),
                    ]);
                    $this->error("Documento {$ass->provider_document_id}: erro — {$e->getMessage()}");
                }
            }
        }

        $this->info("Concluído. Atualizados: {$atualizados} | Erros: {$erros}");

        Log::info('[assinaturas:sincronizar-status] Sincronização concluída (ZapSign)', [
            'pendentes'   => $assinaturas->count(),
            'atualizados' => $atualizados,
            'erros'       => $erros,
        ]);
    }

    private function sincronizarDocuSign(): void
    {
        $this->info('Sincronizando status de assinaturas pendentes (DocuSign)...');

        $assinaturas = DocumentoAssinatura::where('provider', DocumentoAssinatura::PROVIDER_DOCUSIGN)
            ->where('status', DocumentoAssinatura::STATUS_ENVIADO)
            ->whereNotNull('provider_envelope_id')
            ->with('documento')
            ->limit(self::TETO_POR_EXECUCAO)
            ->get();

        if ($assinaturas->isEmpty()) {
            $this->info('Nenhuma assinatura pendente encontrada.');
            return;
        }

        $this->info("Encontradas {$assinaturas->count()} assinatura(s) pendente(s).");

        $controller = new DocumentoController();
        $atualizados = 0;
        $erros = 0;

        $porEmpresa = $assinaturas
            ->filter(function (DocumentoAssinatura $ass) {
                if (!$ass->documento) {
                    Log::warning('[assinaturas:sincronizar-status] assinatura sem documento vinculado — pulando', [
                        'assinatura_id' => $ass->id,
                    ]);
                    return false;
                }
                return true;
            })
            ->groupBy(fn (DocumentoAssinatura $ass) => $ass->documento->empresa_id);

        foreach ($porEmpresa as $empresaId => $assinaturasEmpresa) {
            $service = $this->resolverDocuSign((int) $empresaId);
            if (!$service) {
                $this->warn("Empresa {$empresaId}: integração DocuSign não configurada — pulando.");
                continue;
            }

            foreach ($assinaturasEmpresa as $ass) {
                try {
                    $data = $service->consultarStatus((string) $ass->provider_envelope_id);
                    if (!$data) {
                        $this->warn("Envelope {$ass->provider_envelope_id}: não encontrado na DocuSign.");
                        continue;
                    }

                    $statusAntes = $ass->status;
                    $controller->aplicarStatusDocuSign($ass, $data);
                    $ass->refresh();

                    if ($ass->status !== $statusAntes) {
                        $atualizados++;
                        $this->info("Documento #{$ass->documento_id}: status atualizado para {$ass->status}.");
                    }
                } catch (\Throwable $e) {
                    $erros++;
                    Log::error('[assinaturas:sincronizar-status] Erro ao processar envelope DocuSign', [
                        'envelope_id' => $ass->provider_envelope_id,
                        'empresa_id' => $empresaId,
                        'error' => $e->getMessage(),
                    ]);
                    $this->error("Envelope {$ass->provider_envelope_id}: erro — {$e->getMessage()}");
                }
            }
        }

        $this->info("Concluído. Atualizados: {$atualizados} | Erros: {$erros}");

        Log::info('[assinaturas:sincronizar-status] Sincronização concluída (DocuSign)', [
            'pendentes'   => $assinaturas->count(),
            'atualizados' => $atualizados,
            'erros'       => $erros,
        ]);
    }

    /**
     * Assinaturas pendentes com um provider fora de clicksign/zapsign/docusign
     * não têm consulta implementada — não dá pra sincronizar, então só loga
     * pra ficar visível (evita silêncio total) e segue sem quebrar o comando.
     */
    private function alertarProvidersNaoSuportados(): void
    {
        $orfas = DocumentoAssinatura::where('status', DocumentoAssinatura::STATUS_ENVIADO)
            ->whereNotIn('provider', self::PROVIDERS_SUPORTADOS)
            ->limit(self::TETO_POR_EXECUCAO)
            ->get();

        foreach ($orfas as $ass) {
            $this->warn("Documento #{$ass->documento_id}: provider '{$ass->provider}' sem consulta automática implementada — pulando.");
            Log::warning('[assinaturas:sincronizar-status] provider sem consulta implementada — pulando', [
                'assinatura_id' => $ass->id,
                'documento_id'  => $ass->documento_id,
                'provider'      => $ass->provider,
            ]);
        }
    }
}
