<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\TimesheetEntry;
use App\Models\Demanda;
use App\Models\ConfiguracaoSaas;
use App\Models\ActivityLog;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Storage;
use Carbon\Carbon;

class TimesheetController extends Controller
{
    /**
     * Iniciar cronômetro numa demanda
     */
    public function iniciar(Request $request): JsonResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'demanda_id' => 'required|exists:demandas,id',
        ]);

        $demanda = Demanda::findOrFail($validated['demanda_id']);

        // Advogado só pode cronometrar as próprias demandas
        if ($user->subtipo === 'advogado' && $demanda->usuario_id !== $user->id) {
            return response()->json(['message' => 'Sem permissão'], 403);
        }

        // Verificar se já tem timer rodando (qualquer demanda)
        $timerAtivo = TimesheetEntry::where('usuario_id', $user->id)
            ->whereNull('fim')
            ->first();

        if ($timerAtivo) {
            // Parar o timer atual antes de iniciar novo
            $timerAtivo->parar();
            $timerAtivo->demanda->recalcularTempo();

            // Voltar status da demanda anterior para pendente se estava em progresso
            if ($timerAtivo->demanda->status === 'em_progresso') {
                $timerAtivo->demanda->update(['status' => 'pendente']);
            }
        }

        // Criar nova entry — usar horário do navegador se disponível
        $inicio = $request->input('client_time')
            ? Carbon::parse($request->input('client_time'))
            : Carbon::now();

        // Resolver valor_hora: user → config
        $valorHoraGlobal = ConfiguracaoSaas::getConfig()->valor_hora ?? 0;
        $valorHora = $user->valor_hora ?? $valorHoraGlobal;

        $entry = TimesheetEntry::create([
            'demanda_id' => $demanda->id,
            'usuario_id' => $user->id,
            'inicio' => $inicio,
            'valor_hora_usado' => $valorHora,
        ]);

        // Atualizar status da demanda
        $demanda->update(['status' => 'em_progresso']);

        ActivityLog::registrar(
            ActivityLog::ACAO_CREATED,
            'TimesheetEntry',
            $entry->id,
            null,
            $entry->toArray(),
            "Timer iniciado na demanda '{$demanda->titulo}'"
        );

        // Calcular tempo acumulado somente da sessão atual (desde o último fechamento)
        $ultimoFechado = TimesheetEntry::where('demanda_id', $demanda->id)
            ->where('usuario_id', $user->id)
            ->where('fechado', true)
            ->whereNotNull('fim')
            ->latest('fim')
            ->first();

        $queryAcumulado = TimesheetEntry::where('demanda_id', $demanda->id)
            ->where('usuario_id', $user->id)
            ->whereNotNull('fim')
            ->where('fechado', false);

        if ($ultimoFechado) {
            $queryAcumulado->where('fim', '>', $ultimoFechado->fim);
        }

        $totalSegundosAnteriores = $queryAcumulado->sum('duracao_segundos');

        return response()->json([
            'entry_id' => $entry->id,
            'demanda_id' => $demanda->id,
            'demanda_titulo' => $demanda->titulo,
            'inicio' => $entry->inicio,
            'total_segundos_anteriores' => (int) $totalSegundosAnteriores,
            'message' => 'Timer iniciado',
        ]);
    }

    /**
     * Parar cronômetro ativo
     */
    public function parar(Request $request): JsonResponse
    {
        $user = $request->user();

        $timerAtivo = TimesheetEntry::where('usuario_id', $user->id)
            ->whereNull('fim')
            ->first();

        if (!$timerAtivo) {
            return response()->json(['message' => 'Nenhum timer ativo'], 404);
        }

        $timerAtivo->parar($request->input('client_time'), true);

        // Recalcular tempo total da demanda
        $demanda = $timerAtivo->demanda;
        $demanda->recalcularTempo();

        // Voltar status para pendente
        if ($demanda->status === 'em_progresso') {
            $demanda->update(['status' => 'pendente']);
        }

        ActivityLog::registrar(
            ActivityLog::ACAO_UPDATED,
            'TimesheetEntry',
            $timerAtivo->id,
            null,
            $timerAtivo->fresh()->toArray(),
            "Timer parado na demanda '{$demanda->titulo}' — {$this->formatarTempo($timerAtivo->duracao_segundos)}"
        );

        return response()->json([
            'entry_id' => $timerAtivo->id,
            'demanda_id' => $demanda->id,
            'duracao_segundos' => $timerAtivo->duracao_segundos,
            'duracao_formatada' => $this->formatarTempo($timerAtivo->duracao_segundos),
            'tempo_total_demanda' => $demanda->tempoFormatado(),
            'message' => 'Timer parado',
        ]);
    }

    /**
     * Pausar cronômetro (salva tempo mas mantém demanda em progresso)
     */
    public function pausar(Request $request): JsonResponse
    {
        $user = $request->user();

        $timerAtivo = TimesheetEntry::where('usuario_id', $user->id)
            ->whereNull('fim')
            ->first();

        if (!$timerAtivo) {
            return response()->json(['message' => 'Nenhum timer ativo'], 404);
        }

        $timerAtivo->parar($request->input('client_time'), false);

        // Recalcular tempo total da demanda
        $demanda = $timerAtivo->demanda;
        $demanda->recalcularTempo();

        // NÃO muda status — mantém em_progresso para poder retomar

        ActivityLog::registrar(
            ActivityLog::ACAO_UPDATED,
            'TimesheetEntry',
            $timerAtivo->id,
            null,
            $timerAtivo->fresh()->toArray(),
            "Timer pausado na demanda '{$demanda->titulo}' — {$this->formatarTempo($timerAtivo->duracao_segundos)}"
        );

        return response()->json([
            'entry_id' => $timerAtivo->id,
            'demanda_id' => $demanda->id,
            'duracao_segundos' => $timerAtivo->duracao_segundos,
            'duracao_formatada' => $this->formatarTempo($timerAtivo->duracao_segundos),
            'tempo_total_demanda' => $demanda->tempoFormatado(),
            'message' => 'Timer pausado',
        ]);
    }

    /**
     * Lançamento manual de horas
     */
    public function manual(Request $request): JsonResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'demanda_id' => 'required|exists:demandas,id',
            'data' => 'required|date',
            'horas' => 'required|integer|min:0',
            'minutos' => 'required|integer|min:0|max:59',
            'observacao' => 'nullable|string|max:500',
            'valor_hora' => 'nullable|numeric|min:0',
        ]);

        $demanda = Demanda::findOrFail($validated['demanda_id']);

        // Verificar permissão
        if ($user->subtipo === 'advogado' && $demanda->usuario_id !== $user->id) {
            return response()->json(['message' => 'Sem permissão'], 403);
        }

        $duracaoSegundos = ($validated['horas'] * 3600) + ($validated['minutos'] * 60);

        if ($duracaoSegundos <= 0) {
            return response()->json(['message' => 'Duração deve ser maior que zero'], 422);
        }

        // Resolver valor_hora: entrada manual → usuário → config
        $valorHoraGlobal = ConfiguracaoSaas::getConfig()->valor_hora ?? 0;
        $valorHora = $validated['valor_hora'] ?? $user->valor_hora ?? $valorHoraGlobal;

        $inicio = Carbon::parse($validated['data'])->setTime(9, 0, 0);
        $fim = $inicio->copy()->addSeconds($duracaoSegundos);

        $entry = TimesheetEntry::create([
            'demanda_id' => $demanda->id,
            'usuario_id' => $user->id,
            'inicio' => $inicio,
            'fim' => $fim,
            'duracao_segundos' => $duracaoSegundos,
            'fechado' => true,
            'manual' => true,
            'valor_hora_usado' => $valorHora,
            'observacao' => $validated['observacao'] ?? null,
        ]);

        ActivityLog::registrar(
            ActivityLog::ACAO_CREATED,
            'TimesheetEntry',
            $entry->id,
            null,
            $entry->toArray(),
            "Lançamento manual na demanda '{$demanda->titulo}' — {$this->formatarTempo($duracaoSegundos)}"
        );

        return response()->json([
            'entry_id' => $entry->id,
            'demanda_id' => $demanda->id,
            'duracao_segundos' => $duracaoSegundos,
            'duracao_formatada' => $this->formatarTempo($duracaoSegundos),
            'valor_hora_usado' => $valorHora,
            'valor_calculado' => round(($duracaoSegundos / 3600) * $valorHora, 2),
            'message' => 'Horas registradas manualmente',
        ]);
    }

    /**
     * Retornar timer ativo do usuário
     */
    public function ativo(Request $request): JsonResponse
    {
        $user = $request->user();

        $timerAtivo = TimesheetEntry::with('demanda:id,titulo,categoria,status')
            ->where('usuario_id', $user->id)
            ->whereNull('fim')
            ->first();

        if (!$timerAtivo) {
            return response()->json(['ativo' => false]);
        }

        // Tempo acumulado somente da sessão atual (desde o último fechamento)
        $ultimoFechado = TimesheetEntry::where('demanda_id', $timerAtivo->demanda_id)
            ->where('usuario_id', $user->id)
            ->where('fechado', true)
            ->whereNotNull('fim')
            ->latest('fim')
            ->first();

        $queryAcumulado = TimesheetEntry::where('demanda_id', $timerAtivo->demanda_id)
            ->where('usuario_id', $user->id)
            ->whereNotNull('fim')
            ->where('fechado', false);

        if ($ultimoFechado) {
            $queryAcumulado->where('fim', '>', $ultimoFechado->fim);
        }

        $totalSegundosAnteriores = $queryAcumulado->sum('duracao_segundos');

        $segundosCorridos = abs(Carbon::parse($timerAtivo->inicio)->diffInSeconds(now()));

        return response()->json([
            'ativo' => true,
            'entry_id' => $timerAtivo->id,
            'demanda_id' => $timerAtivo->demanda_id,
            'demanda_titulo' => $timerAtivo->demanda->titulo ?? '',
            'demanda_categoria' => $timerAtivo->demanda->categoria ?? '',
            'inicio' => $timerAtivo->inicio,
            'segundos_corridos' => (int) $totalSegundosAnteriores + $segundosCorridos,
        ]);
    }

    /**
     * Relatório de horas do advogado
     */
    public function relatorio(Request $request): JsonResponse
    {
        $user = $request->user();
        $isAdmin = $user->subtipo !== 'advogado';

        $dataInicio = $request->input('data_inicio', Carbon::now()->startOfMonth()->toDateString());
        $dataFim = $request->input('data_fim', Carbon::now()->endOfMonth()->toDateString());

        $query = TimesheetEntry::with(['demanda:id,titulo,categoria,empresa_id,valor_hora', 'demanda.empresa:id,nome_fantasia', 'usuario:id,name'])
            ->whereNotNull('fim')
            ->whereDate('inicio', '>=', $dataInicio)
            ->whereDate('inicio', '<=', $dataFim);

        if (!$isAdmin) {
            $query->where('usuario_id', $user->id);
        } elseif ($request->filled('usuario_id')) {
            $query->where('usuario_id', $request->usuario_id);
        }

        $entries = $query->orderBy('inicio', 'asc')->get();

        // Fallback: usar valor_hora global da config quando demanda não tiver valor_hora
        $valorHoraGlobal = ConfiguracaoSaas::getConfig()->valor_hora ?? 0;

        // Agrupar entries por sessão (pausas juntas, separar quando fechado=true)
        // Cada fechado=true encerra a sessão; próxima entry inicia sessão nova
        $sessionId = 0;
        $sessions = [];
        $entryKeys = []; // demanda_id_usuario_id -> session counter

        foreach ($entries as $entry) {
            $key = $entry->demanda_id . '_' . $entry->usuario_id;

            if (!isset($entryKeys[$key])) {
                $entryKeys[$key] = 0;
            }

            $sessionKey = $key . '_' . $entryKeys[$key];

            if (!isset($sessions[$sessionKey])) {
                $sessions[$sessionKey] = [];
            }
            $sessions[$sessionKey][] = $entry;

            // Se fechado=true, próxima entry desta demanda/usuario inicia nova sessão
            if ($entry->fechado) {
                $entryKeys[$key]++;
            }
        }

        $consolidatedEntries = collect($sessions)->map(function ($group) use ($valorHoraGlobal) {
            $group = collect($group);
            $first = $group->first();
            $totalSegundos = abs($group->sum('duracao_segundos'));
            $inicioMaisAntigo = $group->min('inicio');
            $fimMaisRecente = $group->max('fim');
            $valorHora = $first->demanda->valor_hora ?? $valorHoraGlobal;

            return (object) [
                'id' => $first->id,
                'demanda_id' => $first->demanda_id,
                'usuario_id' => $first->usuario_id,
                'demanda' => $first->demanda,
                'usuario' => $first->usuario,
                'inicio' => $inicioMaisAntigo,
                'fim' => $fimMaisRecente,
                'duracao_segundos' => $totalSegundos,
                'duracao_formatada' => $this->formatarTempo($totalSegundos),
                'data' => Carbon::parse($inicioMaisAntigo)->format('d/m/Y'),
                'hora_inicio' => Carbon::parse($inicioMaisAntigo)->format('H:i'),
                'hora_fim' => Carbon::parse($fimMaisRecente)->format('H:i'),
                'valor_hora_usado' => $valorHora,
                'valor_calculado' => round(($totalSegundos / 3600) * $valorHora, 2),
                'segmentos' => $group->count(),
            ];
        })->values();

        $totalSegundos = $consolidatedEntries->sum('duracao_segundos');
        $totalValor = $consolidatedEntries->sum('valor_calculado');

        return response()->json([
            'entries' => $consolidatedEntries,
            'total_segundos' => (int) $totalSegundos,
            'total_formatado' => $this->formatarTempo((int) $totalSegundos),
            'total_valor' => round($totalValor, 2),
            'valor_hora_global' => $valorHoraGlobal,
        ]);
    }

    /**
     * Gerar relatório PDF de horas
     */
    public function relatorioPdf(Request $request)
    {
        $user = $request->user();
        $isAdmin = $user->subtipo !== 'advogado';

        $dataInicio = $request->input('data_inicio', Carbon::now()->startOfMonth()->toDateString());
        $dataFim = $request->input('data_fim', Carbon::now()->endOfMonth()->toDateString());

        $query = TimesheetEntry::with(['demanda:id,titulo,categoria,empresa_id,valor_hora', 'demanda.empresa:id,nome_fantasia', 'usuario:id,name'])
            ->whereNotNull('fim')
            ->whereDate('inicio', '>=', $dataInicio)
            ->whereDate('inicio', '<=', $dataFim);

        if (!$isAdmin) {
            $query->where('usuario_id', $user->id);
        } elseif ($request->filled('usuario_id')) {
            $query->where('usuario_id', $request->usuario_id);
        }

        $entries = $query->orderBy('inicio', 'asc')->get();

        $valorHoraGlobal = ConfiguracaoSaas::getConfig()->valor_hora ?? 0;

        // Agrupar entries por sessão (pausas juntas, separar quando fechado=true)
        $sessions = [];
        $entryKeys = [];

        foreach ($entries as $entry) {
            $key = $entry->demanda_id . '_' . $entry->usuario_id;

            if (!isset($entryKeys[$key])) {
                $entryKeys[$key] = 0;
            }

            $sessionKey = $key . '_' . $entryKeys[$key];

            if (!isset($sessions[$sessionKey])) {
                $sessions[$sessionKey] = [];
            }
            $sessions[$sessionKey][] = $entry;

            if ($entry->fechado) {
                $entryKeys[$key]++;
            }
        }

        $entries = collect($sessions)->map(function ($group) use ($valorHoraGlobal) {
            $group = collect($group);
            $first = $group->first();
            $totalSegundos = abs($group->sum('duracao_segundos'));
            $inicioMaisAntigo = $group->min('inicio');
            $fimMaisRecente = $group->max('fim');
            $valorHora = $first->valor_hora_usado ?? $valorHoraGlobal;

            return (object) [
                'id' => $first->id,
                'demanda_id' => $first->demanda_id,
                'usuario_id' => $first->usuario_id,
                'demanda' => $first->demanda,
                'usuario' => $first->usuario,
                'inicio' => $inicioMaisAntigo,
                'fim' => $fimMaisRecente,
                'duracao_segundos' => $totalSegundos,
                'duracao_formatada' => $this->formatarTempo($totalSegundos),
                'data' => Carbon::parse($inicioMaisAntigo)->format('d/m/Y'),
                'hora_inicio' => Carbon::parse($inicioMaisAntigo)->format('H:i'),
                'hora_fim' => Carbon::parse($fimMaisRecente)->format('H:i'),
                'valor_hora_usado' => $valorHora,
                'valor_calculado' => round(($totalSegundos / 3600) * $valorHora, 2),
                'segmentos' => $group->count(),
            ];
        })->values();

        $html = $this->gerarHtmlRelatorioHoras($entries, $dataInicio, $dataFim, $isAdmin);

        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadHTML($html)
            ->setPaper('a4', 'landscape');

        return $pdf->download('relatorio_horas_' . date('Y-m-d') . '.pdf');
    }

    /**
     * Gerar HTML para relatório PDF de horas
     */
    private function gerarHtmlRelatorioHoras($entries, string $dataInicio, string $dataFim, bool $isAdmin): string
    {
        $totalSegundos = $entries->sum('duracao_segundos');
        $totalValor = $entries->sum('valor_calculado');
        $totalRegistros = $entries->count();
        $diasAtivos = $entries->pluck('data')->unique()->count();

        $totalFormatado = $this->formatarTempo((int) $totalSegundos);
        $totalValorFormatado = 'R$ ' . number_format($totalValor, 2, ',', '.');
        $mediaDiaFormatada = $diasAtivos > 0 ? $this->formatarTempo((int) floor($totalSegundos / $diasAtivos)) : '00:00:00';

        $dataInicioFmt = Carbon::parse($dataInicio)->format('d/m/Y');
        $dataFimFmt = Carbon::parse($dataFim)->format('d/m/Y');
        $dataRelatorio = now()->format('d/m/Y H:i');

        // Logo
        $config = ConfiguracaoSaas::getConfig();
        $logoHtml = '';
        if ($config->logo_relatorio && Storage::disk('public')->exists($config->logo_relatorio)) {
            $logoPath = Storage::disk('public')->path($config->logo_relatorio);
            $logoData = base64_encode(file_get_contents($logoPath));
            $logoMime = mime_content_type($logoPath);
            $logoHtml = "<img src='data:{$logoMime};base64,{$logoData}' style='max-height:50px;max-width:180px;' />";
        }

        // Agrupar por data
        $grouped = $entries->groupBy('data');

        // Advogado header col
        $advCol = $isAdmin ? "<th style='padding:10px 8px;font-size:9px;font-weight:700;color:#ffffff;text-transform:uppercase;letter-spacing:0.5px;text-align:left;background:#0A05A1;'>Advogado</th>" : '';
        $colCount = $isAdmin ? 9 : 8;

        $rows = '';
        $i = 0;
        foreach ($grouped as $data => $dateEntries) {
            $dateSubtotalSeg = $dateEntries->sum('duracao_segundos');
            $dateSubtotalValor = $dateEntries->sum('valor_calculado');

            foreach ($dateEntries as $idx => $entry) {
                $rowBg = $i % 2 === 0 ? '#ffffff' : '#f8fafc';
                $demandaTitulo = $entry->demanda->titulo ?? '—';
                $categoria = $entry->demanda->categoria ?? '';
                $empresa = $entry->demanda->empresa->nome_fantasia ?? '—';
                $advogado = $entry->usuario->name ?? "#{$entry->usuario_id}";
                $valorHoraFmt = 'R$ ' . number_format($entry->valor_hora_usado, 2, ',', '.');
                $valorCalcFmt = 'R$ ' . number_format($entry->valor_calculado, 2, ',', '.');

                $dataTd = '';
                if ($idx === 0) {
                    $rowspan = count($dateEntries);
                    $dataTd = "<td rowspan='{$rowspan}' style='padding:10px 8px;border-bottom:1px solid #e5e7eb;font-size:10px;font-weight:700;color:#0A05A1;vertical-align:top;'><span style='background:#F2F2F2;padding:3px 8px;border-radius:4px;'>{$data}</span></td>";
                }

                $advTd = $isAdmin ? "<td style='padding:10px 8px;border-bottom:1px solid #e5e7eb;font-size:10px;color:#666666;'>{$advogado}</td>" : '';

                $categoriaSub = $categoria ? "<div style='font-size:8px;color:#94a3b8;margin-top:1px;'>{$categoria}</div>" : '';

                $rows .= "<tr style='background:{$rowBg};'>
                    {$dataTd}
                    <td style='padding:10px 8px;border-bottom:1px solid #e5e7eb;font-size:10px;font-weight:bold;color:#0A05A1;'>{$demandaTitulo}{$categoriaSub}</td>
                    {$advTd}
                    <td style='padding:10px 8px;border-bottom:1px solid #e5e7eb;font-size:10px;color:#666666;'>{$empresa}</td>
                    <td style='padding:10px 8px;border-bottom:1px solid #e5e7eb;font-size:10px;text-align:center;color:#666666;'>{$entry->hora_inicio}</td>
                    <td style='padding:10px 8px;border-bottom:1px solid #e5e7eb;font-size:10px;text-align:center;color:#666666;'>{$entry->hora_fim}</td>
                    <td style='padding:10px 8px;border-bottom:1px solid #e5e7eb;font-size:10px;text-align:right;font-weight:700;color:#Fe8330;'>{$entry->duracao_formatada}</td>
                    <td style='padding:10px 8px;border-bottom:1px solid #e5e7eb;font-size:10px;text-align:right;color:#666666;'>{$valorHoraFmt}</td>
                    <td style='padding:10px 8px;border-bottom:1px solid #e5e7eb;font-size:10px;text-align:right;font-weight:700;color:#0A05A1;'>{$valorCalcFmt}</td>
                </tr>";
                $i++;
            }

            // Subtotal row
            $subtotalDuracao = $this->formatarTempo((int) $dateSubtotalSeg);
            $subtotalValorFmt = 'R$ ' . number_format($dateSubtotalValor, 2, ',', '.');
            $subColSpan = $colCount - 2;
            $rows .= "<tr style='background:#F2F2F2;'>
                <td colspan='{$subColSpan}' style='padding:6px 8px;text-align:right;font-size:9px;font-weight:700;color:#666666;text-transform:uppercase;letter-spacing:0.5px;border-bottom:2px solid #e2e8f0;'>Subtotal {$data}</td>
                <td style='padding:6px 8px;text-align:right;font-size:10px;font-weight:700;color:#0A05A1;border-bottom:2px solid #e2e8f0;'>{$subtotalDuracao}</td>
                <td style='padding:6px 8px;text-align:right;font-size:10px;font-weight:700;color:#Fe8330;border-bottom:2px solid #e2e8f0;'>{$subtotalValorFmt}</td>
            </tr>";
        }

        // Total geral row
        $totalColSpan = $colCount - 2;
        $rows .= "<tr style='background:#F2F2F2;'>
            <td colspan='{$totalColSpan}' style='padding:10px 8px;text-align:right;font-size:10px;font-weight:bold;color:#0A05A1;text-transform:uppercase;letter-spacing:0.5px;border-top:2px solid #0A05A1;'>Total Geral</td>
            <td style='padding:10px 8px;text-align:right;font-size:12px;font-weight:bold;color:#0A05A1;border-top:2px solid #0A05A1;'>{$totalFormatado}</td>
            <td style='padding:10px 8px;text-align:right;font-size:12px;font-weight:bold;color:#Fe8330;border-top:2px solid #0A05A1;'>{$totalValorFormatado}</td>
        </tr>";

        $emptyMessage = $totalRegistros === 0
            ? "<tr><td colspan='{$colCount}' style='text-align:center;padding:40px;color:#9ca3af;font-size:12px;'>Nenhum registro encontrado no período</td></tr>"
            : '';
        $tableRows = $totalRegistros > 0 ? $rows : $emptyMessage;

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
                <div style="font-family:Arial,Helvetica,sans-serif;font-size:22px;font-weight:bold;color:#0A05A1;margin-bottom:2px;">Relatório de Horas</div>
                <div style="font-family:Arial,Helvetica,sans-serif;font-size:13px;font-weight:bold;color:#666666;">Controle de produtividade e faturamento por hora</div>
                <div style="font-family:Arial,Helvetica,sans-serif;font-size:10px;color:#666666;margin-top:2px;">Período: {$dataInicioFmt} a {$dataFimFmt}</div>
                <div style="font-family:Arial,Helvetica,sans-serif;font-size:10px;color:#666666;margin-top:2px;">{$dataRelatorio}</div>
            </td>
            <td style="border-bottom:3px solid #0A05A1;padding-bottom:12px;text-align:right;vertical-align:middle;">
                {$logoHtml}
            </td>
        </tr>
    </table>

    <!-- Summary Cards -->
    <table style="width:100%;margin-bottom:20px;border-collapse:collapse;">
        <tr>
            <td style="width:25%;padding:12px;background:#F2F2F2;border-radius:8px;text-align:center;border:1px solid #e2e8f0;">
                <div style="font-size:8px;font-weight:700;color:#666666;text-transform:uppercase;letter-spacing:0.5px;">Total Horas</div>
                <div style="font-size:18px;font-weight:bold;color:#0A05A1;margin-top:4px;">{$totalFormatado}</div>
            </td>
            <td style="width:4px;"></td>
            <td style="width:25%;padding:12px;background:#F2F2F2;border-radius:8px;text-align:center;border:1px solid #e2e8f0;">
                <div style="font-size:8px;font-weight:700;color:#666666;text-transform:uppercase;letter-spacing:0.5px;">Valor Total</div>
                <div style="font-size:18px;font-weight:bold;color:#Fe8330;margin-top:4px;">{$totalValorFormatado}</div>
            </td>
            <td style="width:4px;"></td>
            <td style="width:25%;padding:12px;background:#F2F2F2;border-radius:8px;text-align:center;border:1px solid #e2e8f0;">
                <div style="font-size:8px;font-weight:700;color:#666666;text-transform:uppercase;letter-spacing:0.5px;">Registros</div>
                <div style="font-size:18px;font-weight:bold;color:#0A05A1;margin-top:4px;">{$totalRegistros}</div>
            </td>
            <td style="width:4px;"></td>
            <td style="width:25%;padding:12px;background:#F2F2F2;border-radius:8px;text-align:center;border:1px solid #e2e8f0;">
                <div style="font-size:8px;font-weight:700;color:#666666;text-transform:uppercase;letter-spacing:0.5px;">Média/Dia</div>
                <div style="font-size:18px;font-weight:bold;color:#Fe8330;margin-top:4px;">{$mediaDiaFormatada}</div>
            </td>
        </tr>
    </table>

    <!-- Table -->
    <table style="width:100%;border-collapse:collapse;border:1px solid #e2e8f0;border-radius:8px;overflow:hidden;">
        <thead>
            <tr style="background:#0A05A1;">
                <th style="padding:10px 8px;font-size:9px;font-weight:700;color:#ffffff;text-transform:uppercase;letter-spacing:0.5px;text-align:left;">Data</th>
                <th style="padding:10px 8px;font-size:9px;font-weight:700;color:#ffffff;text-transform:uppercase;letter-spacing:0.5px;text-align:left;">Demanda</th>
                {$advCol}
                <th style="padding:10px 8px;font-size:9px;font-weight:700;color:#ffffff;text-transform:uppercase;letter-spacing:0.5px;text-align:left;">Empresa</th>
                <th style="padding:10px 8px;font-size:9px;font-weight:700;color:#ffffff;text-transform:uppercase;letter-spacing:0.5px;text-align:center;">Início</th>
                <th style="padding:10px 8px;font-size:9px;font-weight:700;color:#ffffff;text-transform:uppercase;letter-spacing:0.5px;text-align:center;">Fim</th>
                <th style="padding:10px 8px;font-size:9px;font-weight:700;color:#ffffff;text-transform:uppercase;letter-spacing:0.5px;text-align:right;">Duração</th>
                <th style="padding:10px 8px;font-size:9px;font-weight:700;color:#ffffff;text-transform:uppercase;letter-spacing:0.5px;text-align:right;">Valor/Hora</th>
                <th style="padding:10px 8px;font-size:9px;font-weight:700;color:#ffffff;text-transform:uppercase;letter-spacing:0.5px;text-align:right;">Valor</th>
            </tr>
        </thead>
        <tbody>
            {$tableRows}
        </tbody>
    </table>

    <!-- Footer -->
    <div style="margin-top:20px;padding-top:10px;border-top:1px solid #e5e7eb;text-align:center;">
        <div style="font-size:9px;color:#666666;">{$dataRelatorio}</div>
    </div>

</body>
</html>
HTML;
    }

    private function formatarTempo(int $segundos): string
    {
        $h = floor($segundos / 3600);
        $m = floor(($segundos % 3600) / 60);
        $s = $segundos % 60;
        return sprintf('%02d:%02d:%02d', $h, $m, $s);
    }
}
