@php
    // Relatorio de regularidade de UMA empresa titular -- o documento que o
    // escritorio manda ao cliente. Ordem de leitura pensada para quem recebe:
    // (1) a conclusao, (2) o que precisa de acao, (3) o quadro completo.
    // dompdf nao tem flex/grid: layout em tabelas.

    $corMarca = $empresa->cor_primaria ?: '#0A05A1';

    $status = [
        'regular' => ['cor' => '#15803d', 'fundo' => '#f0fdf4', 'borda' => '#bbf7d0', 'rotulo' => 'Regular'],
        'atencao' => ['cor' => '#b45309', 'fundo' => '#fffbeb', 'borda' => '#fde68a', 'rotulo' => 'Atenção'],
        'irregular' => ['cor' => '#b91c1c', 'fundo' => '#fef2f2', 'borda' => '#fecaca', 'rotulo' => 'Irregular'],
    ];
    $st = $status[$dossie['regularidade']] ?? $status['irregular'];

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

    // Logo da empresa EMISSORA (a que usa o sistema), embutido em base64:
    // o dompdf deste app roda com acesso remoto desligado.
    $logoSrc = null;
    if (!empty($empresa->logo) && !str_starts_with($empresa->logo, 'http')
        && \Illuminate\Support\Facades\Storage::disk('public')->exists($empresa->logo)) {
        $logoPath = \Illuminate\Support\Facades\Storage::disk('public')->path($empresa->logo);
        $logoSrc = 'data:' . (@mime_content_type($logoPath) ?: 'image/png') . ';base64,' . base64_encode(file_get_contents($logoPath));
    }
    $nomeEmissora = $empresa->razao_social ?: ($empresa->nome_fantasia ?: 'Empresa');

    $ordemEsferas = ['federal', 'trabalhista', 'estadual', 'municipal', 'judicial', 'cadastral', 'outra'];
    $rotuloEsfera = [
        'federal' => 'Federal', 'trabalhista' => 'Trabalhista', 'estadual' => 'Estadual',
        'municipal' => 'Municipal', 'judicial' => 'Judicial', 'cadastral' => 'Cadastral', 'outra' => 'Outras',
    ];
    $blocos = collect($dossie['esferas'])
        ->sortBy(fn ($b) => ($i = array_search($b['esfera'], $ordemEsferas, true)) === false ? 99 : $i)
        ->values();

    // Pontos de atencao, na ordem de gravidade: positivas, vencidas, nao
    // apresentadas, vencendo. So tipos exigidos entram (os demais nao mudam
    // a situacao da empresa), exceto positivas, que sempre aparecem.
    $vencidas = [];
    $faltando = [];
    $vencendo = [];
    $temEstimado = false;
    foreach ($blocos as $bloco) {
        foreach ($bloco['itens'] as $item) {
            $temEstimado = $temEstimado || (bool) ($item['certidao']['vencimento_estimado'] ?? false);
            if (!($item['tipo']['exigida'] ?? false)) {
                continue;
            }
            if ($item['situacao'] === 'vencida') {
                $vencidas[] = $item;
            } elseif ($item['situacao'] === 'faltando') {
                $faltando[] = $item;
            } elseif ($item['situacao'] === 'vencendo') {
                $vencendo[] = $item;
            }
        }
    }
    $positivas = collect($dossie['pendencias'])->where('resultado', 'positiva')->values();
    $efeitoNegativa = collect($dossie['pendencias'])->where('resultado', 'positiva_efeito_negativa')->values();

    // Frase de conclusao, gerada dos numeros -- o cliente le isto primeiro.
    $motivos = [];
    if ($positivas->count()) { $motivos[] = $plural($positivas->count(), 'certidão positiva', 'certidões positivas'); }
    if (count($vencidas)) { $motivos[] = $plural(count($vencidas), 'certidão exigida vencida', 'certidões exigidas vencidas'); }
    if (count($faltando)) { $motivos[] = $plural(count($faltando), 'certidão exigida não apresentada', 'certidões exigidas não apresentadas'); }
    if (count($vencendo)) { $motivos[] = $plural(count($vencendo), 'certidão vencendo nos próximos dias', 'certidões vencendo nos próximos dias'); }
    $conclusao = match (true) {
        $dossie['regularidade'] === 'regular' => 'Todas as certidões exigidas estão válidas e sem apontamentos.',
        count($motivos) === 0 => 'Há certidões que precisam de conferência.',
        count($motivos) === 1 => ucfirst($motivos[0]) . '.',
        default => ucfirst(implode(', ', array_slice($motivos, 0, -1))) . ' e ' . end($motivos) . '.',
    };

    $rotuloResultado = [
        'negativa' => 'Negativa',
        'positiva' => 'Positiva',
        'positiva_efeito_negativa' => 'Positiva c/ efeito de negativa',
    ];
    $gravidade = ['leve' => 'Leve', 'medio' => 'Média', 'grave' => 'Grave'];
    $pct = max(0, min(100, (int) $dossie['percentual']));
