<?php

/**
 * One report on screen (the data, print, PDF and Excel all come from ReportService):
 *     <livewire:reports.show report="balance-sheet" />
 * Filters (company, from, to) live in the address (?company=&from=&to=) so a link or reload keeps them.
 */

use App\Services\Balances;
use App\Services\ReportService;
use App\Support\Money;
use App\Support\Options;

use function Livewire\Volt\{computed, mount, on, state};

state(['report' => 'balance-sheet'])->locked();
state(['company' => ''])->url(except: '');
state(['from' => ''])->url(except: '');
state(['to' => ''])->url(except: '');

mount(function (string $report) {
    abort_unless(ReportService::canView(auth()->user(), $report), 403);
    $this->report = $report;
});

$companyId = fn () => filled($this->company) && is_numeric($this->company) ? (int) $this->company : null;

$validDate = fn (string $d) => preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && strtotime($d) !== false ? $d : null;

$data = computed(function () {
    $from = $this->validDate((string) $this->from);
    $to = $this->validDate((string) $this->to);
    if ($from && $to && $from > $to) {
        [$from, $to] = [$to, $from];
    }

    return app(ReportService::class)->build($this->report, auth()->user(), $this->companyId(), $from, $to);
});

$companyOptions = computed(fn () => ReportService::REPORTS[$this->report]['noCompany']
    ? [['value' => Balances::NONE, 'label' => 'No company (cash)'], ...Options::companies()]
    : Options::companies());

$preset = function (string $range) {
    [$this->from, $this->to] = match ($range) {
        'month' => [now()->startOfMonth()->toDateString(), now()->toDateString()],
        'last-month' => [now()->subMonthNoOverflow()->startOfMonth()->toDateString(), now()->subMonthNoOverflow()->endOfMonth()->toDateString()],
        'year' => [now()->startOfYear()->toDateString(), now()->toDateString()],
        default => ['', ''],
    };
    unset($this->data);
};

on(['transaction-updated' => function () {
    unset($this->data);
}, 'approval-updated' => function () {
    unset($this->data);
}]);

?>

@php
    $d = $this->data;
    $q = ReportService::query($this->companyId(), $d['from']?->toDateString(), $from || $to ? $d['to']->toDateString() : null);
    $cell = function ($value, ?string $type) {
        if ($value === null || $value === '') {
            return '';
        }
        return match ($type) {
            'money' => money($value),
            'date' => $value instanceof \DateTimeInterface ? $value->format('d M Y') : (string) $value,
            'int' => number_format((int) $value),
            default => $value,
        };
    };
@endphp

