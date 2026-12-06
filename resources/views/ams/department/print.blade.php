<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Department Ledger — {{ $department->name }}</title>
    <style>
        * { box-sizing: border-box; }
        body { font-family: DejaVu Sans, Arial, sans-serif; font-size: 9.5px; color: #212529; margin: {{ $forPdf ? '0' : '24px' }}; }
        h1 { font-size: 18px; margin: 0 0 2px; }
        .muted { color: #6c757d; }
        .head { width: 100%; margin-bottom: 14px; }
        .head td { vertical-align: top; }
        .right { text-align: right; }
        .sum { width: 100%; border-collapse: collapse; margin-bottom: 12px; }
        .sum td { border: 1px solid #dee2e6; padding: 6px 8px; width: 25%; }
        .sum .label { font-size: 8.5px; text-transform: uppercase; color: #6c757d; }
        .sum .value { font-size: 13px; font-weight: bold; }
        table.lines { width: 100%; border-collapse: collapse; }
        table.lines th, table.lines td { border-bottom: 1px solid #dee2e6; padding: 4px 5px; vertical-align: top; }
        table.lines th { background: #f1f3f5; text-align: left; font-size: 8.5px; text-transform: uppercase; }
        table.lines td.num, table.lines th.num { text-align: right; white-space: nowrap; }
        tr.opening td, tr.closing td { background: #f8f9fa; font-weight: bold; }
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
            <a href="{{ route('department.ledger.export', ['pdf'] + $query) }}">Download PDF</a>
        </div>
    @endunless

    <table class="head">
        <tr>
            <td>
                <h1>Department Ledger</h1>
                <div class="muted">{{ config('app.name') }}</div>
            </td>
            <td class="right">
                <strong>{{ $department->name }}</strong><br>
                @if ($department->city){{ $department->city }}<br>@endif
                <span class="muted">Period: {{ $from ? $from->format('d M Y') : 'Beginning' }} – {{ $to->format('d M Y') }}</span>
            </td>
        </tr>
    </table>

    <table class="sum">
        <tr>
            <td><div class="label">Opening</div><div class="value">{{ money($opening) }}</div></td>
            <td><div class="label">Cheques ({{ $counts['cheques'] }})</div><div class="value">{{ money($totals['cheques']) }}</div></td>
            <td><div class="label">Payments ({{ $counts['payments'] }})</div><div class="value">{{ money($totals['payments']) }}</div></td>
            @if (\App\Support\Money::isPositive($totals['taxes'] ?? 0))
                <td><div class="label">Taxes on cheques ({{ $counts['taxes'] }})</div><div class="value">{{ money($totals['taxes']) }}</div></td>
            @endif
            <td><div class="label">Remaining</div><div class="value {{ \App\Support\Money::isNegative($closing) ? 'neg' : '' }}">{{ money($closing) }}</div></td>
        </tr>
    </table>

    <table class="lines">
        <thead>
            <tr>
                <th>Date</th>
                <th>Entry</th>
                <th>Cheque details</th>
                <th>Bank / cash</th>
                <th>Ref</th>
                <th class="num">Cheques</th>
                <th class="num">Payments</th>
                <th class="num">Remaining</th>
            </tr>
        </thead>
        <tbody>
            <tr class="opening">
                <td colspan="7">Opening balance</td>
                <td class="num">{{ money($opening, false) }}</td>
            </tr>
            @forelse ($rows as $r)
                <tr>
                    <td style="white-space:nowrap">{{ $r['date']->format('d M Y') }}</td>
                    <td><strong>{{ $r['type'] }}</strong>@if ($r['particulars'] !== $r['type'])<br>{{ $r['particulars'] }}@endif
                        @if ($r['notes'])<br><span class="muted">{{ $r['notes'] }}</span>@endif</td>
                    <td>@if ($r['cheque_number'])No. {{ $r['cheque_number'] }}@if ($r['issuing_branch'])<br>{{ $r['issuing_branch'] }}@endif @if ($r['cheque_date'])<br><span class="muted">Dated {{ $r['cheque_date']->format('d M Y') }}</span>@endif @endif</td>
                    <td>{{ $r['account'] }}</td>
                    <td>{{ $r['reference'] }}</td>
                    <td class="num">{{ $r['cheque'] ? money($r['cheque'], false) : '' }}</td>
                    <td class="num">{{ $r['payment'] ? money($r['payment'], false) : '' }}</td>
                    <td class="num {{ \App\Support\Money::isNegative($r['remaining']) ? 'neg' : '' }}">{{ money($r['remaining'], false) }}</td>
                </tr>
            @empty
                <tr><td colspan="8" class="muted">No entries in this period.</td></tr>
            @endforelse
            <tr class="closing">
                <td colspan="5">Closing balance</td>
                <td class="num">{{ money($totals['cheque'], false) }}</td>
                <td class="num">{{ money($totals['payment'], false) }}</td>
                <td class="num {{ \App\Support\Money::isNegative($closing) ? 'neg' : '' }}">{{ money($closing, false) }}</td>
            </tr>
        </tbody>
    </table>

    <p class="muted" style="margin-top:10px">Remaining = cheques received − payments made for the department. Below zero: more was paid than the cheques received.</p>
    <p class="muted" style="margin-top:6px">Generated {{ $generatedAt->format('d M Y H:i') }} · Amounts in PKR.</p>
</body>
</html>
