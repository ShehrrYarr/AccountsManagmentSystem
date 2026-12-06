<?php

/**
 * A Transfer Forms page: one kind of transfer entered as a batch (admin only).
 *     <livewire:transfers.batch mode="own" />   own | intercompany | advance | return
 * Prefilled from ?company= (the company sending / receiving), ?account= (the account on the white
 * card) and ?agent= (that agent's cash in hand on the blue card).
 *
 * The white card (date and where the money comes from; on a return, the company and the account
 * that receives it) stays filled; the light-blue card (the other side, amount, reference, notes)
 * clears after each "Add to table". "Add to table" tries the whole table in the books and rolls it
 * back, so "not enough money" and "more than the agent owes" show at once. "Save all" saves the
 * table together, all-or-nothing, and stays here. The unsaved form and table are kept in the
 * browser (KeepsDraft) and come back after a reload.
 */

use App\Exceptions\BusinessRuleException;
use App\Livewire\Concerns\InteractsWithUi;
use App\Livewire\Concerns\KeepsDraft;
use App\Models\Account;
use App\Models\Company;
use App\Services\Balances;
use App\Services\TransferService;
use App\Support\Money;
use App\Support\Options;
use App\Support\TransferRules;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

use function Livewire\Volt\{computed, mount, on, state, uses};

uses([InteractsWithUi::class, KeepsDraft::class]);

state(['mode' => 'own'])->locked();

state([
    'date' => '',
    'from_company_id' => null,
    'from_account_id' => null,
    'to_company_id' => null,
    'to_account_id' => null,
    'amount' => '',
    'reference' => '',
    'notes' => '',

    'rows' => [],
    'editingRow' => null,
    'rowErrors' => [],
    'heldBatch' => null,
]);

mount(function (string $mode, $company = null, $account = null, $agent = null) {
    abort_unless(auth()->user()?->isAdmin(), 403);
    abort_unless(in_array($mode, TransferRules::MODES, true), 404);
    $this->mode = $mode;
    $this->date = now()->toDateString();

    $id = fn ($v) => ctype_digit((string) $v) ? (int) $v : null;
    if ($mode !== 'own' && ($company = $id($company)) && Company::whereKey($company)->exists()) {
        $this->from_company_id = $company;
    }
    if ($account = $id($account)) {
        $field = $mode === 'return' ? 'to_account_id' : 'from_account_id';
        $options = $mode === 'return' ? $this->toAccounts : $this->fromAccounts;
        if (collect($options)->contains('value', $account)) {
            $this->{$field} = $account;
        }
    }
    if (in_array($mode, ['advance', 'return'], true) && ($agent = $id($agent))) {
        $cash = Account::where('agent_id', $agent)->where('is_active', true)->cash()->value('id');
        $this->{$mode === 'advance' ? 'to_account_id' : 'from_account_id'} = $cash;
    }
    $this->pickSingle();
    $this->forgetOptions();
    $this->newDraftToken();
});

// ── Lists ──────────────────────────────────────────────────────────────────────────────

$companyOptions = computed(fn () => Options::companies($this->from_company_id));
$toCompanyOptions = computed(fn () => array_values(array_filter(Options::companies($this->to_company_id), fn ($c) => $c['value'] != $this->from_company_id)));

// Where the money leaves from: any business account (Cash & Bank), the company's banks (Between
// Companies), the company's banks or the admin's cash (Advance), an agent's account (Return).
$fromAccounts = computed(fn () => match ($this->mode) {
    'own' => Options::accounts(null, null, $this->from_account_id),
    'intercompany' => $this->from_company_id ? Options::accounts((int) $this->from_company_id, 'bank', $this->from_account_id) : [],
    'advance' => $this->from_company_id ? Options::accounts((int) $this->from_company_id, null, $this->from_account_id) : [],
    'return' => Options::agentAccounts(null, $this->from_account_id),
});

// Where it goes: Cash & Bank keeps to one company (and the admin's cash, which belongs to none).
$toAccounts = computed(function () {
    $options = match ($this->mode) {
        'own' => Options::accounts(($from = Account::find($this->from_account_id))?->company_id, null, $this->to_account_id),
        'intercompany' => $this->to_company_id ? Options::accounts((int) $this->to_company_id, 'bank', $this->to_account_id) : [],
        'advance' => Options::agentAccounts(null, $this->to_account_id),
        'return' => $this->from_company_id ? Options::accounts((int) $this->from_company_id, null, $this->to_account_id) : [],
    };

    return array_values(array_filter($options, fn ($o) => $o['value'] != $this->from_account_id));
});

