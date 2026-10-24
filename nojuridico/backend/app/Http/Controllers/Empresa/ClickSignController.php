<?php

namespace App\Http\Controllers\Empresa;

use App\Http\Controllers\Concerns\AutorizaAcaoDaEmpresa;
use App\Http\Controllers\Controller;
use App\Models\EmpresaClickSignConfig;
use App\Models\Documento;
use App\Models\DocumentoAssinatura;
use App\Models\DocumentoVinculo;
use App\Services\ClickSignService;
use App\Services\PdfConverterService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Storage;

class ClickSignController extends Controller
{
    use AutorizaAcaoDaEmpresa;

    /**
     * Obtém a configuração ClickSign da empresa
     * GET /empresa/clicksign/config
     */
    public function getConfig(Request $request)
    {
        if ($erro = $this->negarSemPermissao($request, 'arquivos.visualizar')) {
            return $erro;
        }

        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        $config = EmpresaClickSignConfig::where('empresa_id', $empresaId)->first();

        return response()->json([
            'configurado' => $config && $config->access_token ? true : false,
            'ambiente_producao' => $config?->ambiente_producao ?? false,
            'ativo' => $config?->ativo ?? false,
        ]);
    }

    /**
     * Salva a configuração ClickSign
     * POST /empresa/clicksign/config
     */
    public function saveConfig(Request $request)
    {
        if ($erro = $this->negarSemPermissao($request, 'configuracoes.editar')) {
            return $erro;
        }

        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        $validator = Validator::make($request->all(), [
            'access_token' => 'nullable|string',
            'ambiente_producao' => 'boolean',
            'ativo' => 'boolean',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $config = EmpresaClickSignConfig::updateOrCreate(
            ['empresa_id' => $empresaId],
            [
                'access_token' => $request->access_token,
                'ambiente_producao' => $request->ambiente_producao ?? false,
                'ativo' => $request->ativo ?? false,
            ]
        );

        return response()->json([
            'message' => 'Configuração salva com sucesso',
            'configurado' => $config->access_token ? true : false,
            'ambiente_producao' => $config->ambiente_producao,
            'ativo' => $config->ativo,
        ]);
    }

    /**
     * Testa a conexão com a ClickSign
     * POST /empresa/clicksign/testar
     */
    public function testarConexao(Request $request)
    {
        if ($erro = $this->negarSemPermissao($request, 'configuracoes.editar')) {
            return $erro;
        }

        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        $service = ClickSignService::forEmpresa($empresaId);
        if (!$service) {
            return response()->json([
                'sucesso' => false,
                'mensagem' => 'Configuração ClickSign não encontrada ou inativa',
            ]);
        }

        $resultado = $service->testarConexao();
        return response()->json($resultado);
    }

    /**
     * Envia documento para assinatura
     * POST /empresa/documentos/{id}/enviar-assinatura
     */
    public function enviarParaAssinatura(Request $request, int $documentoId)
    {
        if ($erro = $this->negarSemPermissao($request, 'arquivos.editar')) {
            return $erro;
        }

        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        $validator = Validator::make($request->all(), [
            'signatarios' => 'required|array|min:1',
            'signatarios.*.nome' => 'required|string',
            'signatarios.*.email' => 'required|email',
            'signatarios.*.telefone' => 'nullable|string',
            'signatarios.*.cpf' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        // Buscar documento
        $documento = Documento::where('id', $documentoId)
            ->where('empresa_id', $empresaId)
            ->first();

        if (!$documento) {
            return response()->json(['message' => 'Documento não encontrado'], 404);
        }

        // Verificar se já foi enviado
        $assinaturaExistente = DocumentoAssinatura::where('documento_id', $documentoId)
            ->whereIn('status', [DocumentoAssinatura::STATUS_ENVIADO, DocumentoAssinatura::STATUS_ASSINADO])
            ->first();

        if ($assinaturaExistente) {
            return response()->json([
                'message' => 'Documento já foi enviado para assinatura',
                'status' => $assinaturaExistente->status,
            ], 400);
        }

        // Obter service
        $service = ClickSignService::forEmpresa($empresaId);
        if (!$service) {
            return response()->json([
                'sucesso' => false,
                'mensagem' => 'Integração ClickSign não configurada. Configure em Configurações > ClickSign.',
            ], 400);
        }

        // Enviar para assinatura
        $resultado = $service->enviarParaAssinatura($documento, $request->signatarios);

        if ($resultado['sucesso']) {
            // Registrar histórico
            $nomesSignatarios = collect($request->signatarios)->pluck('nome')->implode(', ');
            $documento->registrarHistorico(
                'Enviado para assinatura digital',
                'Documento enviado via ClickSign para: ' . $nomesSignatarios,
                auth()->user()
            );

            return response()->json($resultado);
        }

        return response()->json($resultado, 400);
    }

    /**
     * Obtém status de assinatura do documento
     * GET /empresa/documentos/{id}/status-assinatura
     */
    public function statusAssinatura(Request $request, int $documentoId)
    {
        if ($erro = $this->negarSemPermissao($request, 'arquivos.visualizar')) {
            return $erro;
        }

        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        $documento = Documento::where('id', $documentoId)
            ->where('empresa_id', $empresaId)
            ->first();

        if (!$documento) {
            return response()->json(['message' => 'Documento não encontrado'], 404);
        }

        // Pega a assinatura mais relevante: assinado > enviado > outros, depois mais recente.
        // Importante: ignora canceladas (vindas de reenvios) para nao mostrar signatario obsoleto.
        $assinatura = DocumentoAssinatura::where('documento_id', $documentoId)
            ->where('status', '!=', DocumentoAssinatura::STATUS_CANCELADO)
            ->orderByRaw("CASE status WHEN 'assinado' THEN 1 WHEN 'enviado' THEN 2 ELSE 3 END")
            ->orderByDesc('enviado_em')
            ->orderByDesc('id')
            ->first();

        if (!$assinatura) {
            return response()->json([
                'enviado' => false,
                'status' => null,
            ]);
        }

        // Quando a assinatura esta marcada como assinado, garante que todos os signatarios
        // do retorno tambem aparecam como assinado (caso o aplicador nao tenha tocado todos)
        $signatariosOut = $assinatura->signatarios ?? [];
        if ($assinatura->status === DocumentoAssinatura::STATUS_ASSINADO) {
            foreach ($signatariosOut as &$sig) {
                $sig['status'] = 'assinado';
            }
            unset($sig);
        }

        return response()->json([
            'enviado' => true,
            'status' => $assinatura->status,
            'provider' => $assinatura->provider,
            'enviado_em' => $assinatura->enviado_em?->toISOString(),
            'assinado_em' => $assinatura->assinado_em?->toISOString(),
            'signatarios' => $signatariosOut,
        ]);
    }

    /**
     * Converte documento para PDF e retorna URL
     * POST /empresa/documentos/{id}/converter-pdf
     */
    public function converterParaPdf(Request $request, int $documentoId)
    {
        if ($erro = $this->negarSemPermissao($request, 'arquivos.visualizar')) {
            return $erro;
        }

        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        $documento = Documento::where('id', $documentoId)
            ->where('empresa_id', $empresaId)
            ->first();

        if (!$documento) {
            return response()->json(['message' => 'Documento não encontrado'], 404);
        }

        if (!$documento->arquivo_path) {
            return response()->json(['message' => 'Documento não possui arquivo anexado'], 400);
        }

        // Verificar extensão
        $extension = strtolower(pathinfo($documento->arquivo_path, PATHINFO_EXTENSION));

        // Se já é PDF, retorna diretamente
        if ($extension === 'pdf') {
            return response()->json([
                'sucesso' => true,
                'pdf_url' => Storage::disk('public')->url($documento->arquivo_path),
                'pdf_path' => $documento->arquivo_path,
            ]);
        }

        // Se é Word, converte
        if (in_array($extension, ['doc', 'docx'])) {
            $converter = new PdfConverterService();

            if (!$converter->isConversionAvailable()) {
                return response()->json([
                    'sucesso' => false,
                    'mensagem' => 'Conversão de PDF não disponível. Instale LibreOffice no servidor.',
                    'metodo' => $converter->getConversionMethod(),
                ], 400);
            }

            $pdfPath = $converter->convertWordToPdf($documento->arquivo_path);

            if (!$pdfPath) {
                return response()->json([
                    'sucesso' => false,
                    'mensagem' => 'Erro ao converter documento para PDF',
                ], 500);
            }

            // Atualizar documento com o caminho do PDF
            $documento->update(['arquivo_pdf_path' => $pdfPath]);

            return response()->json([
                'sucesso' => true,
                'pdf_url' => Storage::disk('public')->url($pdfPath),
                'pdf_path' => $pdfPath,
            ]);
        }

        return response()->json([
            'sucesso' => false,
            'mensagem' => 'Tipo de arquivo não suportado: ' . $extension,
        ], 400);
    }

    /**
     * Serve o PDF do documento com headers CORS apropriados
     * GET /empresa/documentos/{id}/pdf
     */
    public function servirPdf(Request $request, int $documentoId)
    {
        if ($erro = $this->negarSemPermissao($request, 'arquivos.visualizar')) {
            return $erro;
        }

        try {
            $empresaId = $this->getEmpresaId($request);
            if (!$empresaId) {
                return response()->json(['message' => 'Empresa não identificada'], 400)
                    ->header('Access-Control-Allow-Origin', '*');
            }

            $documento = Documento::where('id', $documentoId)
                ->where('empresa_id', $empresaId)
                ->first();

            if (!$documento) {
                return response()->json(['message' => 'Documento não encontrado'], 404)
                    ->header('Access-Control-Allow-Origin', '*');
            }

            // Verificar se tem PDF convertido
            $pdfPath = $documento->arquivo_pdf_path ?? $documento->arquivo_path;

            if (!$pdfPath || !Storage::disk('public')->exists($pdfPath)) {
                return response()->json(['message' => 'Arquivo PDF não encontrado: ' . $pdfPath], 404)
                    ->header('Access-Control-Allow-Origin', '*');
            }

            $content = Storage::disk('public')->get($pdfPath);
            $mimeType = Storage::disk('public')->mimeType($pdfPath);

            return response($content)
                ->header('Content-Type', $mimeType ?: 'application/pdf')
                ->header('Content-Disposition', 'inline; filename="documento.pdf"')
                ->header('Access-Control-Allow-Origin', '*')
                ->header('Access-Control-Allow-Methods', 'GET, OPTIONS')
                ->header('Access-Control-Allow-Headers', '*');
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Erro ao servir PDF',
                'error' => $e->getMessage(),
            ], 500)->header('Access-Control-Allow-Origin', '*');
        }
    }

    /**
     * Consulta eventos/status atualizado da assinatura
     * GET /empresa/documentos/{id}/eventos-assinatura
     */
    public function eventosAssinatura(Request $request, int $documentoId)
    {
        if ($erro = $this->negarSemPermissao($request, 'arquivos.visualizar')) {
            return $erro;
        }

        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        $documento = Documento::where('id', $documentoId)
            ->where('empresa_id', $empresaId)
            ->first();

        if (!$documento) {
            return response()->json(['message' => 'Documento não encontrado'], 404);
        }

        $assinatura = DocumentoAssinatura::where('documento_id', $documentoId)->first();

        if (!$assinatura || !$assinatura->clicksign_envelope_id) {
            return response()->json([
                'message' => 'Documento não foi enviado para assinatura digital',
            ], 400);
        }

        $service = ClickSignService::forEmpresa($empresaId);
        if (!$service) {
            return response()->json(['message' => 'Integração ClickSign não configurada'], 400);
        }

        // Consultar eventos do envelope na ClickSign
        $eventos = $service->consultarEventosEnvelope($assinatura->clicksign_envelope_id);

        // Consultar status atualizado do envelope
        $envelope = $service->consultarEnvelope($assinatura->clicksign_envelope_id);

        // Buscar TODAS as assinaturas do mesmo envelope (para sincronizar lotes)
        $todasAssinaturas = DocumentoAssinatura::where('clicksign_envelope_id', $assinatura->clicksign_envelope_id)->get();

        // Atualizar status local baseado no retorno
        if ($envelope) {
            $statusClickSign = $envelope['data']['attributes']['status'] ?? null;
            if ($statusClickSign === 'closed') {
                // Atualizar TODOS os documentos do envelope
                foreach ($todasAssinaturas as $ass) {
                    $signatarios = $ass->signatarios ?? [];
                    foreach ($signatarios as &$sig) {
                        $sig['status'] = 'assinado';
                    }

                    $ass->update([
                        'status' => DocumentoAssinatura::STATUS_ASSINADO,
                        'assinado_em' => now(),
                        'signatarios' => $signatarios,
                    ]);

                    $docRelacionado = Documento::find($ass->documento_id);
                    if ($docRelacionado) {
                        $docRelacionado->update(['status' => Documento::STATUS_ASSINADO]);
                        $docRelacionado->registrarHistorico(
                            'Documento assinado digitalmente',
                            'Todas as assinaturas foram coletadas via ClickSign',
                            auth()->user()
                        );
                    }
                }
            } elseif ($statusClickSign === 'canceled') {
                // Cancelar TODOS os documentos do envelope
                foreach ($todasAssinaturas as $ass) {
                    $ass->update(['status' => DocumentoAssinatura::STATUS_CANCELADO]);

                    $docRelacionado = Documento::find($ass->documento_id);
                    if ($docRelacionado) {
                        $docRelacionado->update(['status' => Documento::STATUS_CANCELADO]);
                        $docRelacionado->registrarHistorico(
                            'Assinatura cancelada',
                            'Processo de assinatura digital foi cancelado',
                            auth()->user()
                        );
                    }
                }
            } elseif ($statusClickSign === 'running') {
                // Tentar atualizar status individual dos signatários baseado nos eventos
                $eventosData = $eventos['data'] ?? [];

                Log::info('ClickSign - Processando eventos', [
                    'total_eventos' => count($eventosData),
                ]);

                // Atualizar signatários em TODOS os documentos do envelope
                foreach ($todasAssinaturas as $ass) {
                    $signatarios = $ass->signatarios ?? [];
                    $docRelacionado = Documento::find($ass->documento_id);

                    foreach ($eventosData as $evento) {
                        $tipoEvento = $evento['attributes']['name'] ?? '';
                        $signerData = $evento['attributes']['data']['signer'] ?? null;
                        $signerKey = $signerData['key'] ?? null;
                        $signerEmail = $signerData['email'] ?? null;

                        if (in_array($tipoEvento, ['sign', 'agree']) && ($signerKey || $signerEmail)) {
                            foreach ($signatarios as &$sig) {
                                $match = ($sig['id'] ?? '') === $signerKey ||
                                    ($sig['email'] ?? '') === $signerEmail;

                                if ($match && ($sig['status'] ?? '') !== 'assinado') {
                                    $sig['status'] = 'assinado';

                                    if ($docRelacionado) {
                                        $docRelacionado->registrarHistorico(
                                            'Signatário assinou',
                                            $sig['nome'] . ' assinou o documento via ClickSign',
                                            auth()->user()
                                        );
                                    }
                                }
                            }
                        }
                    }

                    $ass->update(['signatarios' => $signatarios]);
                }
            }
        }

        return response()->json([
            'sucesso' => true,
            'eventos' => $eventos['data'] ?? [],
            'envelope' => $envelope['data'] ?? null,
            'status_local' => $assinatura->fresh()->status,
        ]);
    }

    /**
     * Cancela assinatura digital
     * POST /empresa/documentos/{id}/cancelar-assinatura
     */
    public function cancelarAssinatura(Request $request, int $documentoId)
    {
        if ($erro = $this->negarSemPermissao($request, 'arquivos.editar')) {
            return $erro;
        }

        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        $documento = Documento::where('id', $documentoId)
            ->where('empresa_id', $empresaId)
            ->first();

        if (!$documento) {
            return response()->json(['message' => 'Documento não encontrado'], 404);
        }

        $assinatura = DocumentoAssinatura::where('documento_id', $documentoId)->first();

        if (!$assinatura || !$assinatura->clicksign_envelope_id) {
            return response()->json([
                'message' => 'Documento não foi enviado para assinatura digital',
            ], 400);
        }

        // Documentos assinados também podem ser cancelados se necessário

        $service = ClickSignService::forEmpresa($empresaId);
        if (!$service) {
            return response()->json(['message' => 'Integração ClickSign não configurada'], 400);
        }

        // Buscar TODAS as assinaturas do mesmo envelope (lote)
        $todasAssinaturas = DocumentoAssinatura::where('clicksign_envelope_id', $assinatura->clicksign_envelope_id)->get();
        $totalDocs = $todasAssinaturas->count();

        // Se documento já está assinado, apenas limpar registros locais (não pode cancelar na ClickSign)
        if ($assinatura->status === DocumentoAssinatura::STATUS_ASSINADO) {
            // Cancelar TODOS os documentos do mesmo envelope
            foreach ($todasAssinaturas as $ass) {
                $ass->update(['status' => DocumentoAssinatura::STATUS_CANCELADO]);
                $docRelacionado = Documento::find($ass->documento_id);
                if ($docRelacionado) {
                    $docRelacionado->update(['status' => Documento::STATUS_CANCELADO]);
                    $docRelacionado->registrarHistorico(
                        'Registro de assinatura removido',
                        'Status alterado para cancelado' . ($totalDocs > 1 ? " (lote de {$totalDocs} documentos)" : '') . ' (a assinatura na ClickSign permanece válida)',
                        auth()->user()
                    );
                }
            }

            return response()->json([
                'sucesso' => true,
                'message' => 'Status atualizado localmente' . ($totalDocs > 1 ? " para {$totalDocs} documento(s) do envelope" : '') . '. Nota: O documento original na ClickSign permanece assinado.',
            ]);
        }

        // Cancelar documento na ClickSign (apenas para documentos pendentes)
        // Cancela cada documento do envelope
        $todosOk = true;
        foreach ($todasAssinaturas as $ass) {
            $cancelado = $service->cancelarDocumento(
                $ass->clicksign_envelope_id,
                $ass->clicksign_document_id
            );
            if ($cancelado) {
                $ass->update(['status' => DocumentoAssinatura::STATUS_CANCELADO]);
                $docRelacionado = Documento::find($ass->documento_id);
                if ($docRelacionado) {
                    $docRelacionado->update(['status' => Documento::STATUS_CANCELADO]);
                    $docRelacionado->registrarHistorico(
                        'Assinatura cancelada pelo usuário',
                        'Processo de assinatura digital foi cancelado manualmente' . ($totalDocs > 1 ? " (lote de {$totalDocs} documentos)" : ''),
                        auth()->user()
                    );
                }
            } else {
                $todosOk = false;
            }
        }

        if ($todosOk) {
            return response()->json([
                'sucesso' => true,
                'message' => 'Assinatura cancelada com sucesso' . ($totalDocs > 1 ? " para {$totalDocs} documento(s) do envelope" : ''),
            ]);
        }

        return response()->json([
            'sucesso' => false,
            'message' => 'Erro ao cancelar alguns documentos na ClickSign',
        ], 400);
    }

    /**
     * Reenvia notificação para signatários
     * POST /empresa/documentos/{id}/reenviar-notificacao
     */
    public function reenviarNotificacao(Request $request, int $documentoId)
    {
        if ($erro = $this->negarSemPermissao($request, 'arquivos.editar')) {
            return $erro;
        }

        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        $documento = Documento::where('id', $documentoId)
            ->where('empresa_id', $empresaId)
            ->first();

        if (!$documento) {
            return response()->json(['message' => 'Documento não encontrado'], 404);
        }

        $assinatura = DocumentoAssinatura::where('documento_id', $documentoId)->first();

        if (!$assinatura || !$assinatura->clicksign_envelope_id) {
            return response()->json([
                'message' => 'Documento não foi enviado para assinatura digital',
            ], 400);
        }

        if ($assinatura->status !== DocumentoAssinatura::STATUS_ENVIADO) {
            return response()->json([
                'message' => 'Só é possível reenviar notificação para documentos pendentes de assinatura',
            ], 400);
        }

        $service = ClickSignService::forEmpresa($empresaId);
        if (!$service) {
            return response()->json(['message' => 'Integração ClickSign não configurada'], 400);
        }

        // Reenviar notificação para todos os signatários
        $enviado = $service->notificarTodosSignatarios($assinatura->clicksign_envelope_id);

        if ($enviado) {
            return response()->json([
                'sucesso' => true,
                'message' => 'Notificação reenviada com sucesso para todos os signatários',
            ]);
        }

        return response()->json([
            'sucesso' => false,
            'message' => 'Erro ao reenviar notificação',
        ], 400);
    }

    /**
     * Envia múltiplos documentos para assinatura em um único envelope
     * POST /empresa/documentos/enviar-assinatura-lote
     */
    public function enviarLoteParaAssinatura(Request $request)
    {
        if ($erro = $this->negarSemPermissao($request, 'arquivos.editar')) {
            return $erro;
        }

        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        $validator = Validator::make($request->all(), [
            'documento_ids' => 'required|array|min:1',
            'documento_ids.*' => 'required|integer',
            'signatarios' => 'required|array|min:1',
            'signatarios.*.nome' => 'required|string',
            'signatarios.*.email' => 'required|email',
            'signatarios.*.telefone' => 'nullable|string',
            'signatarios.*.cpf' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        // Buscar todos os documentos
        $documentos = Documento::where('empresa_id', $empresaId)
            ->whereIn('id', $request->documento_ids)
            ->get();

        if ($documentos->count() !== count($request->documento_ids)) {
            return response()->json(['message' => 'Um ou mais documentos não foram encontrados'], 404);
        }

        // Verificar se algum já foi enviado
        foreach ($documentos as $doc) {
            if (!$doc->arquivo_path) {
                return response()->json([
                    'message' => "O documento '{$doc->titulo}' não possui arquivo anexado",
                ], 400);
            }

            $assinaturaExistente = DocumentoAssinatura::where('documento_id', $doc->id)
                ->whereIn('status', [DocumentoAssinatura::STATUS_ENVIADO, DocumentoAssinatura::STATUS_ASSINADO])
                ->first();

            if ($assinaturaExistente) {
                return response()->json([
                    'message' => "O documento '{$doc->titulo}' já foi enviado para assinatura",
                ], 400);
            }
        }

        // Obter service
        $service = ClickSignService::forEmpresa($empresaId);
        if (!$service) {
            return response()->json([
                'sucesso' => false,
                'mensagem' => 'Integração ClickSign não configurada. Configure em Configurações > ClickSign.',
            ], 400);
        }

        // Enviar lote
        $resultado = $service->enviarLoteParaAssinatura($documentos->all(), $request->signatarios);

        if ($resultado['sucesso']) {
            // Registrar histórico em cada documento
            $nomesSignatarios = collect($request->signatarios)->pluck('nome')->implode(', ');
            foreach ($documentos as $doc) {
                $doc->registrarHistorico(
                    'Enviado para assinatura digital (lote)',
                    'Documento enviado via ClickSign em lote com ' . $documentos->count() . ' documento(s) para: ' . $nomesSignatarios,
                    auth()->user()
                );
            }

            // Auto-vincular todos os documentos do lote entre si
            if ($documentos->count() > 1) {
                $docIds = $documentos->pluck('id')->toArray();
                for ($i = 0; $i < count($docIds); $i++) {
                    for ($j = $i + 1; $j < count($docIds); $j++) {
                        // Verificar se vínculo já não existe
                        $vinculoExiste = DocumentoVinculo::where(function ($q) use ($docIds, $i, $j) {
                            $q->where('documento_id', $docIds[$i])
                                ->where('documento_vinculado_id', $docIds[$j]);
                        })->orWhere(function ($q) use ($docIds, $i, $j) {
                            $q->where('documento_id', $docIds[$j])
                                ->where('documento_vinculado_id', $docIds[$i]);
                        })->exists();

                        if (!$vinculoExiste) {
                            DocumentoVinculo::create([
                                'documento_id' => $docIds[$i],
                                'documento_vinculado_id' => $docIds[$j],
                                'tipo_vinculo' => 'envelope_assinatura',
                                'observacao' => 'Vinculado automaticamente por envio em lote para assinatura',
                            ]);
                        }
                    }
                }
            }

            return response()->json($resultado);
        }

        return response()->json($resultado, 400);
    }

    /**
     * Obtém o ID da empresa do usuário autenticado
     */
    /**
     * Empresa do contexto, ja validada pelo middleware `empresa.contexto`.
     *
     * Antes cada controller relia o header `X-Empresa-Id` por conta propria e
     * confiava nele. A resolucao e a checagem de vinculo agora acontecem uma
     * vez so, antes do controller rodar.
     */
    private function getEmpresaId(Request $request): ?int
    {
        return $request->attributes->get('empresa_id');
    }

}
