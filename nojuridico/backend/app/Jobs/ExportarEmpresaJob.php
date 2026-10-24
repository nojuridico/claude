<?php

namespace App\Jobs;

use App\Models\ExportacaoEmpresa;
use App\Services\ExportacaoEmpresaService;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Log;

/**
 * Roda a exportacao pesada (dump SQL + copia de arquivos + zip) depois
 * da resposta HTTP ja ter sido enviada ao navegador (dispatch(...)->afterResponse()),
 * pra empresas com muitos dados nao estourarem o timeout da requisicao.
 * Nao implementa ShouldQueue de proposito: nao depende de worker de fila rodando.
 */
class ExportarEmpresaJob
{
    use Dispatchable;

    public function __construct(private int $exportacaoId)
    {
    }

    public function handle(): void
    {
        $exportacao = ExportacaoEmpresa::find($this->exportacaoId);
        if (!$exportacao) {
            return;
        }

        $exportacao->update(['status' => 'processando']);

        try {
            set_time_limit(0);

            $zipPath = (new ExportacaoEmpresaService())->gerarZip($exportacao->empresa_id);
            $empresa = $exportacao->empresa;

            $nomeArquivo = 'export_' . \Illuminate\Support\Str::slug($empresa?->nome_fantasia ?: $empresa?->razao_social ?: $exportacao->empresa_id) . '_' . date('Ymd_His') . '.zip';

            $exportacao->update([
                'status' => 'concluido',
                'caminho_arquivo' => $zipPath,
                'nome_arquivo' => $nomeArquivo,
                'concluido_em' => now(),
            ]);
        } catch (\Throwable $e) {
            Log::error('Erro ao gerar exportacao da empresa: ' . $e->getMessage(), ['empresa_id' => $exportacao->empresa_id]);
            $exportacao->update([
                'status' => 'erro',
                'mensagem_erro' => $e->getMessage(),
            ]);
        }
    }
}