$forgetOptions = function () {
    unset($this->companyOptions, $this->toCompanyOptions, $this->fromAccounts, $this->toAccounts, $this->sourceLeft, $this->agentOwes, $this->owed);
};

/** An account that is the only one on offer is picked; a picked one no longer on offer is dropped. */
$pickSingle = function () {
    $this->forgetOptions();
    foreach (['from_account_id' => $this->fromAccounts, 'to_account_id' => $this->toAccounts] as $field => $options) {
        $agentSide = ($this->mode === 'advance' && $field === 'to_account_id') || ($this->mode === 'return' && $field === 'from_account_id');
        if ($this->{$field} && ! collect($options)->contains('value', $this->{$field})) {
            $this->{$field} = null;
        }
        if (! $this->{$field} && ! $agentSide && count($options) === 1) {
            $this->{$field} = $options[0]['value'];
        }
    }
    $this->forgetOptions();
};

$updatedFromCompanyId = function () {
    if ($this->mode === 'return') {
        $this->to_account_id = null;
    } else {
        $this->from_account_id = null;
    }
    if ($this->mode === 'intercompany' && $this->to_company_id == $this->from_company_id) {
        $this->fill(['to_company_id' => null, 'to_account_id' => null]);
    }
    $this->pickSingle();
};

$updatedToCompanyId = function () {
    $this->to_account_id = null;
    $this->pickSingle();
};

$updatedFromAccountId = fn () => $this->pickSingle();
$updatedToAccountId = fn () => $this->forgetOptions();

// ── Hints ──────────────────────────────────────────────────────────────────────────────

/** Other table rows (not the one being edited), with their accounts loaded. */
$otherRows = function () {
    $rows = collect($this->rows)->except([$this->editingRow ?? -1]);
    $accounts = Account::withTrashed()->whereIn('id', $rows->pluck('from_account_id')->merge($rows->pluck('to_account_id'))->filter()->unique())->get()->keyBy('id');

    return $rows->map(fn ($r) => $r + ['from' => $accounts[$r['from_account_id']] ?? null, 'to' => $accounts[$r['to_account_id']] ?? null]);
};

// The account on the white card: its balance now and after the table.
$sourceLeft = computed(function () {
    $id = $this->mode === 'return' ? $this->to_account_id : $this->from_account_id;
    $account = $id ? Account::find($id) : null;
    if (! $account) {
        return null;
    }
    $after = $account->current_balance;
    foreach ($this->otherRows() as $r) {
        if ((int) $r['from_account_id'] === $account->id) {
            $after = Money::sub($after, $r['amount']);
        }
        if ((int) $r['to_account_id'] === $account->id) {
            $after = Money::add($after, $r['amount']);
        }
    }

    return ['now' => $account->current_balance, 'after' => $after, 'changed' => Money::cmp($after, $account->current_balance) !== 0];
});

// Advance / return: what the agent owes this company now, and after the table.
$agentOwes = computed(function () {
    $id = $this->mode === 'advance' ? $this->to_account_id : ($this->mode === 'return' ? $this->from_account_id : null);
    $account = $id ? Account::with('agent')->find($id) : null;
    if (! $account?->agent_id || ! $this->from_company_id) {
        return null;
    }
    $company = (int) $this->from_company_id;
    $now = Balances::agentOwed($account->agent_id, $company);
    $after = $now;
    foreach ($this->otherRows() as $r) {
        if ((int) $r['from_company_id'] !== $company) {
            continue;
        }
        if ((int) $r['to']?->agent_id === $account->agent_id) {
            $after = Money::add($after, $r['amount']);
        } elseif ((int) $r['from']?->agent_id === $account->agent_id) {
            $after = Money::sub($after, $r['amount']);
        }
    }

    return ['now' => $now, 'after' => $after, 'changed' => Money::cmp($after, $now) !== 0, 'agent' => $account->agent?->name, 'company' => Company::find($company)?->name];
});

