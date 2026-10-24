<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Demanda;
use App\Models\ActivityLog;
use App\Models\ConfiguracaoSaas;
use App\Models\User;
use App\Models\TimesheetEntry;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Carbon\Carbon;

class DemandaController extends Controller
{
    /**
     * Listar demandas
     * Advogado: só as dele | Admin: todas (com filtros)
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $isAdmin = $user->subtipo !== 'advogado';

        $query = Demanda::with(['usuario:id,name,email', 'empresa:id,nome_fantasia']);

        if (!$isAdmin) {
            // Advogado só vê as próprias demandas
            $query->where('usuario_id', $user->id);
        } else {
            // Admin pode filtrar por advogado
            if ($request->filled('usuario_id')) {
                $query->where('usuario_id', $request->usuario_id);
            }
        }

        // Filtros comuns
        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }
        if ($request->filled('categoria')) {
            $query->where('categoria', $request->categoria);
        }
        if ($request->filled('empresa_id')) {
            $query->where('empresa_id', $request->empresa_id);
        }
        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('titulo', 'like', "%{$search}%")
                    ->orWhere('descricao', 'like', "%{$search}%")
                    ->orWhere('categoria', 'like', "%{$search}%");
            });
        }

        $demandas = $query->orderBy('created_at', 'desc')->get();

        // Adicionar tempo formatado e info de timer ativo
        $demandas->each(function ($demanda) {
            $demanda->tempo_formatado = $demanda->tempoFormatado();
            $timerAtivo = $demanda->timesheetEntries()->whereNull('fim')->first();
            $demanda->timer_ativo = $timerAtivo ? [
                'id' => $timerAtivo->id,
                'inicio' => $timerAtivo->inicio,
                'segundos_corridos' => abs(Carbon::parse($timerAtivo->inicio)->diffInSeconds(now())),
            ] : null;
        });

        return response()->json($demandas);
    }

    /**
     * Criar demanda
     * Advogado: só pra si | Admin: pode atribuir a qualquer advogado
     */
    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        $isAdmin = $user->subtipo !== 'advogado';

        $validated = $request->validate([
            'titulo' => 'required|string|max:255',
            'descricao' => 'nullable|string',
            'categoria' => 'nullable|string|max:100',
            'prioridade' => 'nullable|in:baixa,media,alta',
            'empresa_id' => 'nullable|exists:empresas,id',
            'usuario_id' => 'nullable|exists:users,id',
            'data_prazo' => 'nullable|date',
        ]);

        // Advogado só cria pra ele mesmo
        if (!$isAdmin) {
            $validated['usuario_id'] = $user->id;
        } else {
            // Admin precisa especificar o advogado
            $validated['usuario_id'] = $validated['usuario_id'] ?? $user->id;
        }

        $validated['status'] = 'pendente';
        $validated['valor_hora'] = ConfiguracaoSaas::getConfig()->valor_hora ?? 0;

        $demanda = Demanda::create($validated);

        // Log de atividade
        ActivityLog::registrar(
            ActivityLog::ACAO_CREATED,
            'Demanda',
            $demanda->id,
            null,
            $demanda->toArray(),
            "Demanda '{$demanda->titulo}' criada"
        );

        $demanda->load(['usuario:id,name,email', 'empresa:id,nome_fantasia']);
        $demanda->tempo_formatado = $demanda->tempoFormatado();
        $demanda->timer_ativo = null;

