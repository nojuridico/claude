<?php

namespace App\Http\Controllers\Empresa;

use App\Http\Controllers\Controller;
use App\Models\Procuracao;
use App\Models\UserEmpresa;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use App\Models\ConfiguracaoSaas;
use App\Services\PermissaoService;

class ProcuracaoController extends Controller
{
    /**
     * Verificar se o usuário tem permissão (is_owner ou tem habilidade)
     */
    /**
     * Obter empresa_id da sessão/request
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


    /**
     * Listar procurações da empresa
     */
    public function index(Request $request)
    {
        try {
            $empresaId = $this->getEmpresaId($request);

            if (!$empresaId) {
                return response()->json(['message' => 'Empresa não identificada'], 400);
            }

            if (!PermissaoService::pode($request->user(), $empresaId, 'procuracoes.visualizar')) {
                return response()->json(['message' => 'Sem permissão para visualizar procurações'], 403);
            }

            $query = Procuracao::with(['outorgante', 'outorgado', 'tags:id,nome,cor'])
                ->where('empresa_id', $empresaId);

            // Filtros
            if ($request->filled('risco')) {
                $query->where('risco', $request->risco);
            }

            if ($request->filled('ativo')) {
                $query->where('ativo', $request->boolean('ativo'));
            }

            if ($request->filled('vencidas')) {
                if ($request->boolean('vencidas')) {
                    $query->whereDate('data_validade', '<', now());
                } else {
                    $query->where(function ($q) {
                        $q->whereNull('data_validade')
                            ->orWhereDate('data_validade', '>=', now());
                    });
                }
            }

            if ($request->filled('em_uso')) {
                $query->where('em_uso', $request->boolean('em_uso'));
            }

            // Ajustes 09/26 (prioridade especial -- tags): filtro NO
            // SERVIDOR, via whereHas -- ver o mesmo comentario em
            // DocumentoController::index sobre o defeito das Certidões.
            if ($request->filled('tag_ids')) {
                $tagIds = array_filter((array) $request->input('tag_ids'), fn ($v) => $v !== null && $v !== '');
                if (!empty($tagIds)) {
                    $query->whereHas('tags', fn ($q) => $q->whereIn('tags.id', $tagIds));
                }
            }

            if ($request->filled('search')) {
                $search = $request->search;
                $query->where(function ($q) use ($search) {
                    $q->whereHas('outorgante', function ($sq) use ($search) {
                        $sq->where('nome_fantasia', 'like', "%{$search}%")
                            ->orWhere('razao_social', 'like', "%{$search}%");
                    })
                        ->orWhereHas('outorgado', function ($sq) use ($search) {
                            $sq->where('nome_fantasia', 'like', "%{$search}%")
                                ->orWhere('razao_social', 'like', "%{$search}%");
                        })
                        ->orWhere('poderes_outorgados', 'like', "%{$search}%")
                        ->orWhere('codigo_controle', 'like', "%{$search}%");
                });
            }

            $procuracoes = $query->orderBy('data_validade', 'asc')
                ->orderBy('created_at', 'desc')
                ->paginate(20);

            return response()->json($procuracoes);
        } catch (\Exception $e) {
            Log::error('Erro ao listar procurações: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao carregar procurações'], 500);
        }
    }

    /**
     * Criar nova procuração
     */
    public function store(Request $request)
    {
        $empresaId = $this->getEmpresaId($request);

        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        if (!PermissaoService::pode($request->user(), $empresaId, 'procuracoes.cadastrar')) {
            return response()->json(['message' => 'Sem permissão para criar procurações'], 403);
        }

        $validated = $request->validate([
            'parte_outorgante_id' => 'required|exists:partes,id',
            'parte_outorgado_id' => 'required|exists:partes,id|different:parte_outorgante_id',
            'poderes_outorgados' => 'nullable|string',
            'data_emissao' => 'nullable|date',
            'data_validade' => 'nullable|date|after_or_equal:data_emissao',
            'risco' => 'required|in:baixo,medio,alto',
            'ativo' => 'boolean',
            'em_uso' => 'boolean',
        ]);

        try {
            $procuracao = DB::transaction(function () use ($validated, $empresaId) {
                return Procuracao::create([
                    ...$validated,
                    'empresa_id' => $empresaId,
                    'ativo' => $validated['ativo'] ?? true,
                ]);
            });

            return response()->json([
                'message' => 'Procuração criada com sucesso!',
                'procuracao' => $procuracao->load(['outorgante', 'outorgado'])
            ], 201);
        } catch (\Exception $e) {
            Log::error('Erro ao criar procuração: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao criar procuração. Tente novamente.'], 500);
        }
    }

    /**
     * Exibir uma procuração
     */
    public function show(Request $request, $id)
    {
        try {
            $procuracao = Procuracao::with(['outorgante', 'outorgado', 'tags:id,nome,cor'])->findOrFail($id);

            if (!PermissaoService::pode($request->user(), $procuracao->empresa_id, 'procuracoes.visualizar')) {
                return response()->json(['message' => 'Sem permissão para visualizar esta procuração'], 403);
            }

            return response()->json($procuracao);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['message' => 'Procuração não encontrada'], 404);
        } catch (\Exception $e) {
            Log::error('Erro ao buscar procuração: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao buscar procuração'], 500);
        }
    }

    /**
     * Atualizar procuração
     */
    public function update(Request $request, $id)
    {
        try {
            $procuracao = Procuracao::findOrFail($id);

            if (!PermissaoService::pode($request->user(), $procuracao->empresa_id, 'procuracoes.editar')) {
                return response()->json(['message' => 'Sem permissão para editar esta procuração'], 403);
            }

            $validated = $request->validate([
                'parte_outorgante_id' => 'required|exists:partes,id',
                'parte_outorgado_id' => 'required|exists:partes,id|different:parte_outorgante_id',
                'poderes_outorgados' => 'nullable|string',
                'data_emissao' => 'nullable|date',
                'data_validade' => 'nullable|date|after_or_equal:data_emissao',
                'risco' => 'required|in:baixo,medio,alto',
                'ativo' => 'boolean',
                'em_uso' => 'boolean',
            ]);

            DB::transaction(function () use ($procuracao, $validated) {
                $procuracao->update($validated);
            });

            return response()->json([
                'message' => 'Procuração atualizada com sucesso!',
                'procuracao' => $procuracao->fresh(['outorgante', 'outorgado'])
            ]);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['message' => 'Procuração não encontrada'], 404);
        } catch (\Exception $e) {
            Log::error('Erro ao atualizar procuração: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao atualizar procuração. Tente novamente.'], 500);
        }
    }

    /**
     * Excluir procuração
     */
    public function destroy(Request $request, $id)
    {
        try {
            $procuracao = Procuracao::findOrFail($id);

            if (!PermissaoService::pode($request->user(), $procuracao->empresa_id, 'procuracoes.excluir')) {
                return response()->json(['message' => 'Sem permissão para excluir esta procuração'], 403);
            }

            DB::transaction(function () use ($procuracao) {
                // Remover anexo se existir
                if ($procuracao->anexo) {
                    $path = str_replace(asset('storage/'), '', $procuracao->anexo);
                    $fullPath = storage_path('app/public/' . $path);
                    if (file_exists($fullPath)) {
                        unlink($fullPath);
                    }
                }
                $procuracao->delete();
            });

            return response()->json(['message' => 'Procuração excluída com sucesso!']);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['message' => 'Procuração não encontrada'], 404);
        } catch (\Exception $e) {
            Log::error('Erro ao excluir procuração: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao excluir procuração. Tente novamente.'], 500);
        }
    }

    /**
     * Upload de anexo
     */
    public function uploadAnexo(Request $request, $id)
    {
        try {
            $procuracao = Procuracao::findOrFail($id);

            if (!PermissaoService::pode($request->user(), $procuracao->empresa_id, 'procuracoes.editar')) {
                return response()->json(['message' => 'Sem permissão para editar esta procuração'], 403);
            }

            $request->validate([
                'arquivo' => 'required|file|mimes:pdf,jpg,jpeg,png|max:102400', // 100MB
            ]);

            $arquivo = $request->file('arquivo');

            if (!$arquivo->isValid()) {
                return response()->json(['message' => 'Arquivo inválido ou corrompido'], 422);
            }

            $tamanhoLiquido = $arquivo->getSize() - (int) ($procuracao->tamanho_bytes ?? 0);
            if ($tamanhoLiquido > 0) {
                $espaco = (new \App\Services\StorageQuotaService())->verificarEspacoDisponivel($procuracao->empresa_id, $tamanhoLiquido);
                if (!$espaco['permitido']) {
                    return response()->json(['message' => $espaco['mensagem']], 422);
                }
            }

            // Remover anexo anterior se existir
            if ($procuracao->anexo) {
                $oldPath = str_replace(asset('storage/'), '', $procuracao->anexo);
                $fullPath = storage_path('app/public/' . $oldPath);
                if (file_exists($fullPath)) {
                    unlink($fullPath);
                }
            }

            // Gerar nome único
            $extensao = $arquivo->getClientOriginalExtension();
            $nomeArquivo = 'procuracao_' . $procuracao->id . '_' . time() . '.' . $extensao;

            // Diretório de destino
            $diretorio = 'procuracoes/' . $procuracao->empresa_id;

            // Salvar arquivo
            $path = $arquivo->storeAs($diretorio, $nomeArquivo, 'public');

            if (!$path) {
                return response()->json(['message' => 'Falha ao salvar arquivo'], 500);
            }

            // Gerar URL completa
            $url = asset('storage/' . $path);

            // Atualizar procuração
            $procuracao->update(['anexo' => $url, 'tamanho_bytes' => $arquivo->getSize()]);

            return response()->json([
                'message' => 'Anexo enviado com sucesso!',
                'url' => $url
            ]);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['message' => 'Procuração não encontrada'], 404);
        } catch (\Exception $e) {
            Log::error('Erro ao enviar anexo: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao enviar anexo. Tente novamente.'], 500);
        }
    }

    /**
     * Download de anexo
     */
    public function downloadAnexo(Request $request, $id)
    {
        try {
            $procuracao = Procuracao::findOrFail($id);

            if (!PermissaoService::pode($request->user(), $procuracao->empresa_id, 'procuracoes.visualizar')) {
                return response()->json(['message' => 'Sem permissão para visualizar esta procuração'], 403);
            }

            if (!$procuracao->anexo) {
                return response()->json(['message' => 'Anexo não encontrado'], 404);
            }

            $path = str_replace(asset('storage/'), '', $procuracao->anexo);
            $fullPath = storage_path('app/public/' . $path);

            if (!file_exists($fullPath)) {
                return response()->json(['message' => 'Arquivo não encontrado no servidor'], 404);
            }

            $nomeArquivo = basename($path);
            return response()->download($fullPath, $nomeArquivo);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['message' => 'Procuração não encontrada'], 404);
        } catch (\Exception $e) {
            Log::error('Erro ao baixar anexo: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao baixar anexo. Tente novamente.'], 500);
        }
    }

    /**
     * Remover anexo
     */
    public function removeAnexo(Request $request, $id)
    {
        try {
            $procuracao = Procuracao::findOrFail($id);

            if (!PermissaoService::pode($request->user(), $procuracao->empresa_id, 'procuracoes.editar')) {
                return response()->json(['message' => 'Sem permissão para editar esta procuração'], 403);
            }

            if ($procuracao->anexo) {
                $path = str_replace(asset('storage/'), '', $procuracao->anexo);
                $fullPath = storage_path('app/public/' . $path);
                if (file_exists($fullPath)) {
                    unlink($fullPath);
                }
            }

            $procuracao->update(['anexo' => null]);

            return response()->json(['message' => 'Anexo removido com sucesso!']);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['message' => 'Procuração não encontrada'], 404);
        } catch (\Exception $e) {
            Log::error('Erro ao remover anexo: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao remover anexo. Tente novamente.'], 500);
        }
    }

    /**
     * Download em lote (ZIP)
     */
    public function downloadLote(Request $request)
    {
        try {
            $request->validate([
                'ids' => 'required|array|min:1',
                'ids.*' => 'integer|exists:procuracoes,id',
            ]);

            $empresaId = $this->getEmpresaId($request);

            if (!$empresaId) {
                return response()->json(['message' => 'Empresa não identificada'], 400);
            }

            if (!PermissaoService::pode($request->user(), $empresaId, 'procuracoes.visualizar')) {
                return response()->json(['message' => 'Sem permissão para visualizar procurações'], 403);
            }

            $procuracoes = Procuracao::whereIn('id', $request->ids)
                ->where('empresa_id', $empresaId)
                ->whereNotNull('anexo')
                ->get();

            if ($procuracoes->isEmpty()) {
                return response()->json(['message' => 'Nenhuma procuração com anexo encontrada'], 404);
            }

            // Criar arquivo ZIP temporário
            $zipFileName = 'procuracoes_' . date('Y-m-d_His') . '.zip';
            $zipPath = storage_path('app/temp/' . $zipFileName);

            // Criar diretório temp se não existir
            if (!file_exists(storage_path('app/temp'))) {
                mkdir(storage_path('app/temp'), 0755, true);
            }

            $zip = new \ZipArchive();
            if ($zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
                return response()->json(['message' => 'Erro ao criar arquivo ZIP'], 500);
            }

            foreach ($procuracoes as $procuracao) {
                $path = str_replace(asset('storage/'), '', $procuracao->anexo);
                $fullPath = storage_path('app/public/' . $path);

                if (file_exists($fullPath)) {
                    $outorgante = $procuracao->outorgante->nome_fantasia ?? $procuracao->outorgante->razao_social ?? 'outorgante';
                    $outorgado = $procuracao->outorgado->nome_fantasia ?? $procuracao->outorgado->razao_social ?? 'outorgado';
                    $extensao = pathinfo($fullPath, PATHINFO_EXTENSION);
                    $nomeNoZip = "procuracao_{$procuracao->id}_{$outorgante}_para_{$outorgado}.{$extensao}";
                    // Limpar caracteres especiais do nome
                    $nomeNoZip = preg_replace('/[^a-zA-Z0-9_\-\.]/', '_', $nomeNoZip);
                    $zip->addFile($fullPath, $nomeNoZip);
                }
            }

            $zip->close();

            return response()->download($zipPath, $zipFileName)->deleteFileAfterSend(true);
        } catch (\Exception $e) {
            Log::error('Erro ao criar ZIP de procurações: ' . $e->getMessage());
            return response()->json(['message' => 'Erro ao criar arquivo ZIP. Tente novamente.'], 500);
        }
    }

    /**
     * Gerar relatório PDF de procurações
     */
    public function relatorioPdf(Request $request)
    {
        $empresaId = $this->getEmpresaId($request);

        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        if (!PermissaoService::pode($request->user(), $empresaId, 'procuracoes.visualizar')) {
            return response()->json(['message' => 'Sem permissão'], 403);
        }

        $empresa = \App\Models\Empresa::findOrFail($empresaId);
        $procuracoes = Procuracao::with(['outorgante', 'outorgado'])
            ->where('empresa_id', $empresaId)
            ->orderBy('data_validade', 'asc')
            ->get();

        $html = $this->gerarHtmlRelatorioProcuracoes($empresa, $procuracoes);

        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadHTML($html)
            ->setPaper('a4', 'landscape');

        return $pdf->download('relatorio_procuracoes_' . date('Y-m-d') . '.pdf');
    }

    /**
     * Gerar HTML para relatório PDF de procurações
     */
    private function gerarHtmlRelatorioProcuracoes($empresa, $procuracoes): string
    {
        $riscoLabels = ['baixo' => 'Baixo', 'medio' => 'Médio', 'alto' => 'Alto'];
        $riscoColors = ['baixo' => '#16a34a', 'medio' => '#ca8a04', 'alto' => '#dc2626'];
        $riscoBg = ['baixo' => '#f0fdf4', 'medio' => '#fefce8', 'alto' => '#fef2f2'];

        $rows = '';
        $i = 0;
        foreach ($procuracoes as $p) {
            $outorgante = $p->outorgante->nome_fantasia ?? $p->outorgante->razao_social ?? '-';
            $outorgado = $p->outorgado->nome_fantasia ?? $p->outorgado->razao_social ?? '-';
            $emissao = $p->data_emissao ? $p->data_emissao->format('d/m/Y') : '-';
            $validade = $p->data_validade ? $p->data_validade->format('d/m/Y') : '-';
            $risco = $riscoLabels[$p->risco] ?? $p->risco;
            $riscoColor = $riscoColors[$p->risco] ?? '#999';
            $riscoBgColor = $riscoBg[$p->risco] ?? '#fff';
            $emUso = $p->em_uso ? 'Sim' : 'Não';
            $emUsoColor = $p->em_uso ? '#16a34a' : '#9ca3af';
            $codigo = $p->codigo_controle ?? '-';

            $isUrgente = $p->isUrgente();
            $isVencida = $p->isVencida();

            if ($isUrgente) {
                $statusLabel = '⚠ URGENTE';
                $statusColor = '#dc2626';
                $statusBg = '#fef2f2';
            } elseif ($isVencida) {
                $statusLabel = 'Vencida';
                $statusColor = '#dc2626';
                $statusBg = '#fef2f2';
            } elseif ($p->ativo) {
                $statusLabel = 'Ativa';
                $statusColor = '#16a34a';
                $statusBg = '#f0fdf4';
            } else {
                $statusLabel = 'Inativa';
                $statusColor = '#6b7280';
                $statusBg = '#f3f4f6';
            }

            $rowBg = $isUrgente ? '#fff5f5' : ($i % 2 === 0 ? '#ffffff' : '#f8fafc');
            $i++;

            $rows .= "<tr style='background:{$rowBg};'>
                <td style='padding:10px 8px;border-bottom:1px solid #e5e7eb;font-size:10px;font-weight:bold;color:#1e3a5f;'>{$codigo}</td>
                <td style='padding:10px 8px;border-bottom:1px solid #e5e7eb;font-size:10px;'>{$outorgante}</td>
                <td style='padding:10px 8px;border-bottom:1px solid #e5e7eb;font-size:10px;'>{$outorgado}</td>
                <td style='padding:10px 8px;border-bottom:1px solid #e5e7eb;font-size:10px;text-align:center;'>{$emissao}</td>
                <td style='padding:10px 8px;border-bottom:1px solid #e5e7eb;font-size:10px;text-align:center;'>{$validade}</td>
                <td style='padding:10px 8px;border-bottom:1px solid #e5e7eb;font-size:10px;text-align:center;'><span style='background:{$riscoBgColor};color:{$riscoColor};padding:3px 8px;border-radius:3px;font-weight:700;font-size:9px;'>{$risco}</span></td>
                <td style='padding:10px 8px;border-bottom:1px solid #e5e7eb;font-size:10px;text-align:center;color:{$emUsoColor};font-weight:700;'>{$emUso}</td>
                <td style='padding:10px 8px;border-bottom:1px solid #e5e7eb;font-size:10px;text-align:center;'><span style='background:{$statusBg};color:{$statusColor};padding:3px 8px;border-radius:3px;font-weight:700;font-size:9px;'>{$statusLabel}</span></td>
            </tr>";
        }

        $empresaNome = $empresa->nome_fantasia ?? $empresa->razao_social ?? 'Empresa';
        $cnpj = $empresa->cnpj ? ' - ' . $empresa->cnpj : '';
        $dataRelatorio = now()->format('d/m/Y H:i');
        $total = $procuracoes->count();
        $ativas = $procuracoes->where('ativo', true)->count();
        $vencidas = $procuracoes->filter(fn($p) => $p->isVencida())->count();
        $urgentes = $procuracoes->filter(fn($p) => $p->isUrgente())->count();
        $altoRisco = $procuracoes->where('risco', 'alto')->count();

        $emptyMessage = $total === 0
            ? '<tr><td colspan="8" style="text-align:center;padding:40px;color:#666666;font-size:12px;">Nenhuma procuração cadastrada</td></tr>'
            : '';
        $tableRows = $total > 0 ? $rows : $emptyMessage;

        // Logo
        $config = ConfiguracaoSaas::getConfig();
        $logoHtml = '';
        if ($config->logo_relatorio && Storage::disk('public')->exists($config->logo_relatorio)) {
            $logoPath = Storage::disk('public')->path($config->logo_relatorio);
            $logoData = base64_encode(file_get_contents($logoPath));
            $logoMime = mime_content_type($logoPath);
            $logoHtml = "<img src='data:{$logoMime};base64,{$logoData}' style='max-height:50px;max-width:180px;' />";
        }

        return <<<HTML
    <!DOCTYPE html>
    <html>
    <head>
        <meta charset="utf-8">
        <style>
            @page { margin: 25px 30px; }
        body, td, th, div, span, p { font-family: Arial, Helvetica, sans-serif; }
            body { font-size: 11px; color: #666666; margin: 0; padding: 0; }
        </style>
    </head>
    <body>
        <!-- Header -->
        <table style="width:100%;border-collapse:collapse;margin-bottom:20px;">
            <tr>
                <td style="border-bottom:3px solid #0A05A1;padding-bottom:12px;">
                    <div style="font-family:Arial,Helvetica,sans-serif;font-size:22px;font-weight:bold;color:#0A05A1;margin-bottom:2px;">Relatório de Procurações</div>
                    <div style="font-family:Arial,Helvetica,sans-serif;font-size:13px;font-weight:bold;color:#666666;">{$empresaNome}{$cnpj}</div>
                    <div style="font-family:Arial,Helvetica,sans-serif;font-size:10px;color:#666666;margin-top:2px;">{$dataRelatorio}</div>
                </td>
                <td style="border-bottom:3px solid #0A05A1;padding-bottom:12px;text-align:right;vertical-align:middle;">
                    {$logoHtml}
                </td>
            </tr>
        </table>

        <!-- Stats -->
        <table style="width:100%;border-collapse:separate;border-spacing:8px 0;margin-bottom:20px;">
            <tr>
                <td style="background:#F2F2F2;border:1px solid #e2e8f0;border-radius:6px;padding:10px 14px;text-align:center;width:25%;">
                    <div style="font-size:22px;font-weight:700;color:#0A05A1;">{$total}</div>
                    <div style="font-size:9px;color:#666666;font-weight:bold;text-transform:uppercase;letter-spacing:0.5px;">Total</div>
                </td>
                <td style="background:#F2F2F2;border:1px solid #e2e8f0;border-radius:6px;padding:10px 14px;text-align:center;width:25%;">
                    <div style="font-size:22px;font-weight:700;color:#16a34a;">{$ativas}</div>
                    <div style="font-size:9px;color:#666666;font-weight:bold;text-transform:uppercase;letter-spacing:0.5px;">Ativas</div>
                </td>
                <td style="background:#F2F2F2;border:1px solid #e2e8f0;border-radius:6px;padding:10px 14px;text-align:center;width:25%;">
                    <div style="font-size:22px;font-weight:700;color:#dc2626;">{$vencidas}</div>
                    <div style="font-size:9px;color:#666666;font-weight:bold;text-transform:uppercase;letter-spacing:0.5px;">Vencidas</div>
                </td>
                <td style="background:#F2F2F2;border:1px solid #e2e8f0;border-radius:6px;padding:10px 14px;text-align:center;width:25%;">
                    <div style="font-size:22px;font-weight:700;color:#Fe8330;">{$altoRisco}</div>
                    <div style="font-size:9px;color:#666666;font-weight:bold;text-transform:uppercase;letter-spacing:0.5px;">Alto Risco</div>
                </td>
            </tr>
        </table>

        <!-- Table -->
        <table style="width:100%;border-collapse:collapse;">
            <thead>
                <tr>
                    <th style="background:#0A05A1;color:#ffffff;padding:10px 8px;text-align:left;font-size:9px;font-weight:700;text-transform:uppercase;letter-spacing:0.5px;border-radius:4px 0 0 0;">Código</th>
                    <th style="background:#0A05A1;color:#ffffff;padding:10px 8px;text-align:left;font-size:9px;font-weight:700;text-transform:uppercase;letter-spacing:0.5px;">Outorgante</th>
                    <th style="background:#0A05A1;color:#ffffff;padding:10px 8px;text-align:left;font-size:9px;font-weight:700;text-transform:uppercase;letter-spacing:0.5px;">Outorgado</th>
                    <th style="background:#0A05A1;color:#ffffff;padding:10px 8px;text-align:center;font-size:9px;font-weight:700;text-transform:uppercase;letter-spacing:0.5px;">Emissão</th>
                    <th style="background:#0A05A1;color:#ffffff;padding:10px 8px;text-align:center;font-size:9px;font-weight:700;text-transform:uppercase;letter-spacing:0.5px;">Validade</th>
                    <th style="background:#0A05A1;color:#ffffff;padding:10px 8px;text-align:center;font-size:9px;font-weight:700;text-transform:uppercase;letter-spacing:0.5px;">Risco</th>
                    <th style="background:#0A05A1;color:#ffffff;padding:10px 8px;text-align:center;font-size:9px;font-weight:700;text-transform:uppercase;letter-spacing:0.5px;">Em Uso</th>
                    <th style="background:#0A05A1;color:#ffffff;padding:10px 8px;text-align:center;font-size:9px;font-weight:700;text-transform:uppercase;letter-spacing:0.5px;border-radius:0 4px 0 0;">Status</th>
                </tr>
            </thead>
            <tbody>
                {$tableRows}
            </tbody>
        </table>

        <!-- Footer -->
        <table style="width:100%;margin-top:25px;border-top:2px solid #e2e8f0;">
            <tr>
                <td style="padding-top:10px;font-size:9px;color:#666666;">{$dataRelatorio}</td>
                <td style="padding-top:10px;font-size:9px;color:#666666;text-align:right;">Página 1</td>
            </tr>
        </table>
    </body>
    </html>
    HTML;
    }

}