// Between companies: what the receiving company owes the sending one (positive), now and after the table.
$owed = computed(function () {
    if ($this->mode !== 'intercompany' || ! $this->from_company_id || ! $this->to_company_id || $this->from_company_id == $this->to_company_id) {
        return null;
    }
    [$a, $b] = [(int) $this->from_company_id, (int) $this->to_company_id];
    $now = Balances::owedBetween($a, $b);
    $after = $now;
    foreach ($this->otherRows() as $r) {
        if ((int) $r['from_company_id'] === $a && (int) $r['to_company_id'] === $b) {
            $after = Money::add($after, $r['amount']);
        } elseif ((int) $r['from_company_id'] === $b && (int) $r['to_company_id'] === $a) {
            $after = Money::sub($after, $r['amount']);
        }
    }

    return ['now' => $now, 'after' => $after, 'changed' => Money::cmp($after, $now) !== 0, 'from' => Company::find($a)?->name, 'to' => Company::find($b)?->name];
});

// Names for the batch table.
$lookups = computed(function () {
    $rows = collect($this->rows);

    return [
        'companies' => Company::withTrashed()->whereIn('id', $rows->pluck('from_company_id')->merge($rows->pluck('to_company_id'))->filter())->pluck('name', 'id'),
        'accounts' => Account::withTrashed()->with(['company', 'agent'])->whereIn('id', $rows->pluck('from_account_id')->merge($rows->pluck('to_account_id'))->filter())->get()
            ->mapWithKeys(fn ($a) => [$a->id => $a->label()]),
    ];
});

$total = computed(fn () => Money::add('0', ...array_column($this->rows, 'amount')));

on(['transaction-updated' => function () {
    $this->forgetOptions();
}]);

// ── Rows ───────────────────────────────────────────────────────────────────────────────

/** A form or table row as the service takes it. */
$serviceData = fn (array $values) => [
    'date' => $values['date'],
    'from_company_id' => $this->mode === 'own' ? null : $values['from_company_id'],
    'to_company_id' => $this->mode === 'intercompany' ? $values['to_company_id'] : null,
    'from_account_id' => $values['from_account_id'],
    'to_account_id' => $values['to_account_id'],
    'amount' => $values['amount'],
    'reference' => filled($values['reference'] ?? null) ? trim($values['reference']) : null,
    'notes' => filled($values['notes'] ?? null) ? trim($values['notes']) : null,
];

$formValues = fn () => $this->only(TransferRules::FIELDS);

$addRow = function () {
    $this->validate(TransferRules::rules($this->mode), TransferRules::messages($this->mode), TransferRules::attributes());
    $values = $this->formValues();
    if ($problem = TransferRules::problem($this->mode, $values)) {
        $this->addError(...$problem);

        return;
    }

    $row = array_merge($values, [
        'from_company_id' => $this->mode === 'own' ? null : (int) $values['from_company_id'],
        'to_company_id' => $this->mode === 'intercompany' ? (int) $values['to_company_id'] : null,
        'from_account_id' => (int) $values['from_account_id'],
        'to_account_id' => (int) $values['to_account_id'],
        'amount' => Money::of($values['amount']),
        'reference' => trim((string) $values['reference']),
        'notes' => trim((string) $values['notes']),
    ]);

    // Try the table with this row in the books (then roll back): enough money, not more than owed.
    $trial = $this->rows;
    $at = $this->editingRow ?? count($trial);
    $trial[$at] = $row;
    ksort($trial);
    try {
        app(TransferService::class)->checkMany(array_map(fn ($r) => $this->serviceData($r), array_values($trial)));
    } catch (BusinessRuleException $e) {
        $field = (string) $e->field;
        if (Str::startsWith($field, 'rows.') && (int) Str::between($field, 'rows.', '.') !== $at) {
            $this->addError('amount', 'Row '.((int) Str::between($field, 'rows.', '.') + 1).' would then fail: '.$e->getMessage());
        } else {
            $field = Str::startsWith($field, 'rows.') ? Str::afterLast($field, '.') : ($field ?: 'amount');
            $this->addError(in_array($field, TransferRules::FIELDS, true) ? $field : 'amount', $e->getMessage()
                .(count($trial) > 1 && ! Str::startsWith((string) $e->field, 'rows.') ? ' (counting the rows in the table)' : ''));
        }

        return;
    }

    if ($this->editingRow !== null) {
        $this->rows[$this->editingRow] = $row;
        unset($this->rowErrors[$this->editingRow]);
    } else {
        $this->rows[] = $row;
    }

    $this->finishEdit();
    unset($this->lookups, $this->total);
};

/** Clear only the item fields (the light-blue card). */
$clearItemFields = function () {
    $this->fill(array_fill_keys(TransferRules::itemFields($this->mode), null));
    $this->fill(['amount' => '', 'reference' => '', 'notes' => '', 'editingRow' => null]);
    $this->resetErrorBag();
    $this->pickSingle();
};

