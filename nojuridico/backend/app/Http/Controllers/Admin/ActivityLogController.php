<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Empresa;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ActivityLogController extends Controller
{
    /**
     * Listar logs de atividade com filtros e paginação
     */
    public function index(Request $request)
    {
        $query = ActivityLog::with(['user:id,name,email', 'empresa:id,razao_social'])
            ->orderBy('created_at', 'desc');

        // Filtro por ação
        if ($request->filled('acao')) {
            $query->where('acao', $request->acao);
        }

        // Filtro por entidade
        if ($request->filled('entidade')) {
            $query->where('entidade', $request->entidade);
        }

        // Filtro por usuário
        if ($request->filled('user_id')) {
            $query->where('user_id', $request->user_id);
        }

        // Filtro por empresa
        if ($request->filled('empresa_id')) {
            $query->where('empresa_id', $request->empresa_id);
        }

        // Filtro por data
        if ($request->filled('data_inicio')) {
            $query->whereDate('created_at', '>=', $request->data_inicio);
        }
        if ($request->filled('data_fim')) {
            $query->whereDate('created_at', '<=', $request->data_fim);
        }

        // Busca por IP
        if ($request->filled('ip')) {
            $query->where('ip_address', 'like', "%{$request->ip}%");
        }

        // Busca por entidade_id
        if ($request->filled('entidade_id')) {
            $query->where('entidade_id', $request->entidade_id);
        }

        $logs = $query->paginate($request->get('per_page', 50));

        return response()->json($logs);
    }

    /**
     * Listar entidades disponíveis para filtro
     */
    public function entidades()
    {
        $entidades = ActivityLog::select('entidade')
            ->distinct()
            ->orderBy('entidade')
            ->pluck('entidade');

        return response()->json($entidades);
    }

    /**
     * Listar empresas para popular o filtro de logs.
     * Retorna todas as empresas (mesmo as que ainda nao geraram log) para
     * permitir filtragem antecipada.
     */
    public function empresas()
    {
        $empresas = Empresa::select('id', 'razao_social', 'nome_fantasia')
            ->orderBy('razao_social')
            ->get();

        return response()->json($empresas);
    }

    /**
     * Exportar logs filtrados em CSV (compativel com Excel).
     * Aplica os mesmos filtros do index() e gera o arquivo em streaming.
     */
    public function exportar(Request $request): StreamedResponse
    {
        $query = ActivityLog::with(['user:id,name,email', 'empresa:id,razao_social'])
            ->orderBy('created_at', 'desc');

        if ($request->filled('acao')) {
            $query->where('acao', $request->acao);
        }
        if ($request->filled('entidade')) {
            $query->where('entidade', $request->entidade);
        }
        if ($request->filled('user_id')) {
            $query->where('user_id', $request->user_id);
        }
        if ($request->filled('empresa_id')) {
            $query->where('empresa_id', $request->empresa_id);
        }
        if ($request->filled('data_inicio')) {
            $query->whereDate('created_at', '>=', $request->data_inicio);
        }
        if ($request->filled('data_fim')) {
            $query->whereDate('created_at', '<=', $request->data_fim);
        }
        if ($request->filled('ip')) {
            $query->where('ip_address', 'like', "%{$request->ip}%");
        }
        if ($request->filled('entidade_id')) {
            $query->where('entidade_id', $request->entidade_id);
        }

        $filename = 'logs_auditoria_' . now()->format('Y-m-d_His') . '.csv';

        return response()->streamDownload(function () use ($query) {
            $handle = fopen('php://output', 'w');
            // BOM UTF-8 para o Excel reconhecer acentos
            fwrite($handle, "\xEF\xBB\xBF");

            fputcsv($handle, [
                'Data/Hora',
                'Acao',
                'Entidade',
                'ID Entidade',
                'Usuario',
                'Email',
                'Empresa',
                'IP',
                'Descricao',
                'Campos Alterados',
                'Dados Antes',
                'Dados Depois',
                'User Agent',
            ], ';');

            $query->chunk(500, function ($logs) use ($handle) {
                foreach ($logs as $log) {
                    fputcsv($handle, [
                        $log->created_at?->format('d/m/Y H:i:s'),
                        $log->acao,
                        $log->entidade,
                        $log->entidade_id,
                        $log->user?->name ?? 'Sistema',
                        $log->user?->email ?? '',
                        $log->empresa?->razao_social ?? '',
                        $log->ip_address ?? '',
                        $log->descricao ?? '',
                        is_array($log->campos_alterados) ? implode(', ', $log->campos_alterados) : '',
                        $log->dados_antes ? json_encode($log->dados_antes, JSON_UNESCAPED_UNICODE) : '',
                        $log->dados_depois ? json_encode($log->dados_depois, JSON_UNESCAPED_UNICODE) : '',
                        $log->user_agent ?? '',
                    ], ';');
                }
            });

            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    /**
     * Estatísticas de logs
     */
    public function estatisticas(Request $request)
    {
        $query = ActivityLog::query();

        // Aplicar filtros de data se fornecidos
        if ($request->filled('data_inicio')) {
            $query->whereDate('created_at', '>=', $request->data_inicio);
        }
        if ($request->filled('data_fim')) {
            $query->whereDate('created_at', '<=', $request->data_fim);
        }

        $total = $query->count();
        $porAcao = (clone $query)->selectRaw('acao, count(*) as total')
            ->groupBy('acao')
            ->pluck('total', 'acao');

        $porEntidade = (clone $query)->selectRaw('entidade, count(*) as total')
            ->groupBy('entidade')
            ->orderByDesc('total')
            ->limit(10)
            ->pluck('total', 'entidade');

        $porUsuario = (clone $query)->selectRaw('user_id, count(*) as total')
            ->whereNotNull('user_id')
            ->groupBy('user_id')
            ->orderByDesc('total')
            ->limit(10)
            ->get();

        return response()->json([
            'total' => $total,
            'por_acao' => $porAcao,
            'por_entidade' => $porEntidade,
            'por_usuario' => $porUsuario,
        ]);
    }

    /**
     * Detalhes de um log específico
     */
    public function show($id)
    {
        $log = ActivityLog::with(['user:id,name,email', 'empresa:id,razao_social'])
            ->findOrFail($id);

        return response()->json($log);
    }
}