        return response()->json($demanda, 201);
    }

    /**
     * Atualizar demanda
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        $isAdmin = $user->subtipo !== 'advogado';
        $demanda = Demanda::findOrFail($id);

        // Advogado só edita as próprias
        if (!$isAdmin && $demanda->usuario_id !== $user->id) {
            return response()->json(['message' => 'Sem permissão'], 403);
        }

        $validated = $request->validate([
            'titulo' => 'sometimes|required|string|max:255',
            'descricao' => 'nullable|string',
            'categoria' => 'nullable|string|max:100',
            'prioridade' => 'nullable|in:baixa,media,alta',
            'empresa_id' => 'nullable|exists:empresas,id',
            'data_prazo' => 'nullable|date',
            'status' => 'nullable|in:pendente,em_progresso,concluida,cancelada',
        ]);

        // Advogado não pode reatribuir para outro
        if (!$isAdmin) {
            unset($validated['usuario_id']);
        }

        $dadosAntes = $demanda->toArray();

        // Se marcando como concluída
        if (isset($validated['status']) && $validated['status'] === 'concluida' && $demanda->status !== 'concluida') {
            $validated['concluida_em'] = now();
        }

        $demanda->update($validated);

        ActivityLog::registrar(
            ActivityLog::ACAO_UPDATED,
            'Demanda',
            $demanda->id,
            $dadosAntes,
            $demanda->fresh()->toArray(),
            "Demanda '{$demanda->titulo}' atualizada"
        );

        $demanda->load(['usuario:id,name,email', 'empresa:id,nome_fantasia']);
        $demanda->tempo_formatado = $demanda->tempoFormatado();

        return response()->json($demanda);
    }

    /**
     * Excluir demanda
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        $isAdmin = $user->subtipo !== 'advogado';
        $demanda = Demanda::findOrFail($id);

        if (!$isAdmin && $demanda->usuario_id !== $user->id) {
            return response()->json(['message' => 'Sem permissão'], 403);
        }

        ActivityLog::registrar(
            ActivityLog::ACAO_DELETED,
            'Demanda',
            $demanda->id,
            $demanda->toArray(),
            null,
            "Demanda '{$demanda->titulo}' excluída"
        );

        $demanda->delete();

        return response()->json(['message' => 'Demanda excluída com sucesso']);
    }

    /**
     * Concluir demanda
     */
    public function concluir(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        $isAdmin = $user->subtipo !== 'advogado';
        $demanda = Demanda::findOrFail($id);

        if (!$isAdmin && $demanda->usuario_id !== $user->id) {
            return response()->json(['message' => 'Sem permissão'], 403);
        }

        // Parar timer ativo se houver
        $timerAtivo = $demanda->timesheetEntries()->whereNull('fim')->first();
        if ($timerAtivo) {
            $timerAtivo->parar();
            $demanda->recalcularTempo();
        }

        $demanda->update([
            'status' => 'concluida',
            'concluida_em' => now(),
        ]);

        ActivityLog::registrar(
            ActivityLog::ACAO_UPDATED,
            'Demanda',
            $demanda->id,
            null,
            $demanda->toArray(),
            "Demanda '{$demanda->titulo}' concluída"
        );

        return response()->json($demanda);
    }

    /**
     * Dashboard do advogado (resumo pessoal)
     */
    public function dashboard(Request $request): JsonResponse
    {
        $user = $request->user();
        $isAdmin = $user->subtipo !== 'advogado';
        $userId = $isAdmin ? null : $user->id;

        $query = Demanda::query();
        if ($userId) {
            $query->where('usuario_id', $userId);
        }

        // Estatísticas gerais
        $totalDemandas = (clone $query)->count();
        $pendentes = (clone $query)->where('status', 'pendente')->count();
        $emProgresso = (clone $query)->where('status', 'em_progresso')->count();
        $concluidas = (clone $query)->where('status', 'concluida')->count();

        // Resumo semanal
        $inicioSemana = Carbon::now()->startOfWeek();
        $fimSemana = Carbon::now()->endOfWeek();

        $entriesQuery = TimesheetEntry::query();
        if ($userId) {
            $entriesQuery->where('usuario_id', $userId);
        }

        $horasSemana = (clone $entriesQuery)
            ->whereNotNull('fim')
            ->where('inicio', '>=', $inicioSemana)
            ->where('inicio', '<=', $fimSemana)
            ->sum('duracao_segundos');

        $demandasConcluidasSemana = (clone $query)
            ->where('status', 'concluida')
            ->where('concluida_em', '>=', $inicioSemana)
            ->where('concluida_em', '<=', $fimSemana)
            ->count();

        // Timer ativo
        $timerAtivoEntry = TimesheetEntry::with('demanda')
            ->where('usuario_id', $userId ?? $user->id)
            ->whereNull('fim')
            ->first();

        $timerAtivo = null;
        if ($timerAtivoEntry) {
            // Tempo acumulado somente da sessão atual (desde o último fechamento)
            $uid = $userId ?? $user->id;
            $ultimoFechado = TimesheetEntry::where('demanda_id', $timerAtivoEntry->demanda_id)
                ->where('usuario_id', $uid)
                ->where('fechado', true)
                ->whereNotNull('fim')
                ->latest('fim')
                ->first();

            $queryAcumulado = TimesheetEntry::where('demanda_id', $timerAtivoEntry->demanda_id)
                ->where('usuario_id', $uid)
                ->whereNotNull('fim')
                ->where('fechado', false);

            if ($ultimoFechado) {
                $queryAcumulado->where('fim', '>', $ultimoFechado->fim);
            }

            $totalSegundosAnteriores = $queryAcumulado->sum('duracao_segundos');
            $segundosCorridos = abs(Carbon::parse($timerAtivoEntry->inicio)->diffInSeconds(now()));

            $timerAtivo = [
                'entry_id' => $timerAtivoEntry->id,
                'demanda_id' => $timerAtivoEntry->demanda_id,
                'demanda_titulo' => $timerAtivoEntry->demanda->titulo ?? '',
                'inicio' => $timerAtivoEntry->inicio,
                'segundos_corridos' => (int) $totalSegundosAnteriores + $segundosCorridos,
            ];
        }

        // Categorias do advogado (especialidades)
        $categorias = Demanda::query();
        if ($userId) {
            $categorias->where('usuario_id', $userId);
        }
        $categorias = $categorias->whereNotNull('categoria')
            ->distinct()
            ->pluck('categoria')
            ->toArray();

        // Lista de advogados (para admin)
        $advogados = [];
        if ($isAdmin) {
            $advogados = User::where('tipo', 'admin')
                ->where('subtipo', 'advogado')
                ->where('ativo', true)
                ->select('id', 'name', 'email')
                ->get();
        }

        return response()->json([
            'total_demandas' => $totalDemandas,
            'pendentes' => $pendentes,
            'em_progresso' => $emProgresso,
            'concluidas' => $concluidas,
            'horas_semana_segundos' => (int) $horasSemana,
            'horas_semana_formatado' => $this->formatarTempo((int) $horasSemana),
            'demandas_concluidas_semana' => $demandasConcluidasSemana,
            'timer_ativo' => $timerAtivo,
            'categorias' => $categorias,
            'advogados' => $advogados,
        ]);
    }

    /**
     * Relatório consolidado (admin)
     */
    public function relatorio(Request $request): JsonResponse
    {
        $user = $request->user();
        $isAdmin = $user->subtipo !== 'advogado';

        $dataInicio = $request->input('data_inicio', Carbon::now()->startOfMonth()->toDateString());
        $dataFim = $request->input('data_fim', Carbon::now()->endOfMonth()->toDateString());

        $query = TimesheetEntry::with(['demanda:id,titulo,categoria,empresa_id', 'demanda.empresa:id,nome_fantasia', 'usuario:id,name'])
            ->whereNotNull('fim')
            ->whereDate('inicio', '>=', $dataInicio)
            ->whereDate('inicio', '<=', $dataFim);

        if (!$isAdmin) {
            $query->where('usuario_id', $user->id);
        } elseif ($request->filled('usuario_id')) {
            $query->where('usuario_id', $request->usuario_id);
        }

        $entries = $query->orderBy('inicio', 'desc')->get();

        // Totais
        $totalSegundos = $entries->sum('duracao_segundos');

        // Agrupar por advogado
        $porAdvogado = $entries->groupBy('usuario_id')->map(function ($items) {
            return [
                'advogado' => $items->first()->usuario->name ?? 'N/A',
                'total_segundos' => $items->sum('duracao_segundos'),
                'total_formatado' => $this->formatarTempo($items->sum('duracao_segundos')),
                'total_entries' => $items->count(),
            ];
        })->values();

        // Agrupar por categoria
        $porCategoria = $entries->groupBy(fn($e) => $e->demanda->categoria ?? 'Sem categoria')->map(function ($items, $cat) {
            return [
                'categoria' => $cat,
                'total_segundos' => $items->sum('duracao_segundos'),
                'total_formatado' => $this->formatarTempo($items->sum('duracao_segundos')),
                'total_entries' => $items->count(),
            ];
        })->values();

        return response()->json([
            'entries' => $entries,
            'total_segundos' => (int) $totalSegundos,
            'total_formatado' => $this->formatarTempo((int) $totalSegundos),
            'por_advogado' => $porAdvogado,
            'por_categoria' => $porCategoria,
            'periodo' => ['inicio' => $dataInicio, 'fim' => $dataFim],
        ]);
    }

    private function formatarTempo(int $segundos): string
    {
        $segundos = abs($segundos);
        $h = floor($segundos / 3600);
        $m = floor(($segundos % 3600) / 60);
        $s = $segundos % 60;
        return sprintf('%02d:%02d:%02d', $h, $m, $s);
    }
}