/** Leave row-edit mode: restore the white card held when the edit started, clear the blue card. */
$finishEdit = function () {
    if ($this->heldBatch !== null) {
        $this->fill($this->heldBatch);
        $this->heldBatch = null;
    }
    $this->clearItemFields();
};

$editRow = function (int $i) {
    if (! isset($this->rows[$i])) {
        return;
    }
    if ($this->editingRow === null) {
        $this->heldBatch = $this->only(TransferRules::batchFields($this->mode));
    }
    $this->fill(Arr::only($this->rows[$i], TransferRules::FIELDS));
    $this->editingRow = $i;
    $this->resetErrorBag();
    $this->forgetOptions();
};

$cancelEdit = fn () => $this->finishEdit();

$removeRow = function (int $i) {
    if (! isset($this->rows[$i])) {
        return;
    }
    if ($this->editingRow === $i) {
        $this->finishEdit();
    } elseif ($this->editingRow !== null && $this->editingRow > $i) {
        $this->editingRow--;
    }

    array_splice($this->rows, $i, 1);
    $errors = [];
    foreach ($this->rowErrors as $k => $msg) {
        if ($k != $i) {
            $errors[$k > $i ? $k - 1 : $k] = $msg;
        }
    }
    $this->rowErrors = $errors;
    $this->forgetOptions();
    unset($this->lookups, $this->total);
};

$saveAll = function () {
    if ($this->editingRow !== null) {
        $this->toast('error', 'Finish editing row '.($this->editingRow + 1).' first: Update row or Cancel.');

        return;
    }
    if ($this->rows === []) {
        $this->toast('error', 'Add at least one transfer to the table first.');

        return;
    }

    // Re-check every row as the form would; nothing is saved unless all of them pass.
    $this->rowErrors = [];
    foreach ($this->rows as $i => $row) {
        $v = Validator::make($row, TransferRules::rules($this->mode), TransferRules::messages($this->mode), TransferRules::attributes());
        if ($v->fails()) {
            $this->rowErrors[$i] = $v->errors()->first();
        } elseif ($problem = TransferRules::problem($this->mode, $row)) {
            $this->rowErrors[$i] = $problem[1];
        }
    }

    if ($this->rowErrors === []) {
        try {
            app(TransferService::class)->saveMany(array_map(fn ($r) => $this->serviceData($r), $this->rows));
        } catch (BusinessRuleException $e) {
            if (Str::startsWith((string) $e->field, 'rows.')) {
                $this->rowErrors[(int) Str::between($e->field, 'rows.', '.')] = $e->getMessage();
            } else {
                $this->toast('error', 'Nothing was saved. '.$e->getMessage());

                return;
            }
        }
    }

    if ($this->rowErrors !== []) {
        $first = array_key_first($this->rowErrors);
        $this->toast('error', 'Nothing was saved. Row '.($first + 1).': '.$this->rowErrors[$first]);

        return;
    }

    // Stay on the page for the next batch: empty table, white card kept.
    $count = count($this->rows);
    $total = $this->total;
    $this->markDraftSaved([]);
    $this->rows = [];
    $this->rowErrors = [];
    $this->clearItemFields();
    unset($this->lookups, $this->total);
    $this->toast('success', $count.' '.Str::plural('transfer', $count).' of '.money($total).' saved.');
    $this->broadcastChange();
};

// ── The browser's copy of the unsaved form and table ─────────────────────────────────────

