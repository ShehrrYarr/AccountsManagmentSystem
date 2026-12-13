<?php

/**
 * Government cheque register (every cheque is already deposited): live filters, summary tiles,
 * pagination. Embeddable on a company or department page via the locked ids.
 *
 * Each row is the cheque's bill: date, department, company, cheque no., then the rate amount, GST, their
 * total and one column per tax ("+ Tax" picks one from the Taxes list, × takes an empty one off), then the cheque amount and
 * the balance (cheque amount − total + all its taxes). Rate, GST and taxes are typed right in the cells by the admin or an agent and are a record only (no balances change).
 * Clicking a row opens a pop-up next to it with every other detail and the Edit / Delete buttons.
 *
 * The admin sees every cheque and edits / deletes directly. An agent sees only the cheques they
 * received; their edits and deletes become requests for the admin.
 */

use App\Livewire\Concerns\InteractsWithUi;
use App\Models\Cheque;
use App\Models\ChequeChangeRequest;
use App\Models\ChequeTax;
use App\Models\Tax;
use App\Models\User;
use App\Services\ChequeApprovalService;
use App\Services\ChequeBillService;
use App\Services\ChequeService;
use App\Support\Money;
use App\Support\Options;

use function Livewire\Volt\{computed, on, state, uses, usesPagination};

uses([InteractsWithUi::class]);
usesPagination(theme: 'bootstrap');

state(['companyId' => null, 'departmentId' => null])->locked();

state([
    'search' => '',
    'filterCompany' => null,
    'filterDepartment' => null,
    'filterReceiver' => null,
    'from' => '',
    'to' => '',
    'perPage' => 15,
    'sortField' => 'date',
    'sortDir' => 'desc',
]);

$updated = function ($property) {
    if (in_array($property, ['search', 'filterCompany', 'filterDepartment', 'filterReceiver', 'from', 'to', 'perPage'], true)) {
        $this->resetPage('chequesPage');
    }
};

$sortBy = function (string $field) {
    abort_unless(in_array($field, ['cheque_number', 'amount', 'date', 'cheque_date'], true), 400);
    $this->sortDir = $this->sortField === $field && $this->sortDir === 'asc' ? 'desc' : 'asc';
    $this->sortField = $field;
};

// Filtered query (clone before use — computed values are cached per request).
$isAdmin = computed(fn () => (bool) auth()->user()?->isAdmin());

$baseQuery = computed(fn () => Cheque::query()
    ->visibleTo(auth()->user())
    ->when($this->isAdmin && $this->filterReceiver, fn ($q) => $q->where('created_by', $this->filterReceiver))
    ->when($this->companyId ?? $this->filterCompany, fn ($q, $id) => $q->where('company_id', $id))
    ->when($this->departmentId ?? $this->filterDepartment, fn ($q, $id) => $q->where('department_id', $id))
    ->when($this->from, fn ($q) => $q->whereDate('date', '>=', $this->from))
    ->when($this->to, fn ($q) => $q->whereDate('date', '<=', $this->to))
    ->when($this->search, function ($q) {
        $s = '%'.trim($this->search).'%';
        $q->where(fn ($q) => $q->where('cheque_number', 'like', $s)
            ->orWhere('issuing_branch', 'like', $s)
            ->orWhere('deposit_reference', 'like', $s)
            ->orWhereHas('company', fn ($c) => $c->where('name', 'like', $s))
            ->orWhereHas('department', fn ($d) => $d->where('name', 'like', $s)));
    }));

$cheques = computed(fn () => (clone $this->baseQuery)
    ->with(['company', 'department', 'depositAccount', 'receiver', 'pendingRequest', 'latestRequest', 'chequeTaxes'])
    ->orderBy($this->sortField, $this->sortDir)->orderByDesc('id')
    ->paginate($this->perPage, pageName: 'chequesPage'));

$summary = computed(function () {
    $month = Cheque::query()->visibleTo(auth()->user())
        ->when($this->companyId, fn ($q, $id) => $q->where('company_id', $id))
        ->when($this->departmentId, fn ($q, $id) => $q->where('department_id', $id))
        ->whereBetween('date', [now()->startOfMonth()->toDateString(), now()->toDateString()]);

    return [
        'monthAmount' => Money::of((clone $month)->sum('amount')),
        'monthCount' => (clone $month)->count(),
        'filteredTotal' => Money::of((clone $this->baseQuery)->sum('amount')),
        'filteredCount' => (clone $this->baseQuery)->count(),
        'filteredCharges' => Money::of((clone $this->baseQuery)->sum('bank_charges')),
    ];
});

