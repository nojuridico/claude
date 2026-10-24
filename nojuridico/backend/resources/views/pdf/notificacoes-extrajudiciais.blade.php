@php
    // Relatorio do Controle de Notificacoes Extrajudiciais -- mesmo desenho do
    // relatorio de certidoes (Ajustes 09/26, slide 15): (1) a conclusao,
    // (2) o que precisa de acao, (3) o quadro completo, (4) notas.
    // dompdf nao tem flex/grid: layout em tabelas. O rodape "Emitido em" +
    // "Pagina X de Y" e escrito no canvas pelo controller.
    //
    // As colunas do XLSX (COLUNAS_EXPORTACAO) continuam sendo o contrato do
    // `formato=json`; aqui o quadro agrupa as mesmas informacoes em menos
    // colunas para caber legivel numa folha.

    $corMarca = $empresaEmissora?->cor_primaria ?: '#0A05A1';
    $nomeEmissora = $empresaEmissora?->razao_social ?: ($empresaEmissora?->nome_fantasia ?: ($empresa ?? 'Empresa'));

    $logoSrc = null;
    if ($empresaEmissora && !empty($empresaEmissora->logo) && !str_starts_with($empresaEmissora->logo, 'http')
        && \Illuminate\Support\Facades\Storage::disk('public')->exists($empresaEmissora->logo)) {
        $logoPath = \Illuminate\Support\Facades\Storage::disk('public')->path($empresaEmissora->logo);
        $logoSrc = 'data:' . (@mime_content_type($logoPath) ?: 'image/png') . ';base64,' . base64_encode(file_get_contents($logoPath));
    }

    $fmtData = function (?string $iso): ?string {
        if (!$iso) {
            return null;
        }
        try {
            return \Illuminate\Support\Carbon::parse($iso)->format('d/m/Y');
        } catch (\Throwable $e) {
            return $iso;
        }
    };
    $plural = fn (int $n, string $um, string $varios) => $n . ' ' . ($n === 1 ? $um : $varios);
    $hoje = now()->startOfDay();
    $diasAte = fn (string $iso) => (int) $hoje->diffInDays(\Illuminate\Support\Carbon::parse($iso)->startOfDay(), false);

    $status = [
        'ok' => ['cor' => '#15803d', 'fundo' => '#f0fdf4', 'borda' => '#bbf7d0', 'rotulo' => 'Em dia'],
        'atencao' => ['cor' => '#b45309', 'fundo' => '#fffbeb', 'borda' => '#fde68a', 'rotulo' => 'Atenção'],
        'critico' => ['cor' => '#b91c1c', 'fundo' => '#fef2f2', 'borda' => '#fecaca', 'rotulo' => 'Prazos esgotados'],
    ];
    $st = $status[$resumo['esgotado'] > 0 ? 'critico' : ($resumo['vencendo'] > 0 ? 'atencao' : 'ok')];

    $motivos = [];
    if ($resumo['esgotado']) { $motivos[] = $plural($resumo['esgotado'], 'notificação com prazo esgotado', 'notificações com prazo esgotado'); }
    if ($resumo['vencendo']) { $motivos[] = $plural($resumo['vencendo'], 'prazo vencendo', 'prazos vencendo') . ' em até ' . $plural($limiar, 'dia', 'dias'); }
    if ($resumo['aguardando_retorno']) { $motivos[] = $plural($resumo['aguardando_retorno'], 'aguardando retorno do destinatário', 'aguardando retorno dos destinatários'); }
    $conclusao = match (true) {
        $resumo['total'] === 0 => 'Nenhuma notificação no recorte escolhido.',
        count($motivos) === 0 => 'Nenhum prazo esgotado ou vencendo e nenhuma notificação ativa aguardando retorno.',
        count($motivos) === 1 => ucfirst($motivos[0]) . '.',
        default => ucfirst(implode(', ', array_slice($motivos, 0, -1))) . ' e ' . end($motivos) . '.',
    };

    $seloPrazo = function (array $l) use ($diasAte, $plural, $limiar): array {
        if ($l['encerrada']) {
            return ['#4b5563', '#f3f4f6', 'Encerrada'];
        }
        if (!$l['data_limite']) {
            return ['#4b5563', '#f3f4f6', 'Não iniciado'];
        }
        $d = $diasAte($l['data_limite']);
        if ($l['prazo_esgotado'] || $d < 0) {
            return ['#b91c1c', '#fef2f2', 'Esgotado há ' . $plural(abs($d), 'dia', 'dias')];
        }
        if ($d === 0) {
            return ['#b45309', '#fffbeb', 'Vence hoje'];
        }
        if ($d <= $limiar) {
            return ['#b45309', '#fffbeb', 'Faltam ' . $plural($d, 'dia', 'dias')];
        }
        return ['#15803d', '#f0fdf4', 'Faltam ' . $plural($d, 'dia', 'dias')];
    };
    $corResultado = [
        'cumprida' => ['#15803d', '#f0fdf4'],
        'cumprimento_parcial' => ['#b45309', '#fffbeb'],
        'providencia_necessaria' => ['#b91c1c', '#fef2f2'],
        'retorno_em_analise' => ['#1d4ed8', '#eff6ff'],
        'aguardando_retorno' => ['#4b5563', '#f3f4f6'],
    ];
    $maxPontos = 15;