/** Put back what the browser kept. Returns whether anything was restored. */
$restoreDraft = function (array $draft) {
    if ($this->draftWasSaved($draft['draftToken'] ?? null)) {
        return ['restored' => false]; // this batch was saved already
    }

    $clean = fn (array $d, array $fields) => Arr::only([
        'date' => $this->draftDate($d['date'] ?? null),
        'from_company_id' => $this->mode === 'own' ? null : $this->draftId($d['from_company_id'] ?? null),
        'to_company_id' => $this->mode === 'intercompany' ? $this->draftId($d['to_company_id'] ?? null) : null,
        'from_account_id' => $this->draftId($d['from_account_id'] ?? null),
        'to_account_id' => $this->draftId($d['to_account_id'] ?? null),
        'amount' => $this->draftAmount($d['amount'] ?? null),
        'reference' => $this->draftText($d['reference'] ?? ''),
        'notes' => $this->draftText($d['notes'] ?? '', 2000),
    ], $fields);

    $rows = [];
    foreach ($this->draftRows($draft['rows'] ?? null) as $r) {
        $row = $clean($r, TransferRules::FIELDS);
        if ($row['date'] === '' || $row['amount'] === '' || ! $row['from_account_id'] || ! $row['to_account_id']) {
            continue;
        }
        $rows[] = array_merge($row, ['amount' => Money::of($row['amount'])]);
    }

    $editing = is_int($draft['editingRow'] ?? null) && isset($rows[$draft['editingRow']]) ? $draft['editingRow'] : null;

    $this->fill($clean($draft, TransferRules::FIELDS) + [
        'rows' => $rows,
        'rowErrors' => [],
        'editingRow' => $editing,
        'heldBatch' => $editing !== null && is_array($draft['heldBatch'] ?? null) ? $clean($draft['heldBatch'], TransferRules::batchFields($this->mode)) : null,
    ]);
    if ($this->date === '') {
        $this->date = now()->toDateString();
    }
    if (is_string($draft['draftToken'] ?? null) && Str::isUuid($draft['draftToken'])) {
        $this->draftToken = $draft['draftToken'];
    }
    $this->resetErrorBag();
    $this->forgetOptions();
    unset($this->lookups, $this->total);

    return ['restored' => true];
};

/** "Discard": empty the table and the blue card; the white card stays. */
$discardDraft = function () {
    $this->rows = [];
    $this->rowErrors = [];
    $this->finishEdit();
    $this->newDraftToken();
    unset($this->lookups, $this->total);
};

?>

@php
    $req = '<span class="text-danger">*</span>';
    $label = 'form-label fw-semibold fs-13 mb-1';
    $agentPage = in_array($mode, ['advance', 'return'], true);
    $tint = match ($mode) { 'intercompany' => 'info', 'advance', 'return' => 'success', default => 'primary' };
    $fromLabel = match ($mode) { 'return' => 'Agent account', 'intercompany' => 'From bank', default => 'From account' };
    $toLabel = match ($mode) { 'advance' => 'Agent account', 'intercompany' => 'To bank', 'return' => 'Received into', default => 'To account' };
@endphp