// The tax columns, and the taxes "+ Tax" can still add (from the Taxes list).
$taxColumns = computed(fn () => Tax::chequeColumns()->orderBy('name')->get());
$taxChoices = computed(fn () => Tax::active()->where('on_cheques', false)->orderBy('name')->get());

// Totals of the bill columns over the whole filtered list (every page).
$billTotals = computed(function () {
    $ids = (clone $this->baseQuery)->select('cheques.id');
    $rate = Money::of((clone $this->baseQuery)->sum('rate_amount'));
    $gst = Money::of((clone $this->baseQuery)->sum('gst'));
    $amount = Money::of((clone $this->baseQuery)->sum('amount'));
    $taxes = ChequeTax::query()->whereIn('cheque_id', $ids)->groupBy('tax_id')
        ->selectRaw('tax_id, SUM(amount) as total')->pluck('total', 'tax_id')->map(fn ($v) => Money::of($v));
    $total = Money::add($rate, $gst);

    return [
        'rate' => $rate,
        'gst' => $gst,
        'total' => $total,
        'taxes' => $taxes->all(),
        'amount' => $amount,
        'balance' => Money::add(Money::sub($amount, $total), ...$taxes->values()->all()),
    ];
});

// A rate amount / GST cell typed in the table. Returns whether it saved (the cell shows a tick or flashes red).
$setFigure = function (int $id, string $field, ?string $value = null): bool {
    $cheque = Cheque::visibleTo(auth()->user())->findOrFail($id);
    if ($this->attempt(fn () => app(ChequeBillService::class)->setFigure($cheque, $field, $value, auth()->user())) === false) {
        return false;
    }
    unset($this->cheques, $this->billTotals);

    return true;
};

// A tax cell typed in the table (empty clears it). Returns whether it saved.
$setTax = function (int $id, int $taxId, ?string $value = null): bool {
    $cheque = Cheque::visibleTo(auth()->user())->findOrFail($id);
    $tax = Tax::findOrFail($taxId);
    if ($this->attempt(fn () => app(ChequeBillService::class)->setTax($cheque, $tax, $value, auth()->user())) === false) {
        return false;
    }
    unset($this->cheques, $this->billTotals);

    return true;
};

// "+ Tax": a tax from the Taxes list becomes a column (admin or agent; shared by everyone).
$addTaxColumn = function (int $taxId) {
    $tax = Tax::findOrFail($taxId);
    if ($this->attempt(fn () => app(ChequeBillService::class)->addColumn($tax)) !== false) {
        unset($this->taxColumns, $this->taxChoices);
        $this->toast('success', "{$tax->name} added as a column.");
    }
};

// ×: take a tax column off (only while no cheque has an amount in it).
$removeTaxColumn = function (int $taxId) {
    $tax = Tax::findOrFail($taxId);
    if ($this->attempt(fn () => app(ChequeBillService::class)->removeColumn($tax)) !== false) {
        unset($this->taxColumns, $this->taxChoices);
        $this->toast('success', "{$tax->name} column removed.");
    }
};

$companyOptions = computed(fn () => Options::companies());
$departmentOptions = computed(fn () => Options::departments());
$receiverOptions = computed(fn () => User::query()->whereIn('role', ['admin', 'agent'])->orderBy('role')->orderBy('name')->get()
    ->map(fn ($u) => ['value' => $u->id, 'label' => $u->name, 'hint' => $u->role->label()])->all());

on(['transaction-updated' => function () {
    unset($this->baseQuery, $this->cheques, $this->summary);
}]);

$delete = function (int $id) {
    abort_unless($this->isAdmin, 403);
    $cheque = Cheque::findOrFail($id);
    if ($this->attempt(fn () => app(ChequeService::class)->delete($cheque)) !== false) {
        $this->toast('success', "Cheque #{$cheque->cheque_number} deleted and removed from {$cheque->depositAccount?->shortLabel()}.");
        $this->broadcastChange();
    }
};