<div>
    <div class="card mb-3">
        <div class="card-body d-flex flex-wrap gap-2 align-items-center py-2">
            <div style="min-width:200px"><x-searchable-select wire:model.live="company" :options="$this->companyOptions" placeholder="All companies" size="sm" /></div>
            <div class="btn-group btn-group-sm" role="group" aria-label="Period">
                <button type="button" class="btn btn-light" wire:click="preset('month')">This month</button>
                <button type="button" class="btn btn-light" wire:click="preset('last-month')">Last month</button>
                <button type="button" class="btn btn-light" wire:click="preset('year')">This year</button>
                <button type="button" class="btn btn-light" wire:click="preset('all')">All</button>
            </div>
            <input type="date" class="form-control form-control-sm w-auto" wire:model.live="from" aria-label="From date" max="{{ now()->toDateString() }}">
            <span class="text-muted fs-12">to</span>
            <input type="date" class="form-control form-control-sm w-auto" wire:model.live="to" aria-label="To date" max="{{ now()->toDateString() }}">
            <div class="ms-auto d-flex gap-2">
                <a class="btn btn-sm btn-light" target="_blank" data-no-busy href="{{ route('reports.export', [$report, 'print'] + $q) }}"><i class="ri-printer-line me-1"></i>Print</a>
                <a class="btn btn-sm btn-danger" data-busy-ms="4000" href="{{ route('reports.export', [$report, 'pdf'] + $q) }}"><i class="ri-file-pdf-2-line me-1"></i>PDF</a>
                <a class="btn btn-sm btn-success" data-busy-ms="3000" href="{{ route('reports.export', [$report, 'csv'] + $q) }}"><i class="ri-file-excel-2-line me-1"></i>Excel</a>
            </div>
        </div>
        <div class="card-footer py-1 fs-12 text-muted">
            <i class="ri-calendar-line me-1"></i>{{ $d['from'] ? $d['from']->format('d M Y') : 'From the beginning' }} – {{ $d['to']->format('d M Y') }}
            · {{ $d['company'] ?? 'All companies' }}@if ($d['mine']) · only what you entered @endif
        </div>
    </div>

    <div wire:loading.class="ams-loading" wire:target="company,from,to,preset">
        @if ($d['stats'])
            <div class="row g-3 mb-3">
                @foreach ($d['stats'] as $s)
                    <div class="col-sm-6 col-xl-4">
                        <x-stat-card :label="$s['label']" :value="money($s['value'])" :icon="$s['icon']" :color="$s['color']" :hint="isset($s['hint']) ? e($s['hint']) : null" />
                    </div>
                @endforeach
            </div>
        @endif

        @foreach ($d['sections'] as $si => $section)
            <div class="card mb-3" wire:key="sec-{{ $report }}-{{ $si }}">
                <div class="card-header py-2 d-flex align-items-center">
                    <h5 class="card-title mb-0 me-auto">{{ $section['title'] }}</h5>
                    <span class="badge bg-light text-body">{{ count($section['rows']) }}</span>
                </div>
                <div class="table-responsive">
                    <table class="table table-sm table-hover align-middle mb-0 fs-13 ams-table">
                        <thead class="table-light">
                            <tr>
                                @foreach ($section['columns'] as $c)
                                    <th class="{{ in_array($c['type'] ?? 'text', ['money', 'int'], true) ? 'money text-end' : '' }} text-nowrap">{{ $c['label'] }}</th>
                                @endforeach
                                @if (collect($section['rows'])->contains(fn ($r) => ! empty($r['_link'])))<th></th>@endif
                                @if (collect($section['rows'])->contains(fn ($r) => ! empty($r['_actions'])))<th></th>@endif
                            </tr>
                        </thead>
                        <tbody>
                            @php($links = collect($section['rows'])->contains(fn ($r) => ! empty($r['_link'])))
                            @php($actions = collect($section['rows'])->contains(fn ($r) => ! empty($r['_actions'])))
                            @forelse ($section['rows'] as $ri => $row)
                                <tr @if (! empty($row['_link'])) class="ams-row-link" role="link" style="cursor:pointer" x-data x-on:click="if (! $event.target.closest('a')) window.location = @js($row['_link'])" @endif
                                    @class(['text-muted' => ! empty($row['_gone'])])>
                                    @foreach ($section['columns'] as $ci => $c)
                                        @php($type = $c['type'] ?? 'text')
                                        @php($v = $row[$c['key']] ?? null)
                                        <td class="{{ in_array($type, ['money', 'int'], true) ? 'money text-end text-nowrap' : ($type === 'date' ? 'text-nowrap' : '') }} {{ ! empty($c['signed']) && $v !== null && Money::isNegative($v) ? 'text-danger' : '' }} {{ $ci === 0 && $links ? 'fw-medium' : '' }}">
                                            @if ($ci === 0 && ! empty($row['_link']))
                                                <a href="{{ $row['_link'] }}" class="text-reset">{{ $cell($v, $type) }}</a>
                                            @else
                                                {{ $cell($v, $type) }}
                                            @endif
                                        </td>
                                    @endforeach
                                    @if ($links)<td class="text-end text-muted">@if (! empty($row['_link']))<i class="ri-arrow-right-s-line"></i>@endif</td>@endif
                                    @if ($actions)
                                        {{-- Edit / delete one entry (screen only; an agent's become requests to the admin) --}}
                                        <td class="text-end text-nowrap">
                                            @if ($a = $row['_actions'] ?? null)
                                                @if ($a['pending'])
                                                    <span class="badge bg-warning-subtle text-warning" title="Waiting for the admin">{{ $a['pending'] === 'delete' ? 'Delete' : 'Change' }} requested</span>
                                                @else
                                                    @php($mine = ! auth()->user()->isAdmin())
                                                    <button type="button" class="btn btn-sm btn-icon btn-light" title="{{ $mine ? 'Ask to edit' : 'Edit' }}"
                                                        x-on:click="$dispatch('tax-payment-edit', { id: {{ $a['id'] }} })"><i class="ri-pencil-line"></i></button>
                                                    <button type="button" class="btn btn-sm btn-icon btn-light text-danger" title="{{ $mine ? 'Ask to delete' : 'Delete' }}"
                                                        x-on:click="amsConfirm(@js($mine ? 'Ask the admin to delete this tax of '.money($row['amount'] ?? 0).'? It stays until the admin approves.' : 'Delete this tax of '.money($row['amount'] ?? 0).'? The bank and the department get it back.'), @js($mine ? 'Send request' : 'Delete')).then(ok => ok && $dispatch('tax-payment-delete', { id: {{ $a['id'] }} }))"><i class="ri-delete-bin-line"></i></button>
                                                @endif
                                            @endif
                                        </td>
                                    @endif
                                </tr>
                            @empty
                                <tr><td colspan="{{ count($section['columns']) + 2 }}" class="text-center text-muted py-4">{{ $section['empty'] }}</td></tr>
                            @endforelse
                        </tbody>
                        @if ($section['totals'] && $section['rows'])
                            <tfoot class="table-light fw-semibold">
                                <tr>
                                    @foreach ($section['columns'] as $c)
                                        @php($type = $c['type'] ?? 'text')
                                        @php($v = $section['totals'][$c['key']] ?? null)
                                        <td class="{{ in_array($type, ['money', 'int'], true) ? 'money text-end text-nowrap' : '' }} {{ ! empty($c['signed']) && $v !== null && Money::isNegative($v) ? 'text-danger' : '' }}">{{ $cell($v, $type === 'date' ? 'text' : $type) }}</td>
                                    @endforeach
                                    @if ($links)<td></td>@endif
                                    @if ($actions)<td></td>@endif
                                </tr>
                            </tfoot>
                        @endif
                    </table>
                </div>
            </div>
        @endforeach

        @if ($d['note'])
            <p class="fs-12 text-muted"><i class="ri-information-line me-1"></i>{{ $d['note'] }}</p>
        @endif
    </div>
</div>