<div x-data="amsDraft(@js(['key' => 'ams-draft:'.auth()->id().':transfer-'.$mode, 'fields' => [...TransferRules::FIELDS, 'rows', 'editingRow', 'heldBatch', 'draftToken'], 'itemFields' => ['amount', 'reference', 'notes']]))"
    x-on:draft-saved.window="clear()" x-on:beforeunload.window="if ($wire.rows.length) { $event.preventDefault(); $event.returnValue = ''; }">
    @include('layouts.partials.form-draft-notice')

    <p class="fs-13 text-muted mb-3">
        <i class="ri-information-line me-1"></i>
        {{ match ($mode) {
            'own' => 'Bank → admin cash in hand (the money leaves the company: "moved to cash"), cash in hand → a bank (it comes into that bank’s company), or one bank to another of the same company. The cash in hand belongs to no company.',
            'intercompany' => 'Money sent from one of your companies’ banks to another’s. The receiving company owes the sender until it is sent back.',
            'advance' => 'Money given to agents (into their bank account or cash in hand) for a company. Each agent owes it to that company until they return it or pay departments with it.',
            default => 'Money agents give back to a company bank or your cash in hand. It lowers what each agent owes that company.',
        } }}
    </p>

    <form wire:submit="addRow" id="transferBatchForm">
        @error('general') <div class="alert alert-danger py-2">{{ $message }}</div> @enderror

        {{-- White card: stays the same from one transfer to the next --}}
        <div class="card mb-3" id="transferBatchDetails">
            <div class="card-header d-flex flex-wrap align-items-center gap-2 py-2">
                <h5 class="card-title mb-0 me-auto d-flex align-items-center gap-2"><i class="ri-pushpin-line text-{{ $tint }}"></i>{{ $mode === 'return' ? 'Company & receiving account' : 'Date & where the money comes from' }}</h5>
                <span class="fs-12 text-muted">Stays the same for every transfer you add</span>
            </div>
            <div class="card-body">
                @if ($editingRow !== null)
                    <div class="alert alert-warning py-2 fs-13 mb-2"><i class="ri-edit-line me-1"></i>Editing row {{ $editingRow + 1 }}: both cards show that row. <strong>Update row</strong> or <strong>Cancel</strong> brings your details back.</div>
                @endif
                <div class="row g-2">
                    <div class="col-lg-3 col-sm-6">
                        <label class="{{ $label }}">Date {!! $req !!}</label>
                        <input type="date" class="form-control form-control-sm @error('date') is-invalid @enderror" wire:model="date" max="{{ now()->toDateString() }}">
                        @error('date') <div class="invalid-feedback">{{ $message }}</div> @enderror
                    </div>

                    @if ($mode !== 'own')
                        <div class="col-lg-4 col-sm-6">
                            <label class="{{ $label }}">{{ match ($mode) { 'advance' => 'For company', 'return' => 'Company the money goes back to', default => 'From company' } }} {!! $req !!}</label>
                            <x-searchable-select wire:model.live="from_company_id" :options="$this->companyOptions" placeholder="Select company" size="sm" :invalid="$errors->has('from_company_id')" />
                            @error('from_company_id') <div class="invalid-feedback d-block">{{ $message }}</div> @enderror
                        </div>
                    @endif

                    @php($sourceField = $mode === 'return' ? 'to_account_id' : 'from_account_id')
                    @php($sourceOptions = $mode === 'return' ? $this->toAccounts : $this->fromAccounts)
                    @php($sourceReady = $mode === 'own' || $from_company_id)
                    <div class="{{ $mode === 'own' ? 'col-lg-6' : 'col-lg-5' }} col-sm-12">
                        <label class="{{ $label }}">{{ $mode === 'return' ? 'Received into' : $fromLabel }} {!! $req !!}</label>
                        <x-searchable-select wire:model.live="{{ $sourceField }}" :options="$sourceOptions" size="sm"
                            :placeholder="! $sourceReady ? 'Select a company first' : (count($sourceOptions) ? ($mode === 'return' ? 'Bank or admin cash in hand' : 'Money leaves…') : 'No account to offer')"
                            :disabled="! $sourceReady" :invalid="$errors->has($sourceField)" />
                        @error($sourceField) <div class="invalid-feedback d-block">{{ $message }}</div> @enderror
                        @if ($s = $this->sourceLeft)
                            <div class="form-text fs-11 mt-0 ams-balance">
                                Balance {{ money($s['now']) }}@if ($s['changed']) · after the table <strong class="{{ Money::isNegative($s['after']) ? 'text-danger' : '' }}">{{ money($s['after']) }}</strong>@endif
                            </div>
                        @endif
                    </div>
                </div>
            </div>
        </div>

        {{-- Light-blue card: cleared after each "Add to table" --}}
        <div class="card mb-3 bg-{{ $tint }}-subtle border border-{{ $tint }}-subtle" id="transferItemDetails">
            <div class="card-header d-flex flex-wrap align-items-center gap-2 py-2 bg-transparent border-{{ $tint }}-subtle">
                <h5 class="card-title mb-0 me-auto d-flex align-items-center gap-2">
                    <i class="{{ match ($mode) { 'intercompany' => 'ri-building-2-line', 'advance' => 'ri-user-shared-line', 'return' => 'ri-user-received-line', default => 'ri-arrow-left-right-line' } }} text-{{ $tint }}"></i>
                    {{ match ($mode) { 'advance' => 'Agent & amount', 'return' => 'Agent & amount', 'intercompany' => 'Receiving company & amount', default => 'Where it goes & amount' } }}
                </h5>
                <span class="fs-12 text-muted">Cleared after each transfer is added</span>
            </div>
            <div class="card-body">
                <div class="row g-2">
                    @if ($mode === 'intercompany')
                        <div class="col-xl-3 col-sm-6">
                            <label class="{{ $label }}">To company {!! $req !!}</label>
                            <x-searchable-select wire:model.live="to_company_id" :options="$this->toCompanyOptions" placeholder="Select company" size="sm" :invalid="$errors->has('to_company_id')" :disabled="! $from_company_id" />
                            @error('to_company_id') <div class="invalid-feedback d-block">{{ $message }}</div> @enderror
                        </div>
                    @endif

                    @php($otherField = $mode === 'return' ? 'from_account_id' : 'to_account_id')
                    @php($otherOptions = $mode === 'return' ? $this->fromAccounts : $this->toAccounts)
                    @php($otherReady = match ($mode) { 'intercompany' => (bool) $to_company_id, 'own' => (bool) $from_account_id, default => true })
                    <div class="{{ $mode === 'intercompany' ? 'col-xl-3' : 'col-xl-4' }} col-sm-6">
                        <label class="{{ $label }}">{{ $mode === 'return' ? 'Agent account' : $toLabel }} {!! $req !!}</label>
                        <x-searchable-select wire:model.live="{{ $otherField }}" :options="$otherOptions" size="sm"
                            :placeholder="! $otherReady ? ($mode === 'own' ? 'Pick the from account first' : 'Select a company first') : ($agentPage ? 'Agent · account' : 'Money arrives…')"
                            :disabled="! $otherReady" :invalid="$errors->has($otherField)" />
                        @error($otherField) <div class="invalid-feedback d-block">{{ $message }}</div> @enderror
                    </div>

                    <div class="{{ $mode === 'intercompany' ? 'col-xl-2' : 'col-xl-3' }} col-sm-6">
                        <label class="{{ $label }}">Amount {!! $req !!}</label>
                        <div class="input-group input-group-sm has-validation">
                            <span class="input-group-text">Rs.</span>
                            <input type="number" step="0.01" min="0" class="form-control @error('amount') is-invalid @enderror" wire:model="amount" placeholder="0.00">
                            @error('amount') <div class="invalid-feedback">{{ $message }}</div> @enderror
                        </div>
                    </div>

                    <div class="{{ $mode === 'intercompany' ? 'col-xl-2' : 'col-xl-2' }} col-sm-6">
                        <label class="{{ $label }}">Reference</label>
                        <input type="text" class="form-control form-control-sm @error('reference') is-invalid @enderror" wire:model="reference" placeholder="ATM slip / IBFT ID">
                        @error('reference') <div class="invalid-feedback">{{ $message }}</div> @enderror
                    </div>

                    <div class="{{ $mode === 'intercompany' ? 'col-xl-2' : 'col-xl-3' }} col-sm-6">
                        <label class="{{ $label }}">Notes</label>
                        <input type="text" class="form-control form-control-sm @error('notes') is-invalid @enderror" wire:model="notes" placeholder="Optional">
                        @error('notes') <div class="invalid-feedback">{{ $message }}</div> @enderror
                    </div>

                    @if ($a = $this->agentOwes)
                        <div class="col-12">
                            <div class="alert alert-light border py-2 mb-0 fs-13 ams-balance">
                                <i class="ri-user-star-line me-1"></i>
                                @if (Money::isPositive($a['now']))
                                    {{ $a['agent'] }} owes {{ $a['company'] }} <strong>{{ money($a['now']) }}</strong> right now.
                                @else
                                    {{ $a['agent'] }} owes {{ $a['company'] }} nothing right now.
                                @endif
                                @if ($a['changed'])
                                    After the table: <strong>{{ money($a['after']) }}</strong>.
                                @endif
                            </div>
                        </div>
                    @endif

                    @if ($o = $this->owed)
                        <div class="col-12">
                            <div class="alert alert-light border py-2 mb-0 fs-13 ams-balance">
                                <i class="ri-scales-3-line me-1"></i>
                                @if (Money::isPositive($o['now']))
                                    {{ $o['to'] }} already owes {{ $o['from'] }} <strong>{{ money($o['now']) }}</strong>.
                                @elseif (Money::isNegative($o['now']))
                                    {{ $o['from'] }} owes {{ $o['to'] }} <strong>{{ money(Money::sub(0, $o['now'])) }}</strong> — this transfer pays it back.
                                @else
                                    Nothing is owed between {{ $o['from'] }} and {{ $o['to'] }} right now.
                                @endif
                                @if ($o['changed'])
                                    After the table {{ $o['to'] }} owes {{ $o['from'] }} <strong>{{ money($o['after']) }}</strong>.
                                @endif
                            </div>
                        </div>
                    @endif
                </div>

                <div class="d-flex justify-content-end gap-2 mt-3">
                    @if ($editingRow !== null)
                        <button type="button" class="btn btn-sm btn-light" wire:click="cancelEdit">Cancel</button>
                    @endif
                    <button type="submit" class="btn btn-sm btn-{{ $tint }} px-4" wire:loading.attr="disabled" wire:offline.attr="disabled" wire:target="addRow">
                        <span wire:loading.remove wire:target="addRow">
                            <i class="{{ $editingRow !== null ? 'ri-check-line' : 'ri-add-line' }} me-1"></i>{{ $editingRow !== null ? 'Update row '.($editingRow + 1) : 'Add to table' }}
                        </span>
                        <span wire:loading wire:target="addRow"><i class="ri-loader-4-line me-1"></i>Checking…</span>
                    </button>
                </div>
            </div>
        </div>
    </form>

    {{-- Transfers waiting to be saved --}}
    <div class="card" id="transferBatch">
        <div class="card-header d-flex align-items-center gap-2">
            <h5 class="card-title mb-0 me-auto">Transfers to save <span class="badge bg-{{ $tint }}-subtle text-{{ $tint }} ms-1">{{ count($rows) }}</span></h5>
        </div>
        <div class="table-responsive">
            <table class="table table-sm table-hover align-middle mb-0 fs-13">
                <thead class="table-light">
                    <tr>
                        <th>#</th><th>Date</th><th>From</th><th>To</th>
                        <th class="money text-end">Amount</th><th>Reference / notes</th><th></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($rows as $i => $row)
                        @php($error = $rowErrors[$i] ?? null)
                        <tr wire:key="trrow-{{ $i }}-{{ $row['amount'] }}" class="{{ $error ? 'table-danger' : ($editingRow === $i ? 'table-warning' : '') }}">
                            <td class="text-muted">{{ $i + 1 }}</td>
                            <td class="text-nowrap">{{ \Illuminate\Support\Carbon::parse($row['date'])->format('d M Y') }}</td>
                            <td>
                                {{ $this->lookups['accounts'][$row['from_account_id']] ?? '—' }}
                                @if ($mode === 'return' || $mode === 'advance')<div class="fs-11 text-muted">For {{ $this->lookups['companies'][$row['from_company_id']] ?? '' }}</div>@endif
                            </td>
                            <td>{{ $this->lookups['accounts'][$row['to_account_id']] ?? '—' }}</td>
                            <td class="money text-end text-nowrap fw-semibold">{{ money($row['amount']) }}</td>
                            <td class="text-truncate" style="max-width: 16rem" title="{{ trim($row['reference'].' '.$row['notes']) }}">
                                {{ collect([$row['reference'] ? 'Ref '.$row['reference'] : null, $row['notes'] ?: null])->filter()->implode(' · ') ?: '—' }}
                            </td>
                            <td class="text-end text-nowrap">
                                <button type="button" class="btn btn-sm btn-icon btn-light" wire:click="editRow({{ $i }})" title="Edit"><i class="ri-pencil-line"></i></button>
                                <button type="button" class="btn btn-sm btn-icon btn-light text-danger" wire:click="removeRow({{ $i }})" wire:confirm="Remove this transfer of {{ money($row['amount']) }} from the table?" title="Remove"><i class="ri-delete-bin-line"></i></button>
                            </td>
                        </tr>
                        @if ($error)
                            <tr class="table-danger" wire:key="trrow-error-{{ $i }}">
                                <td></td>
                                <td colspan="6" class="text-danger fs-12 pt-0"><i class="ri-error-warning-line me-1"></i>{{ $error }}</td>
                            </tr>
                        @endif
                    @empty
                        <tr>
                            <td colspan="7" class="text-center text-muted py-4">
                                <i class="ri-inbox-line fs-24 d-block mb-1 opacity-50"></i>
                                Fill in the blue card and click <strong>Add to table</strong>. Add as many as you need, then save them together.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
                @if ($rows)
                    <tfoot class="table-light fw-semibold">
                        <tr>
                            <td colspan="4" class="text-end">Total ({{ count($rows) }} {{ Str::plural('transfer', count($rows)) }})</td>
                            <td class="money text-end text-nowrap">{{ money($this->total) }}</td>
                            <td colspan="2"></td>
                        </tr>
                    </tfoot>
                @endif
            </table>
        </div>
        <div class="card-footer d-flex flex-wrap align-items-center justify-content-end gap-2">
            <a href="{{ route('transfers.index') }}" class="btn btn-light me-auto"
                @if ($rows) x-on:click="if (! confirm('Leave without saving the transfers in the table?')) $event.preventDefault()" @endif>Back to transfers</a>
            <button type="button" class="btn btn-{{ $tint }}" wire:click="saveAll" wire:loading.attr="disabled" wire:offline.attr="disabled" wire:target="saveAll,addRow" @disabled(! $rows)>
                <span wire:loading.remove wire:target="saveAll"><i class="ri-save-3-line me-1"></i>Save all</span>
                <span wire:loading wire:target="saveAll"><i class="ri-loader-4-line me-1"></i>Saving…</span>
            </button>
        </div>
    </div>
</div>