@endphp
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <title>Notificações extrajudiciais</title>
    <style>
        @page { margin: 34px 38px 52px 38px; }
        * { font-family: Helvetica, Arial, sans-serif; }
        body { font-size: 10px; color: #1f2937; margin: 0; line-height: 1.4; }
        table { border-collapse: collapse; width: 100%; }
        .rotulo { font-size: 7.5px; color: #6b7280; text-transform: uppercase; letter-spacing: 0.8px; font-weight: bold; }
        .secao { font-size: 11px; font-weight: bold; color: #111827; margin: 20px 0 8px; padding-bottom: 5px; border-bottom: 1px solid #e5e7eb; }
        .muted { color: #6b7280; }
        .selo { display: inline-block; padding: 2px 7px; border-radius: 3px; font-size: 8.5px; font-weight: bold; }
        .quadro th { font-size: 7.5px; color: #6b7280; text-transform: uppercase; letter-spacing: 0.6px; text-align: left; padding: 6px 8px; border-bottom: 1.5px solid #d1d5db; }
        .quadro td { padding: 7px 8px; border-bottom: 1px solid #f0f1f3; vertical-align: top; font-size: 9.5px; }
        .quadro tr.esgotada td { background: #fef2f2; }
        thead { display: table-header-group; }
        tr { page-break-inside: avoid; }
        .ponto { page-break-inside: avoid; margin-bottom: 7px; padding-left: 10px; border-left: 3px solid #e5e7eb; }
    </style>
</head>
<body>

{{-- Cabecalho: quem emite x o que e o documento --}}
<table>
    <tr>
        <td style="vertical-align:middle;">
            @if($logoSrc)
                <img src="{{ $logoSrc }}" style="max-height:38px;max-width:160px;" />
            @else
                <span style="font-size:10px;font-weight:bold;color:{{ $corMarca }};">{{ $nomeEmissora }}</span>
            @endif
        </td>
        <td style="text-align:right;vertical-align:middle;">
            <div class="rotulo">Relatório de notificações extrajudiciais</div>
            <div style="font-size:8.5px;color:#6b7280;margin-top:2px;">Emitido em {{ $gerado_em }}</div>
        </td>
    </tr>
</table>
<div style="height:2px;background:{{ $corMarca }};margin:10px 0 18px;"></div>

{{-- Recorte --}}
<div class="rotulo">Recorte</div>
<div style="font-size:15px;font-weight:bold;color:#111827;margin-top:3px;">
    {{ count($filtros) ? 'Notificações filtradas' : 'Todas as notificações' }}
    <span style="font-weight:normal;color:#6b7280;font-size:11px;">· {{ $plural($total, 'notificação', 'notificações') }}</span>
</div>
<div style="font-size:9.5px;color:#4b5563;margin-top:2px;">
    {{ count($filtros) ? implode(' · ', $filtros) : 'Sem filtros aplicados.' }}
</div>

{{-- Conclusao --}}
<table style="margin-top:14px;border:1px solid {{ $st['borda'] }};background:{{ $st['fundo'] }};">
    <tr>
        <td style="width:4px;background:{{ $st['cor'] }};"></td>
        <td style="padding:12px 14px;vertical-align:middle;">
            <div class="rotulo" style="color:{{ $st['cor'] }};">Situação</div>
            <div style="font-size:16px;font-weight:bold;color:{{ $st['cor'] }};margin-top:2px;">{{ $st['rotulo'] }}</div>
            <div style="font-size:10px;color:#374151;margin-top:4px;">{{ $conclusao }}</div>
        </td>
    </tr>
</table>

{{-- Numeros --}}
<table style="margin-top:10px;">
    <tr>
        @foreach([
            ['Notificações', $resumo['total'], '#111827'],
            ['Aguardando retorno', $resumo['aguardando_retorno'], '#111827'],
            ['Vencem em até ' . $plural($limiar, 'dia', 'dias'), $resumo['vencendo'], '#b45309'],
            ['Prazo esgotado', $resumo['esgotado'], '#b91c1c'],
            ['Cumpridas', $resumo['cumpridas'], '#15803d'],
        ] as [$rot, $num, $cor])
            <td style="width:20%;padding:9px 10px;border:1px solid #e5e7eb;">
                <div style="font-size:16px;font-weight:bold;color:{{ $num > 0 ? $cor : '#9ca3af' }};">{{ $num }}</div>
                <div class="rotulo" style="margin-top:1px;">{{ $rot }}</div>
            </td>
        @endforeach
    </tr>
</table>

@if($truncado)
    <div style="margin-top:10px;padding:6px 9px;background:#fffbeb;color:#92400e;font-size:9px;border:1px solid #fde68a;">
        O quadro abaixo mostra as {{ $limite }} primeiras de {{ $total }} notificações. Os números acima consideram todas. Refine os filtros para detalhar o restante.
    </div>
@endif

{{-- O que precisa de acao --}}
@if($esgotadas->count() || $vencendoLista->count())
    <div class="secao">Pontos de atenção</div>

    @foreach($esgotadas->take($maxPontos) as $l)
        <div class="ponto" style="border-left-color:#b91c1c;">
            <span class="selo" style="background:#fef2f2;color:#b91c1c;">Prazo esgotado</span>
            <strong style="margin-left:4px;">{{ $l['destinatario_nome'] }}</strong>
            <span class="muted">· {{ $l['referencia'] }} · limite em {{ $fmtData($l['data_limite']) }}{{ $l['responsavel'] ? ' · ' . $l['responsavel']['name'] : '' }}</span>
        </div>
    @endforeach
    @if($esgotadas->count() > $maxPontos)
        <div class="muted" style="margin:0 0 8px 13px;font-size:9px;">e mais {{ $plural($esgotadas->count() - $maxPontos, 'notificação', 'notificações') }} com prazo esgotado (ver quadro).</div>
    @endif

    @foreach($vencendoLista->take($maxPontos) as $l)
        @php $d = $diasAte($l['data_limite']); @endphp
        <div class="ponto" style="border-left-color:#d97706;">
            <span class="selo" style="background:#fffbeb;color:#b45309;">{{ $d <= 0 ? 'Vence hoje' : 'Vence em ' . $plural($d, 'dia', 'dias') }}</span>
            <strong style="margin-left:4px;">{{ $l['destinatario_nome'] }}</strong>
            <span class="muted">· {{ $l['referencia'] }} · limite em {{ $fmtData($l['data_limite']) }}{{ $l['responsavel'] ? ' · ' . $l['responsavel']['name'] : '' }}</span>
        </div>
    @endforeach
    @if($vencendoLista->count() > $maxPontos)
        <div class="muted" style="margin:0 0 8px 13px;font-size:9px;">e mais {{ $plural($vencendoLista->count() - $maxPontos, 'prazo', 'prazos') }} vencendo (ver quadro).</div>
    @endif
@endif

{{-- Quadro completo --}}
<div class="secao">Quadro de notificações</div>
@if(count($itens) === 0)
    <div class="muted" style="padding:18px 0;text-align:center;">Nenhuma notificação para os filtros aplicados.</div>
@else
    <table class="quadro" style="table-layout:fixed;">
        <thead>
            <tr>
                <th style="width:36%;">Destinatário</th>
                <th style="width:12%;">Envio</th>
                <th style="width:14%;">Prazo</th>
                <th style="width:15%;">Resultado</th>
                <th style="width:10%;">Retorno</th>
                <th style="width:13%;">Responsável</th>
            </tr>
        </thead>
        <tbody>
            @foreach($itens as $l)
                @php
                    [$pCor, $pFundo, $pRot] = $seloPrazo($l);
                    [$rCor, $rFundo] = $corResultado[$l['resultado']] ?? ['#4b5563', '#f3f4f6'];
                    $entrega = $l['visualizado_em']
                        ? 'Aberta em ' . $fmtData($l['visualizado_em'])
                        : ($l['entregue_em'] ? 'Entregue em ' . $fmtData($l['entregue_em']) : ($rotuloStatusTecnico[$l['status_tecnico']] ?? $l['status_tecnico']));
                @endphp
                <tr class="{{ !$l['encerrada'] && $l['prazo_esgotado'] ? 'esgotada' : '' }}">
                    <td>
                        <span style="font-weight:bold;color:#111827;">{{ $l['destinatario_nome'] }}</span>
                        <div class="muted" style="font-size:8.5px;margin-top:1px;">{{ $l['referencia'] }}{{ $l['destinatario_email'] ? ' · ' . $l['destinatario_email'] : '' }}</div>
                        @if(!empty($l['documento_titulo']))<div class="muted" style="font-size:8.5px;">{{ $l['documento_titulo'] }}</div>@endif
                    </td>
                    <td>
                        {{ $fmtData($l['enviado_em']) ?? '—' }}
                        <div class="muted" style="font-size:8.5px;margin-top:1px;">{{ $entrega }}</div>
                    </td>
                    <td>
                        <span class="selo" style="background:{{ $pFundo }};color:{{ $pCor }};">{{ $pRot }}</span>
                        @if($l['data_limite'])<div class="muted" style="font-size:8.5px;margin-top:2px;">Limite {{ $fmtData($l['data_limite']) }}</div>@endif
                    </td>
                    <td><span class="selo" style="background:{{ $rFundo }};color:{{ $rCor }};">{{ $rotuloResultado[$l['resultado']] ?? $l['resultado'] }}</span></td>
                    <td>
                        {{ $l['status_retorno'] === 'recebido' ? 'Recebido' : 'Sem retorno' }}
                        @if($l['retorno_no_prazo'] !== null)
                            <div style="font-size:8.5px;margin-top:1px;color:{{ $l['retorno_no_prazo'] ? '#15803d' : '#b91c1c' }};">{{ $l['retorno_no_prazo'] ? 'No prazo' : 'Fora do prazo' }}</div>
                        @endif
                    </td>
                    <td>{{ $l['responsavel']['name'] ?? '—' }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
@endif

{{-- Notas --}}
<div style="margin-top:16px;font-size:8px;color:#6b7280;line-height:1.5;">
    <div>"Vencendo" considera os prazos que terminam em até {{ $plural($limiar, 'dia', 'dias') }}, a janela configurada pela empresa. Notificações encerradas não entram nos prazos.</div>
    <div>"Aguardando retorno" conta as notificações ativas em que o destinatário ainda não respondeu.</div>
    <div>Relatório gerado a partir das notificações registradas até {{ $gerado_em }}.</div>
</div>

</body>
</html>