// Agent: ask the admin to delete one of their cheques.
$requestDelete = function (int $id, ?string $reason = null) {
    $cheque = Cheque::visibleTo(auth()->user())->findOrFail($id);
    if ($this->attempt(fn () => app(ChequeApprovalService::class)->requestDelete($cheque, auth()->user(), $reason)) !== false) {
        $this->toast('success', "Delete of cheque #{$cheque->cheque_number} sent to the admin for approval.");
        unset($this->cheques);
        $this->dispatch('approval-updated');
    }
};

// Agent: withdraw their pending request.
$withdrawRequest = function (int $requestId) {
    $request = ChequeChangeRequest::findOrFail($requestId);
    if ($this->attempt(fn () => app(ChequeApprovalService::class)->cancel($request, auth()->user())) !== false) {
        $this->toast('success', 'Request withdrawn.');
        unset($this->cheques);
        $this->dispatch('approval-updated');
    }
};

on(['approval-updated' => function () {
    unset($this->cheques);
}]);

$clearFilters = function () {
    $this->fill(['search' => '', 'filterCompany' => null, 'filterDepartment' => null, 'filterReceiver' => null, 'from' => '', 'to' => '']);
    $this->resetPage('chequesPage');
};

?>

<div x-data="{
        open: null, top: 0, left: 0, arrow: 24, place: 'below',
        // Typed cells: cell key => 'saving' | 'ok' | 'err'; busy = saves running per cheque; anyBusy = all of them.
        cell: {}, busy: {}, anyBusy: 0,
        async save(key, id, el, call) {
            this.cell[key] = 'saving';
            this.busy[id] = (this.busy[id] || 0) + 1;
            this.anyBusy++;
            let ok = false;
            try { ok = (await call()) === true; } catch (e) { ok = false; }
            this.busy[id]--;
            this.anyBusy--;
            if (! ok) el.value = el.defaultValue;
            const state = this.cell[key] = ok ? 'ok' : 'err';
            setTimeout(() => { if (this.cell[key] === state) delete this.cell[key]; }, ok ? 1500 : 1200);
        },
        cellClass(key) {
            return { 'ams-saving': this.cell[key] === 'saving', 'ams-saved': this.cell[key] === 'ok', 'ams-failed': this.cell[key] === 'err' };
        },
        // Open the pop-up under the clicked row (above it when there is no room), pointing at the click.
        show(id, row, e) {
            if (this.open === id) { this.open = null; return; }
            this.open = id;
            this.$nextTick(() => {
                const pop = this.$root.querySelector(`[wire\\:key='pop-${id}']`);
                const r = row.getBoundingClientRect();
                const w = pop.offsetWidth, h = pop.offsetHeight;
                const x = Math.min(Math.max(e.clientX, r.left + 16), r.right - 16);
                this.left = Math.min(Math.max(x - w / 2, 8), innerWidth - w - 8);
                this.arrow = Math.min(Math.max(x - this.left, 18), w - 18);
                this.place = r.bottom + h + 12 > innerHeight && r.top - h - 12 > 0 ? 'above' : 'below';
                this.top = this.place === 'below' ? r.bottom + 10 : r.top - h - 10;
            });
        },
    }" x-on:keydown.escape.window="open = null" x-on:scroll.window="open = null" x-on:resize.window="open = null">
    <div class="row g-3 mb-4">
        <div class="col-sm-6 col-xl-4">
            <x-stat-card label="Deposited this month" :value="money($this->summary['monthAmount'])" icon="ri-checkbox-circle-line" color="success" :hint="$this->summary['monthCount'].' cheque(s) · '.now()->format('F Y')" />
        </div>
        <div class="col-sm-6 col-xl-4">
            <x-stat-card label="Total of filtered list" :value="money($this->summary['filteredTotal'])" icon="ri-filter-3-line" color="info" :hint="$this->summary['filteredCount'].' cheque(s)'" />
        </div>
        <div class="col-sm-6 col-xl-4">
            <x-stat-card label="Bank charges (filtered)" :value="money($this->summary['filteredCharges'])" icon="ri-bank-line" color="warning" hint="Deducted by banks on deposit" />
        </div>
    </div>

    <div class="card">
        <div class="card-header d-flex flex-wrap gap-2 align-items-center">
            <div class="flex-grow-1" style="min-width:220px">
                <div class="input-group input-group-sm">
                    <span class="input-group-text bg-transparent"><i class="ri-search-line text-muted"></i></span>
                    <input type="search" class="form-control" placeholder="Search cheque #, bank, slip, company, department…" aria-label="Search cheques" wire:model.live.debounce.350ms="search">
                </div>
            </div>
            @unless ($companyId)
                <div style="min-width:190px">
                    <x-searchable-select wire:model.live="filterCompany" :options="$this->companyOptions" placeholder="All companies" size="sm" />
                </div>
            @endunless
            @unless ($departmentId)
                <div style="min-width:190px">
                    <x-searchable-select wire:model.live="filterDepartment" :options="$this->departmentOptions" placeholder="All departments" size="sm" />
                </div>
            @endunless
            @if ($this->isAdmin)
                <div style="min-width:170px">
                    <x-searchable-select wire:model.live="filterReceiver" :options="$this->receiverOptions" placeholder="Received by anyone" size="sm" />
                </div>
            @endif
            <input type="date" class="form-control form-control-sm w-auto" wire:model.live="from" title="Deposited from" aria-label="Deposited from">
            <input type="date" class="form-control form-control-sm w-auto" wire:model.live="to" title="Deposited to" aria-label="Deposited to">
            <button type="button" class="btn btn-sm btn-light" wire:click="clearFilters" title="Reset filters"><i class="ri-refresh-line"></i></button>
        </div>

        <div class="card-body p-0">
            <div class="table-responsive" wire:loading.class="ams-loading" wire:target="search,filterCompany,filterDepartment,filterReceiver,from,to,sortBy,gotoPage,nextPage,previousPage,perPage">
                {{-- The cheque's bill: rate, GST, total and one column per tax, typed in place. Click a row for everything else. --}}
                <table class="table table-sm table-hover align-middle mb-0 ams-table ams-compact ams-bill">
                    <thead class="table-light">
                        <tr>
                            <x-sort-th field="date" :sort="$sortField" :dir="$sortDir">Date</x-sort-th>
                            @unless ($departmentId)<th>Department</th>@endunless
                            @unless ($companyId)<th>Company</th>@endunless
                            <x-sort-th field="cheque_number" :sort="$sortField" :dir="$sortDir">Cheque #</x-sort-th>
                            <th class="money">Rate amount</th>
                            <th class="money">GST</th>
                            <th class="money">Total</th>
                            @foreach ($this->taxColumns as $tax)
                                <th class="money ams-tax-head" wire:key="tax-head-{{ $tax->id }}">
                                    {{ $tax->name }}
                                    <button type="button" class="ams-tax-remove" title="Remove the {{ $tax->name }} column" aria-label="Remove the {{ $tax->name }} column" data-no-busy
                                        x-on:click="amsConfirm(@js('Remove the '.$tax->name.' column? It can only be removed while no cheque has an amount in it.'), 'Remove').then(ok => ok && $wire.removeTaxColumn({{ $tax->id }}))"><i class="ri-close-line"></i></button>
                                </th>
                            @endforeach
                            <th class="money">Cheque amount</th>
                            <th class="money" title="Cheque amount − Total + all the taxes">Balance</th>
                            <th class="text-end" style="width:1%">
                                {{-- "+ Tax": pick a tax from the Taxes list to show as a column. --}}
                                <div class="dropdown">
                                    <button type="button" class="btn btn-sm btn-light-primary py-0 px-2 text-nowrap" data-bs-toggle="dropdown" data-bs-popper-config='{"strategy":"fixed"}' aria-expanded="false" title="Add a tax column" data-no-busy><i class="ri-add-line"></i> Tax</button>
                                    <ul class="dropdown-menu dropdown-menu-end shadow fs-13" style="max-height:300px; overflow-y:auto">
                                        @forelse ($this->taxChoices as $choice)
                                            <li wire:key="tax-choice-{{ $choice->id }}"><button type="button" class="dropdown-item" wire:click="addTaxColumn({{ $choice->id }})">{{ $choice->name }}</button></li>
                                        @empty
                                            <li class="px-3 py-2 text-muted text-wrap" style="width:220px">Every tax in the Taxes list is already a column.
                                                @if ($this->isAdmin)<a href="{{ route('taxes.index') }}">Add a tax name</a> first.@else Ask the admin to add a tax name.@endif
                                            </li>
                                        @endforelse
                                    </ul>
                                </div>
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($this->cheques as $c)
                            @php($taxOf = $c->chequeTaxes->keyBy('tax_id'))
                            @php($pending = $c->pendingRequest)
                            <tr wire:key="cheque-{{ $c->id }}" class="ams-bill-row" :class="open === {{ $c->id }} && 'table-active'"
                                x-on:click="if (! $event.target.closest('input, button, a')) show({{ $c->id }}, $el, $event)">
                                <td>{{ $c->date->format('d M Y') }}</td>
                                @unless ($departmentId)
                                    <td class="ams-cut" title="{{ $c->department->name }}">{{ $c->department->name }}</td>
                                @endunless
                                @unless ($companyId)
                                    <td class="ams-cut" title="{{ $c->company->name }}">{{ $c->company->name }}</td>
                                @endunless
                                <td>
                                    <span class="fw-semibold">#{{ $c->cheque_number }}</span>
                                    @if ($pending)<i class="ri-time-line text-warning ms-1" title="{{ ucfirst($pending->action) }} waiting for the admin"></i>@endif
                                </td>
                                <td class="ams-cell" wire:key="ratecell-{{ $c->id }}" :class="cellClass('r{{ $c->id }}')"><input type="text" inputmode="decimal" class="ams-cell-input" value="{{ $c->rate_amount === null ? '' : number_format((float) $c->rate_amount, 2) }}" aria-label="Rate amount of cheque {{ $c->cheque_number }}" wire:key="rate-{{ $c->id }}-{{ $c->rate_amount }}"
                                    x-on:change="save('r{{ $c->id }}', {{ $c->id }}, $el, () => $wire.setFigure({{ $c->id }}, 'rate_amount', $el.value))" x-on:focus="$el.select()" x-on:keydown.enter="$el.blur()" x-on:keydown.escape="$el.value = $el.defaultValue; $el.blur()"></td>
                                <td class="ams-cell" wire:key="gstcell-{{ $c->id }}" :class="cellClass('g{{ $c->id }}')"><input type="text" inputmode="decimal" class="ams-cell-input" value="{{ $c->gst === null ? '' : number_format((float) $c->gst, 2) }}" aria-label="GST of cheque {{ $c->cheque_number }}" wire:key="gst-{{ $c->id }}-{{ $c->gst }}"
                                    x-on:change="save('g{{ $c->id }}', {{ $c->id }}, $el, () => $wire.setFigure({{ $c->id }}, 'gst', $el.value))" x-on:focus="$el.select()" x-on:keydown.enter="$el.blur()" x-on:keydown.escape="$el.value = $el.defaultValue; $el.blur()"></td>
                                <td class="money fw-semibold" :class="{ 'ams-updating': busy[{{ $c->id }}] }">{{ ($t = $c->billTotal()) === null ? '' : number_format((float) $t, 2) }}</td>
                                @foreach ($this->taxColumns as $tax)
                                    @php($tv = $taxOf[$tax->id]->amount ?? null)
                                    <td class="ams-cell" wire:key="tax-{{ $c->id }}-{{ $tax->id }}" :class="cellClass('t{{ $c->id }}-{{ $tax->id }}')"><input type="text" inputmode="decimal" class="ams-cell-input" value="{{ $tv === null ? '' : number_format((float) $tv, 2) }}" aria-label="{{ $tax->name }} of cheque {{ $c->cheque_number }}" wire:key="taxin-{{ $c->id }}-{{ $tax->id }}-{{ $tv }}"
                                        x-on:change="save('t{{ $c->id }}-{{ $tax->id }}', {{ $c->id }}, $el, () => $wire.setTax({{ $c->id }}, {{ $tax->id }}, $el.value))" x-on:focus="$el.select()" x-on:keydown.enter="$el.blur()" x-on:keydown.escape="$el.value = $el.defaultValue; $el.blur()"></td>
                                @endforeach
                                <td class="money">{{ number_format((float) $c->amount, 2) }}</td>
                                @php($bal = $c->billBalance())
                                <td @class(['money fw-semibold', 'text-danger' => Money::isNegative($bal), 'text-success' => Money::isPositive($bal)]) :class="{ 'ams-updating': busy[{{ $c->id }}] }">{{ number_format((float) $bal, 2) }}</td>
                                <td class="text-end text-muted"><i class="ri-more-2-fill" title="Details"></i></td>
                            </tr>
                        @empty
                            <x-empty-row :colspan="8 + ($departmentId ? 0 : 1) + ($companyId ? 0 : 1) + $this->taxColumns->count()" icon="ri-bank-card-line" message="No cheques match these filters." />
                        @endforelse
                    </tbody>
                    @if ($this->cheques->total())
                        <tfoot class="table-light fw-semibold" :class="{ 'ams-updating': anyBusy }">
                            <tr>
                                <td colspan="{{ 2 + ($departmentId ? 0 : 1) + ($companyId ? 0 : 1) }}">Total ({{ $this->cheques->total() }} {{ str('cheque')->plural($this->cheques->total()) }})</td>
                                <td class="money">{{ number_format((float) $this->billTotals['rate'], 2) }}</td>
                                <td class="money">{{ number_format((float) $this->billTotals['gst'], 2) }}</td>
                                <td class="money">{{ number_format((float) $this->billTotals['total'], 2) }}</td>
                                @foreach ($this->taxColumns as $tax)
                                    <td class="money">{{ number_format((float) ($this->billTotals['taxes'][$tax->id] ?? 0), 2) }}</td>
                                @endforeach
                                <td class="money">{{ number_format((float) $this->billTotals['amount'], 2) }}</td>
                                @php($bal = $this->billTotals['balance'])
                                <td @class(['money', 'text-danger' => Money::isNegative($bal), 'text-success' => Money::isPositive($bal)])>{{ number_format((float) $bal, 2) }}</td>
                                <td></td>
                            </tr>
                        </tfoot>
                    @endif
                </table>
            </div>

            {{-- The pop-up pointing at the clicked row: every other detail of the cheque and its buttons. --}}
            @foreach ($this->cheques as $c)
                @php($pending = $c->pendingRequest)
                @php($latest = $c->latestRequest)
                <div class="card shadow-lg ams-popover" x-cloak x-show="open === {{ $c->id }}" x-transition.opacity.duration.100ms wire:key="pop-{{ $c->id }}"
                    :class="place" :style="{ top: top + 'px', left: left + 'px', '--arrow': arrow + 'px' }" x-on:click.outside="if (! $event.target.closest('.ams-bill-row')) open = null"
                    role="dialog" aria-label="Cheque {{ $c->cheque_number }} details">
                    <div class="card-header d-flex align-items-center gap-2 py-2">
                        <div class="me-auto">
                            <div class="fw-semibold">Cheque #{{ $c->cheque_number }}</div>
                            <div class="fs-12 text-muted">{{ $c->department->name }}</div>
                        </div>
                        <div class="fw-bold fs-16">{{ money($c->amount) }}</div>
                        <button type="button" class="btn-close ms-2" aria-label="Close" x-on:click="open = null"></button>
                    </div>
                    <div class="card-body py-2 fs-13">
                        <dl class="row mb-0 ams-popover-list">
                            <dt class="col-5">Company</dt>
                            <dd class="col-7">@if ($this->isAdmin)<a href="{{ route('companies.show', $c->company_id) }}">{{ $c->company->name }}</a>@else{{ $c->company->name }}@endif</dd>
                            <dt class="col-5">Department</dt>
                            <dd class="col-7">@if ($this->isAdmin)<a href="{{ route('departments.show', $c->department_id) }}">{{ $c->department->name }}</a>@else{{ $c->department->name }}@endif</dd>
                            <dt class="col-5">Deposited into</dt>
                            <dd class="col-7">{{ $c->depositAccount?->shortLabel() ?? '—' }}</dd>
                            <dt class="col-5">Deposited on</dt>
                            <dd class="col-7">{{ $c->date->format('d M Y') }}</dd>
                            <dt class="col-5">Cheque date</dt>
                            <dd class="col-7">{{ $c->cheque_date->format('d M Y') }} <span class="text-muted">(valid to {{ \App\Models\Cheque::expiryFor($c->cheque_date)->format('d M Y') }})</span></dd>
                            @if ($c->issuing_branch || $c->issuing_bank)
                                <dt class="col-5">Issuing branch</dt>
                                <dd class="col-7">{{ $c->issuing_branch ?: $c->issuing_bank }}</dd>
                            @endif
                            <dt class="col-5">Deposit slip</dt>
                            <dd class="col-7">{{ $c->deposit_reference ?: '—' }}</dd>
                            <dt class="col-5">Cheque amount</dt>
                            <dd class="col-7 fw-semibold">{{ money($c->amount) }}</dd>
                            <dt class="col-5">Bank charges</dt>
                            <dd class="col-7">{{ money($c->bank_charges) }}</dd>
                            <dt class="col-5">Net into bank</dt>
                            <dd class="col-7">{{ money($c->netDeposit()) }}</dd>
                            @if ($this->isAdmin)
                                <dt class="col-5">Received by</dt>
                                <dd class="col-7">{{ $c->receiver?->name ?? '—' }}</dd>
                            @endif
                            @if ($c->notes)
                                <dt class="col-5">Notes</dt>
                                <dd class="col-7">{{ $c->notes }}</dd>
                            @endif
                        </dl>
                        @if ($pending)
                            <div class="alert alert-warning py-1 px-2 mt-2 mb-0 fs-12">{{ ucfirst($pending->action) }} pending{{ $this->isAdmin ? ' (asked by an agent)' : '' }}: waiting for the admin.
                                @if ($this->isAdmin)<a href="{{ route('approvals.index') }}">Open approvals</a>@endif
                            </div>
                        @elseif (! $this->isAdmin && $latest?->status === ChequeChangeRequest::REJECTED)
                            <div class="alert alert-danger py-1 px-2 mt-2 mb-0 fs-12">{{ ucfirst($latest->action) }} rejected: {{ $latest->decision_note ?: 'no reason given' }}</div>
                        @endif
                    </div>
                    <div class="card-footer d-flex flex-wrap gap-2 py-2">
                        @if ($c->scan_path)
                            <a class="btn btn-sm btn-light" href="{{ route('files.show', ['cheque', $c->id]) }}" target="_blank"><i class="ri-image-line me-1"></i>Picture</a>
                        @endif
                        <span class="me-auto"></span>
                        @if ($this->isAdmin)
                            <button type="button" class="btn btn-sm btn-light" x-on:click="open = null; $dispatch('cheque-edit', { id: {{ $c->id }} })"><i class="ri-edit-line me-1"></i>Edit</button>
                            <button type="button" class="btn btn-sm btn-light-danger"
                                x-on:click="amsConfirm(@js('Delete cheque #'.$c->cheque_number.'? It will be removed from the bank and the department ledger.'), 'Delete').then(ok => ok && (open = null, $wire.delete({{ $c->id }})))"><i class="ri-delete-bin-line me-1"></i>Delete</button>
                        @elseif ($pending)
                            <button type="button" class="btn btn-sm btn-light"
                                x-on:click="amsConfirm('Withdraw your request for this cheque?', 'Withdraw').then(ok => ok && $wire.withdrawRequest({{ $pending->id }}))"><i class="ri-arrow-go-back-line me-1"></i>Withdraw request</button>
                        @else
                            <button type="button" class="btn btn-sm btn-light" x-on:click="open = null; $dispatch('cheque-edit', { id: {{ $c->id }} })"><i class="ri-edit-line me-1"></i>Ask to edit</button>
                            <button type="button" class="btn btn-sm btn-light-danger"
                                x-on:click="amsConfirm(@js('Ask the admin to delete cheque #'.$c->cheque_number.'? It stays until the admin approves.'), 'Send request').then(ok => ok && $wire.requestDelete({{ $c->id }}))"><i class="ri-delete-bin-line me-1"></i>Ask to delete</button>
                        @endif
                    </div>
                </div>
            @endforeach
        </div>
        <div class="card-footer d-flex flex-wrap align-items-center gap-3">
            <div class="text-muted fs-13 me-auto">
                Showing {{ $this->cheques->firstItem() ?? 0 }}–{{ $this->cheques->lastItem() ?? 0 }} of {{ $this->cheques->total() }}
            </div>
            <select class="form-select form-select-sm w-auto" wire:model.live="perPage" aria-label="Rows per page">
                @foreach ([15, 30, 50, 100] as $n)
                    <option value="{{ $n }}">{{ $n }} / page</option>
                @endforeach
            </select>
            {{ $this->cheques->onEachSide(1)->links() }}
        </div>
    </div>
</div>
