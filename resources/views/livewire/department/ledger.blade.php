<?php

/**
 * A department login's own ledger (read only): every cheque and payment across all companies
 * together, with a running "remaining", a date range and print / PDF / Excel.
 * The department always comes from the signed-in login, never from the request.
 *     <livewire:department.ledger />
 */

use App\Services\DepartmentPortal;
use App\Support\Money;

use function Livewire\Volt\{computed, mount, state};

state(['from' => ''])->url(except: '');
state(['to' => ''])->url(except: '');

mount(fn () => abort_unless(auth()->user()?->isDepartment() && auth()->user()->department_id, 403));

$validDate = fn (string $d) => preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && strtotime($d) !== false ? $d : null;

$data = computed(function () {
    $from = $this->validDate((string) $this->from);
    $to = $this->validDate((string) $this->to);
    if ($from && $to && $from > $to) {
        [$from, $to] = [$to, $from];
    }

    return app(DepartmentPortal::class)->ledger(auth()->user()->department, $from, $to);
});

$preset = function (string $range) {
    [$this->from, $this->to] = match ($range) {
        'month' => [now()->startOfMonth()->toDateString(), now()->toDateString()],
        'last-month' => [now()->subMonthNoOverflow()->startOfMonth()->toDateString(), now()->subMonthNoOverflow()->endOfMonth()->toDateString()],
        'year' => [now()->startOfYear()->toDateString(), now()->toDateString()],
        default => ['', ''],
    };
    unset($this->data);
};

?>

@php
    $d = $this->data;
    $q = array_filter(['from' => $d['from']?->toDateString(), 'to' => $from || $to ? $d['to']->toDateString() : null]);
@endphp

<div>
    <div class="card mb-3">
        <div class="card-body d-flex flex-wrap gap-2 align-items-center py-2">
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
                <a class="btn btn-sm btn-light" target="_blank" data-no-busy href="{{ route('department.ledger.export', ['print'] + $q) }}"><i class="ri-printer-line me-1"></i>Print</a>
                <a class="btn btn-sm btn-danger" data-busy-ms="4000" href="{{ route('department.ledger.export', ['pdf'] + $q) }}"><i class="ri-file-pdf-2-line me-1"></i>PDF</a>
                <a class="btn btn-sm btn-success" data-busy-ms="3000" href="{{ route('department.ledger.export', ['csv'] + $q) }}"><i class="ri-file-excel-2-line me-1"></i>Excel</a>
            </div>
        </div>
        <div class="card-footer py-1 fs-12 text-muted">
            <i class="ri-calendar-line me-1"></i>{{ $d['from'] ? $d['from']->format('d M Y') : 'From the beginning' }} – {{ $d['to']->format('d M Y') }}
        </div>
    </div>

    <div wire:loading.class="ams-loading" wire:target="from,to,preset">
        <div class="row g-3 mb-3">
            <div class="col-sm-6 col-xl-3"><x-stat-card label="Opening" :value="money($d['opening'])" icon="ri-flag-line" color="secondary" :hint="$d['from'] ? 'Remaining on '.e($d['from']->format('d M Y')) : 'From the beginning'" /></div>
            <div class="col-sm-6 col-xl-3"><x-stat-card label="Cheques" :value="money($d['totals']['cheques'])" icon="ri-bank-card-line" color="success" :hint="number_format($d['counts']['cheques']).' '.\Illuminate\Support\Str::plural('cheque', $d['counts']['cheques']).(Money::isPositive($d['totals']['taxes']) ? ' · taxes taken '.e(money($d['totals']['taxes'])) : '')" /></div>
            <div class="col-sm-6 col-xl-3"><x-stat-card label="Payments" :value="money($d['totals']['payments'])" icon="ri-hand-coin-line" color="warning" :hint="number_format($d['counts']['payments']).' '.\Illuminate\Support\Str::plural('payment', $d['counts']['payments'])" /></div>
            <div class="col-sm-6 col-xl-3"><x-stat-card label="Remaining" :value="money($d['closing'])" icon="ri-scales-3-line" :color="Money::isNegative($d['closing']) ? 'danger' : 'primary'" :hint="'On '.e($d['to']->format('d M Y'))" /></div>
        </div>

        <div class="card">
            <div class="table-responsive">
                <table class="table table-sm table-hover align-middle mb-0 fs-13 ams-table">
                    <thead class="table-light">
                        <tr>
                            <th>Date</th>
                            <th>Entry</th>
                            <th>Cheque details</th>
                            <th>Bank / cash</th>
                            <th>Reference</th>
                            <th class="money text-end">Cheques</th>
                            <th class="money text-end">Payments</th>
                            <th class="money text-end">Remaining</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr class="table-light fw-semibold">
                            <td colspan="7">Opening balance</td>
                            <td class="money text-end text-nowrap {{ Money::isNegative($d['opening']) ? 'text-danger' : '' }}">{{ money($d['opening']) }}</td>
                        </tr>
                        @forelse ($d['rows'] as $r)
                            <tr wire:key="dl-{{ $r['id'] }}">
                                <td class="text-nowrap">{{ $r['date']->format('d M Y') }}</td>
                                <td style="min-width:220px">
                                    <span class="badge {{ $r['kind'] === 'cheque' ? 'bg-success-subtle text-success' : ($r['kind'] === 'payment' ? 'bg-warning-subtle text-warning' : ($r['kind'] === 'tax' ? 'bg-danger-subtle text-danger' : 'bg-secondary-subtle text-secondary')) }}">{{ $r['type'] }}</span>
                                    @if ($r['particulars'] !== $r['type'])<div>{{ $r['particulars'] }}</div>@endif
                                    @if ($r['notes'])<div class="fs-12 text-muted">{{ $r['notes'] }}</div>@endif
                                </td>
                                <td class="fs-12">
                                    @if ($r['cheque_number'])
                                        <div class="text-nowrap">No. {{ $r['cheque_number'] }}</div>
                                        @if ($r['issuing_branch'])<div class="text-muted">{{ $r['issuing_branch'] }}</div>@endif
                                        @if ($r['cheque_date'])<div class="text-muted text-nowrap">Dated {{ $r['cheque_date']->format('d M Y') }}</div>@endif
                                    @endif
                                </td>
                                <td>{{ $r['account'] }}</td>
                                <td class="fs-12">{{ $r['reference'] }}</td>
                                <td class="money text-end text-nowrap text-success">{{ $r['cheque'] ? money($r['cheque']) : '' }}</td>
                                <td class="money text-end text-nowrap text-warning">{{ $r['payment'] ? money($r['payment']) : '' }}</td>
                                <td class="money text-end text-nowrap {{ Money::isNegative($r['remaining']) ? 'text-danger' : '' }}">{{ money($r['remaining']) }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="8" class="text-center text-muted py-4">No entries in this period.</td></tr>
                        @endforelse
                    </tbody>
                    <tfoot class="table-light fw-semibold">
                        <tr>
                            <td colspan="5">Closing balance</td>
                            <td class="money text-end text-nowrap">{{ money($d['totals']['cheque']) }}</td>
                            <td class="money text-end text-nowrap">{{ money($d['totals']['payment']) }}</td>
                            <td class="money text-end text-nowrap {{ Money::isNegative($d['closing']) ? 'text-danger' : '' }}">{{ money($d['closing']) }}</td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        </div>
        <p class="fs-12 text-muted mt-2"><i class="ri-information-line me-1"></i>Remaining = cheques received − payments made for you. Below zero (red): more was paid for you than your cheques.</p>
    </div>
</div>