@endphp
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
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
        .quadro tr.grupo td { background: #f9fafb; font-size: 7.5px; font-weight: bold; color: #4b5563; text-transform: uppercase; letter-spacing: 0.8px; padding: 5px 8px; border-bottom: 1px solid #e5e7eb; }
        .quadro tr.positiva td { background: #fef2f2; }
        thead { display: table-header-group; }
        tr { page-break-inside: avoid; }
        .ponto { page-break-inside: avoid; margin-bottom: 9px; padding-left: 10px; border-left: 3px solid #e5e7eb; }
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
            <div class="rotulo">Relatório de regularidade de certidões</div>
            <div style="font-size:8.5px;color:#6b7280;margin-top:2px;">Emitido em {{ $geradoEm }}</div>
        </td>
    </tr>
</table>
<div style="height:2px;background:{{ $corMarca }};margin:10px 0 18px;"></div>

{{-- Empresa titular --}}
<div class="rotulo">Empresa</div>
<div style="font-size:17px;font-weight:bold;color:#111827;margin-top:3px;">{{ $dossie['parte']['nome'] }}</div>
<div style="font-size:10px;color:#4b5563;margin-top:2px;">
    {{ ($dossie['parte']['tipo'] ?? 'pj') === 'pf' ? 'CPF' : 'CNPJ' }} {{ $dossie['parte']['documento'] ?: 'não informado' }}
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
        <td style="width:34%;padding:12px 14px;vertical-align:middle;">
            <div style="font-size:9px;color:#374151;">
                <strong>{{ $dossie['exigidas_em_dia'] }} de {{ $dossie['exigidas_total'] }}</strong> certidões exigidas em dia
            </div>
            <table style="margin-top:5px;height:6px;">
                <tr>
                    @if($pct > 0)<td style="width:{{ $pct }}%;height:6px;background:{{ $st['cor'] }};"></td>@endif
                    @if($pct < 100)<td style="height:6px;background:#e5e7eb;"></td>@endif
                </tr>
            </table>
            <div style="font-size:8px;color:#6b7280;margin-top:3px;">{{ $pct }}%</div>
        </td>
    </tr>
</table>

{{-- Numeros --}}
<table style="margin-top:10px;">
    <tr>
        @foreach([
            ['Em dia', $dossie['exigidas_em_dia'], '#15803d'],
            ['Vencendo em breve', $dossie['vencendo'] ?? 0, '#b45309'],
            ['Vencidas ou não apresentadas', ($dossie['vencidas'] ?? 0) + ($dossie['faltando'] ?? 0), '#b91c1c'],
            ['Positivas', $dossie['positivas'] ?? 0, '#b91c1c'],
        ] as [$rot, $num, $cor])
            <td style="width:25%;padding:9px 10px;border:1px solid #e5e7eb;">
                <div style="font-size:16px;font-weight:bold;color:{{ $num > 0 ? $cor : '#9ca3af' }};">{{ $num }}</div>
                <div class="rotulo" style="margin-top:1px;">{{ $rot }}</div>
            </td>
        @endforeach
    </tr>
</table>

{{-- O que precisa de acao --}}
@if($positivas->count() || count($vencidas) || count($faltando) || count($vencendo) || $efeitoNegativa->count())
    <div class="secao">Pontos de atenção</div>

    @foreach($positivas as $p)
        <div class="ponto" style="border-left-color:#b91c1c;">
            <div><span class="selo" style="background:#fef2f2;color:#b91c1c;">Positiva</span>
                <strong style="margin-left:4px;">{{ $p['tipo']['nome'] }}</strong>
                <span class="muted">{{ $p['orgao_emissor'] ? '· ' . $p['orgao_emissor'] : '' }}{{ $fmtData($p['data_emissao'] ?? null) ? ' · emitida em ' . $fmtData($p['data_emissao']) : '' }}</span>
            </div>
            @forelse($p['apontamentos'] as $a)
                <div style="margin-top:4px;font-size:9.5px;">
                    <strong>{{ $a['nome'] }}</strong>@if(!empty($a['descricao_apontamento'])) — {{ $a['descricao_apontamento'] }}@endif
                    @if(!empty($a['gravidade']))<span class="muted"> (gravidade {{ strtolower($gravidade[$a['gravidade']] ?? $a['gravidade']) }})</span>@endif
                </div>
            @empty
                <div class="muted" style="margin-top:4px;font-size:9px;">Apontamentos não detalhados — consulte a certidão.</div>
            @endforelse
        </div>
    @endforeach

    @foreach($vencidas as $i)
        <div class="ponto" style="border-left-color:#b91c1c;">
            <span class="selo" style="background:#fef2f2;color:#b91c1c;">Vencida</span>
            <strong style="margin-left:4px;">{{ $i['tipo']['nome'] }}</strong>
            <span class="muted">· venceu em {{ $fmtData($i['certidao']['data_vencimento'] ?? null) }} — emitir nova certidão</span>
        </div>
    @endforeach

    @foreach($faltando as $i)
        <div class="ponto" style="border-left-color:#9ca3af;">
            <span class="selo" style="background:#f3f4f6;color:#4b5563;">Não apresentada</span>
            <strong style="margin-left:4px;">{{ $i['tipo']['nome'] }}</strong>
        </div>
    @endforeach

    @foreach($vencendo as $i)
        @php $d = (int) ($i['certidao']['dias'] ?? 0); @endphp
        <div class="ponto" style="border-left-color:#d97706;">
            <span class="selo" style="background:#fffbeb;color:#b45309;">{{ $d <= 0 ? 'Vence hoje' : 'Vence em ' . $plural($d, 'dia', 'dias') }}</span>
            <strong style="margin-left:4px;">{{ $i['tipo']['nome'] }}</strong>
            <span class="muted">· vencimento em {{ $fmtData($i['certidao']['data_vencimento'] ?? null) }}</span>
        </div>
    @endforeach

    @foreach($efeitoNegativa as $p)
        <div class="ponto" style="border-left-color:#d97706;">
            <span class="selo" style="background:#fffbeb;color:#b45309;">Positiva c/ efeito de negativa</span>
            <strong style="margin-left:4px;">{{ $p['tipo']['nome'] }}</strong>
            <span class="muted">· regular, mas com débitos com exigibilidade suspensa</span>
            @foreach($p['apontamentos'] as $a)
                <div style="margin-top:3px;font-size:9px;"><strong>{{ $a['nome'] }}</strong>@if(!empty($a['descricao_apontamento'])) — {{ $a['descricao_apontamento'] }}@endif</div>
            @endforeach
        </div>
    @endforeach
@endif

{{-- Quadro completo --}}
<div class="secao">Quadro de certidões</div>
<table class="quadro" style="table-layout:fixed;">
    <colgroup>
        <col style="width:43%;">
        <col style="width:11%;">
        <col style="width:13%;">
        <col style="width:15%;">
        <col style="width:18%;">
    </colgroup>
    <thead>
        <tr>
            <th style="width:43%;">Certidão</th>
            <th style="width:11%;">Emissão</th>
            <th style="width:13%;">Validade</th>
            <th style="width:15%;">Resultado</th>
            <th style="width:18%;">Situação</th>
        </tr>
    </thead>
    <tbody>
        @foreach($blocos as $bloco)
            <tr class="grupo"><td colspan="5">{{ $rotuloEsfera[$bloco['esfera']] ?? ucfirst($bloco['esfera']) }}</td></tr>
            @foreach($bloco['itens'] as $item)
                @php
                    $c = $item['certidao'];
                    $res = $c['resultado'] ?? null;
                    $cadastral = $bloco['esfera'] === 'cadastral';

                    if ($res === 'positiva') {
                        [$sCor, $sFundo, $sRot] = ['#b91c1c', '#fef2f2', 'Positiva'];
                    } else {
                        [$sCor, $sFundo, $sRot] = match ($item['situacao']) {
                            'valida' => ['#15803d', '#f0fdf4', 'Válida'],
                            'vencendo' => ['#b45309', '#fffbeb', ((int) ($c['dias'] ?? 0)) <= 0 ? 'Vence hoje' : 'Vence em ' . $plural((int) $c['dias'], 'dia', 'dias')],
                            'vencida' => ['#b91c1c', '#fef2f2', 'Vencida'],
                            default => ['#4b5563', '#f3f4f6', 'Não apresentada'],
                        };
                    }

                    $resTexto = match (true) {
                        $c === null => '—',
                        $cadastral => 'Não se aplica',
                        default => $rotuloResultado[$res] ?? 'A confirmar',
                    };
                @endphp
                <tr class="{{ $res === 'positiva' ? 'positiva' : '' }}">
                    <td>
                        <span style="font-weight:bold;color:#111827;">{{ $item['tipo']['nome'] }}</span>
                        @unless($item['tipo']['exigida'])<span class="muted" style="font-size:8px;"> · não exigida</span>@endunless
                        @if(!empty($c['orgao_emissor']))<div class="muted" style="font-size:8.5px;margin-top:1px;">{{ $c['orgao_emissor'] }}</div>@endif
                    </td>
                    <td>{{ $fmtData($c['data_emissao'] ?? null) ?? '—' }}</td>
                    <td>
                        {{ $fmtData($c['data_vencimento'] ?? null) ?? '—' }}@if($c['vencimento_estimado'] ?? false)<span class="muted">*</span>@endif
                    </td>
                    <td>{{ $resTexto }}</td>
                    <td><span class="selo" style="background:{{ $sFundo }};color:{{ $sCor }};">{{ $sRot }}</span></td>
                </tr>
            @endforeach
        @endforeach
    </tbody>
</table>

{{-- Notas --}}
<div style="margin-top:16px;font-size:8px;color:#6b7280;line-height:1.5;">
    @if($temEstimado)
        <div>* Validade estimada: a certidão não informa prazo de validade; considerado o prazo padrão do tipo a partir da data de emissão.</div>
    @endif
    <div>A situação considera apenas as certidões marcadas como exigidas. Certidões positivas com efeito de negativa contam como regulares.</div>
    <div>Relatório gerado a partir das certidões cadastradas até {{ $geradoEm }}. A autenticidade de cada certidão pode ser conferida no site do órgão emissor.</div>
</div>

</body>
</html>
