<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ $title }}</title>
    <style>
        * { box-sizing: border-box; }
        body { font-family: DejaVu Sans, Arial, sans-serif; font-size: 10px; color: #212529; margin: {{ $forPdf ? '0' : '24px' }}; }
        h1 { font-size: 18px; margin: 0 0 2px; }
        h2 { font-size: 12px; margin: 16px 0 6px; }
        .muted { color: #6c757d; }
        .head { width: 100%; margin-bottom: 10px; }
        .head td { vertical-align: top; }
        .right { text-align: right; }
        .stats { width: 100%; border-collapse: separate; border-spacing: 6px 0; margin: 0 -6px 6px; }
        .stats td { border: 1px solid #dee2e6; padding: 6px 8px; }
        .stats .v { font-size: 13px; font-weight: bold; }
        table.lines { width: 100%; border-collapse: collapse; }
        table.lines th, table.lines td { border-bottom: 1px solid #dee2e6; padding: 4px 5px; vertical-align: top; }
        table.lines th { background: #f1f3f5; text-align: left; font-size: 9px; text-transform: uppercase; }
        table.lines td.num, table.lines th.num { text-align: right; white-space: nowrap; }
        tr.total td { background: #f8f9fa; font-weight: bold; }
        .neg { color: #dc3545; }
        .toolbar { margin-bottom: 16px; }
        .toolbar button, .toolbar a { padding: 6px 12px; font-size: 12px; margin-right: 6px; }
        @media print { .toolbar { display: none; } body { margin: 0; } }
    </style>
</head>
<body>
    @unless ($forPdf)
        <div class="toolbar">
            <button onclick="window.print()">Print</button>
            <a href="{{ route('reports.export', [$report, 'pdf'] + $query) }}">Download PDF</a>
            <a href="{{ route('reports.export', [$report, 'csv'] + $query) }}">Download Excel</a>
        </div>
    @endunless

    <table class="head">
        <tr>
            <td>
                <h1>{{ $title }}</h1>
                <div class="muted">{{ config('app.name') }}@if ($mine) · {{ auth()->user()->name }}@endif</div>
            </td>
            <td class="right">
                <strong>{{ $company ?? 'All companies' }}</strong><br>
                <span class="muted">Period: {{ $from ? $from->format('d M Y') : 'Beginning' }} – {{ $to->format('d M Y') }}</span>
            </td>
        </tr>
    </table>

    @if ($stats)
        <table class="stats"><tr>
            @foreach ($stats as $s)
                <td><div class="muted">{{ $s['label'] }}</div><div class="v">{{ money($s['value']) }}</div>@isset($s['hint'])<div class="muted">{{ $s['hint'] }}</div>@endisset</td>
            @endforeach
        </tr></table>
    @endif

    @foreach ($sections as $section)
        <h2>{{ $section['title'] }}</h2>
        <table class="lines">
            <thead>
                <tr>
                    @foreach ($section['columns'] as $c)
                        <th class="{{ in_array($c['type'] ?? 'text', ['money', 'int'], true) ? 'num' : '' }}">{{ $c['label'] }}</th>
                    @endforeach
                </tr>
            </thead>
            <tbody>
                @forelse ($section['rows'] as $row)
                    <tr>
                        @foreach ($section['columns'] as $c)
                            @php($v = $row[$c['key']] ?? null)
                            <td class="{{ in_array($c['type'] ?? 'text', ['money', 'int'], true) ? 'num' : '' }} {{ ! empty($c['signed']) && $v !== null && \App\Support\Money::isNegative($v) ? 'neg' : '' }}">{{ \App\Services\ReportService::cell($v, $c['type'] ?? null) }}</td>
                        @endforeach
                    </tr>
                @empty
                    <tr><td colspan="{{ count($section['columns']) }}" class="muted">{{ $section['empty'] }}</td></tr>
                @endforelse
                @if ($section['totals'] && $section['rows'])
                    <tr class="total">
                        @foreach ($section['columns'] as $c)
                            @php($type = $c['type'] ?? null)
                            <td class="{{ in_array($type, ['money', 'int'], true) ? 'num' : '' }}">{{ \App\Services\ReportService::cell($section['totals'][$c['key']] ?? null, $type === 'date' ? null : $type) }}</td>
                        @endforeach
                    </tr>
                @endif
            </tbody>
        </table>
    @endforeach

    @if ($note)<p class="muted" style="margin-top:10px">{{ $note }}</p>@endif
    <p class="muted" style="margin-top:14px">Generated {{ $generatedAt->format('d M Y H:i') }} · Amounts in PKR.</p>
</body>
</html>
