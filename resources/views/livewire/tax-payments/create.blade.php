<?php

/**
 * Pay Tax: govt taxes paid for a department. Money leaves a company bank (an agent: one of their
 * own banks, for a company whose money they hold) and is charged to the department, so it shows
 * on the bank statement and the department's ledger.
 *
 * As a page (batch entry): <livewire:tax-payments.create :as-page="true" />  (route
 *     tax-payments.create). The white card (date, company, bank, department) stays filled; the
 *     light-blue card (tax, amount, invoice no., cheque, notes) clears after each "Add to table".
 *     "Save all" saves the table together, all-or-nothing. The unsaved form and table are kept in
 *     the browser (KeepsDraft).
 * As a modal (edit one saved entry; an agent's edit or delete becomes a request to the admin):
 *     $dispatch('tax-payment-edit', { id: 9 })
 *     $dispatch('tax-payment-delete', { id: 9 })
 */

use App\Exceptions\BusinessRuleException;
use App\Livewire\Concerns\InteractsWithUi;
use App\Livewire\Concerns\KeepsDraft;
use App\Models\Account;
use App\Models\Cheque;
use App\Models\Company;
use App\Models\Department;
use App\Models\Tax;
use App\Models\TaxPayment;
use App\Services\Balances;
use App\Services\TaxPaymentApprovalService;
use App\Services\TaxPaymentService;
use App\Support\Money;
use App\Support\Options;
use App\Support\TaxPaymentRules;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

use function Livewire\Volt\{computed, mount, on, rules, state, uses};

uses([InteractsWithUi::class, KeepsDraft::class]);

state(['recordId' => null, 'asPage' => false])->locked();

state([
    // Details (stay the same from one entry to the next on the page).
    'date' => '',
    'company_id' => null,
    'account_id' => null,
    'department_id' => null,
    // The tax (cleared after each "Add to table").
    'tax_id' => null,
    'amount' => '',
    'invoice_number' => '',
    'cheque_id' => null,
    'notes' => '',

    'addingTax' => false,
    'newTax' => '',
    'changeReason' => '',   // agent editing a saved entry: why (sent with the request)

    // Page (batch) mode.
    'rows' => [],
    'editingRow' => null,
    'rowErrors' => [],
    'heldBatch' => null,
]);

rules(fn () => TaxPaymentRules::rules())->messages(TaxPaymentRules::messages())->attributes(TaxPaymentRules::attributes());

$isAdmin = computed(fn () => (bool) auth()->user()?->isAdmin());

// Agents see what they hold of each company's money.
$companyOptions = computed(function () {
    $options = Options::companies($this->company_id);
    if ($this->isAdmin) {
        return $options;
    }
    $owed = Balances::agents(null, auth()->id())->pluck('owed', 'company_id');

    return array_map(fn ($o) => $o + ['hint' => 'you hold '.money($owed[$o['value']] ?? 0)], $options);
});
$departmentOptions = computed(fn () => Options::departments($this->department_id));
$accountOptions = computed(fn () => match (true) {
    ! $this->isAdmin => Options::agentAccounts(auth()->id(), $this->account_id, 'bank'),
    // The admin editing an agent's entry: that agent's banks.
    (bool) ($agentId = $this->account_id ? Account::withTrashed()->whereKey($this->account_id)->value('agent_id') : null) => Options::agentAccounts($agentId, $this->account_id, 'bank'),
    (bool) $this->company_id => Options::accounts((int) $this->company_id, 'bank', $this->account_id),
    default => [],
});
$taxOptions = computed(fn () => Tax::query()
    ->where(fn ($q) => $q->where('is_active', true)->when($this->tax_id, fn ($q) => $q->orWhere('id', $this->tax_id)))
    ->orderBy('name')->get()
    ->map(fn (Tax $t) => ['value' => $t->id, 'label' => $t->name.($t->is_active ? '' : ' (turned off)')])->all());
// The department's govt cheques from this company (newest first), to say which one the tax was for.
$chequeOptions = computed(function () {
    if (! $this->department_id || ! $this->company_id) {
        return [];
    }

    return Cheque::visibleTo(auth()->user())
        ->where('department_id', $this->department_id)->where('company_id', $this->company_id)
        ->orderByDesc('date')->orderByDesc('id')->limit(200)->get()
        ->map(fn (Cheque $c) => ['value' => $c->id, 'label' => '#'.$c->cheque_number.' · '.money($c->amount), 'hint' => $c->date->format('d M Y')])->all();
});

// Agent: what they hold of the chosen company's money before this entry (and the table's).
$agentHolds = computed(function () {
    if ($this->isAdmin || ! $this->company_id) {
        return null;
    }
    $holds = Balances::agentOwed(auth()->id(), (int) $this->company_id);
    if ($this->recordId && ($old = TaxPayment::find($this->recordId)) && $old->company_id == $this->company_id) {
        $holds = Money::add($holds, $old->amount);
    }
    foreach ($this->rows as $i => $row) {
        if ($i !== $this->editingRow && $row['company_id'] == $this->company_id) {
            $holds = Money::sub($holds, $row['amount']);
        }
    }

    return $holds;
});

// Names for the batch table.
$lookups = computed(function () {
    $rows = collect($this->rows);

    return [
        'companies' => Company::withTrashed()->whereIn('id', $rows->pluck('company_id')->filter())->pluck('name', 'id'),
        'accounts' => Account::withTrashed()->whereIn('id', $rows->pluck('account_id')->filter())->get()->mapWithKeys(fn ($a) => [$a->id => $a->shortLabel()]),
        'departments' => Department::whereIn('id', $rows->pluck('department_id'))->pluck('name', 'id'),
        'taxes' => Tax::whereIn('id', $rows->pluck('tax_id')->filter())->pluck('name', 'id'),
        'cheques' => Cheque::withTrashed()->whereIn('id', $rows->pluck('cheque_id')->filter())->pluck('cheque_number', 'id'),
    ];
});

$total = computed(fn () => Money::add('0', ...array_column($this->rows, 'amount')));

/** Pick the only (page: the first) bank on offer when the chosen one isn't in the list. */
$pickAccount = function () {
    unset($this->accountOptions);
    $options = $this->accountOptions;
    if (! collect($options)->contains('value', $this->account_id)) {
        $this->account_id = ($this->asPage || count($options) === 1) ? ($options[0]['value'] ?? null) : null;
    }
};

/** Drop the chosen cheque when it no longer belongs to the department and company. */
$checkCheque = function () {
    unset($this->chequeOptions);
    if ($this->cheque_id && ! collect($this->chequeOptions)->contains('value', (int) $this->cheque_id)) {
        $this->cheque_id = null;
    }
};

$updatedCompanyId = function () {
    // A company bank follows the company; an agent's bank (theirs, or the admin editing theirs) does not.
    if ($this->isAdmin && ! Account::find($this->account_id)?->isAgentAccount()) {
        $this->account_id = null;
        $this->pickAccount();
    }
    $this->checkCheque();
    unset($this->agentHolds);
};

$updatedDepartmentId = function () {
    $this->checkCheque();
};

$resetForm = function () {
    $this->fill([
        'date' => now()->toDateString(), 'company_id' => null, 'account_id' => null, 'department_id' => null,
        'tax_id' => null, 'amount' => '', 'invoice_number' => '', 'cheque_id' => null, 'notes' => '',
        'addingTax' => false, 'newTax' => '', 'changeReason' => '', 'editingRow' => null, 'heldBatch' => null,
    ]);
    $this->recordId = null;
    $this->resetErrorBag();
    unset($this->accountOptions, $this->chequeOptions, $this->agentHolds);
};

// The page opens with today's date and the first department; an agent also on their first company.
mount(function (bool $asPage = false) {
    abort_if(auth()->user()?->isDepartment(), 403);
    $this->asPage = $asPage;
    if ($this->asPage) {
        $this->resetForm();
        $this->department_id = $this->departmentOptions[0]['value'] ?? null;
        if (! $this->isAdmin) {
            $this->company_id = $this->companyOptions[0]['value'] ?? null;
        }
        $this->pickAccount();
        $this->newDraftToken();
    }
});

on(['tax-payment-edit' => function (int $id) {
    if ($this->asPage) {
        return;
    }
    // An agent may only open their own entry, and only when no change is already waiting.
    $p = TaxPayment::visibleTo(auth()->user())->findOrFail($id);
    if (! $this->isAdmin && $p->pendingRequest()->exists()) {
        $this->toast('error', 'A change to this tax payment is already waiting for the admin.');

        return;
    }
    $this->resetForm();
    $this->recordId = $p->id;
    $this->fill([
        'date' => $p->date->toDateString(), 'company_id' => $p->company_id, 'account_id' => $p->account_id,
        'department_id' => $p->department_id, 'tax_id' => $p->tax_id, 'amount' => $p->amount,
        'invoice_number' => $p->invoice_number, 'cheque_id' => $p->cheque_id, 'notes' => $p->notes ?? '',
    ]);
    unset($this->accountOptions, $this->chequeOptions, $this->taxOptions);
    $this->showModal('taxPaymentModal');
}]);

// The admin deletes; an agent asks the admin to.
on(['tax-payment-delete' => function (int $id) {
    if ($this->asPage) {
        return;
    }
    $p = TaxPayment::visibleTo(auth()->user())->findOrFail($id);
    if ($this->isAdmin) {
        if ($this->attempt(fn () => app(TaxPaymentService::class)->delete($p)) === false) {
            return;
        }
        $this->toast('success', 'Tax payment deleted: '.money($p->amount).', invoice #'.$p->invoice_number.'.');
        $this->broadcastChange();
    } elseif ($this->attempt(fn () => app(TaxPaymentApprovalService::class)->requestDelete($p, auth()->user())) !== false) {
        $this->toast('success', 'Delete request sent to the admin for approval.');
        $this->dispatch('approval-updated');
        $this->broadcastChange();
    }
}]);

// Only the admin adds tax names; the new one is chosen.
$addTax = function () {
    abort_unless($this->isAdmin, 403);
    $this->validate(['newTax' => ['required', 'string', 'max:255', 'unique:taxes,name']], [], ['newTax' => 'tax name']);
    $tax = Tax::create(['name' => trim($this->newTax), 'is_active' => true]);
    $this->fill(['tax_id' => $tax->id, 'newTax' => '', 'addingTax' => false]);
    unset($this->taxOptions);
};

$formValues = fn () => $this->only([...TaxPaymentRules::BATCH_FIELDS, ...TaxPaymentRules::ITEM_FIELDS]);

/** A form or table row as the service takes it. */
$serviceData = fn (array $v) => [
    'date' => $v['date'],
    'company_id' => (int) $v['company_id'],
    'account_id' => (int) $v['account_id'],
    'department_id' => (int) $v['department_id'],
    'tax_id' => (int) $v['tax_id'],
    'amount' => $v['amount'],
    'invoice_number' => trim((string) $v['invoice_number']),
    'cheque_id' => filled($v['cheque_id'] ?? null) ? (int) $v['cheque_id'] : null,
    'notes' => filled($v['notes'] ?? null) ? trim($v['notes']) : null,
];

// ── Modal: save one edited entry ──────────────────────────────────────────────────────

$save = function () {
    abort_unless($this->recordId, 404);
    $this->validate();
    $data = $this->serviceData($this->formValues());
    $payment = TaxPayment::visibleTo(auth()->user())->findOrFail($this->recordId);

    // An agent's edit waits for the admin.
    if (! $this->isAdmin) {
        $sent = $this->attempt(fn () => app(TaxPaymentApprovalService::class)->requestEdit($payment, $data, auth()->user(), trim($this->changeReason) ?: null));
        if ($sent === false) {
            return;
        }
        $this->toast('success', 'Change to the tax payment sent to the admin for approval.');
        $this->dispatch('approval-updated');
    } else {
        $ok = $this->attempt(fn () => app(TaxPaymentService::class)->save($payment, $data, auth()->user()));
        if ($ok === false) {
            return;
        }
        $this->toast('success', 'Updated: '.$payment->describe().' — '.money($payment->amount));
        $this->broadcastChange();
    }
    $this->hideModal('taxPaymentModal');
    $this->resetForm();
};

// ── Page: build a table of entries, then save them together ─────────────────────────────

$addRow = function () {
    $this->validate();
    $values = $this->formValues();

    $invoice = mb_strtolower(trim((string) $values['invoice_number']));
    foreach ($this->rows as $i => $row) {
        if ($i !== $this->editingRow && mb_strtolower($row['invoice_number']) === $invoice) {
            $this->addError('invoice_number', 'Invoice #'.trim($values['invoice_number']).' is already in row '.($i + 1).'.');

            return;
        }
    }

    $checked = $this->attempt(fn () => app(TaxPaymentService::class)->check($this->serviceData($values), null, auth()->user()));
    if ($checked === false) {
        return;
    }

    $row = array_merge($values, [
        'company_id' => (int) $checked->company_id,
        'account_id' => (int) $checked->account_id,
        'department_id' => (int) $checked->department_id,
        'tax_id' => (int) $checked->tax_id,
        'amount' => Money::of($checked->amount),
        'invoice_number' => $checked->invoice_number,
        'cheque_id' => $checked->cheque_id ? (int) $checked->cheque_id : null,
        'notes' => (string) $checked->notes,
    ]);

    if ($this->editingRow !== null) {
        $this->rows[$this->editingRow] = $row;
        unset($this->rowErrors[$this->editingRow]);
    } else {
        $this->rows[] = $row;
    }

    $this->finishEdit();
    unset($this->lookups, $this->total, $this->agentHolds);
};

/** Clear only the tax fields (the light-blue card). */
$clearItemFields = function () {
    $this->fill(['tax_id' => null, 'amount' => '', 'invoice_number' => '', 'cheque_id' => null, 'notes' => '', 'addingTax' => false, 'newTax' => '', 'editingRow' => null]);
    $this->resetErrorBag();
};

/** Leave row-edit mode: restore the details held when the edit started, clear the tax fields. */
$finishEdit = function () {
    if ($this->heldBatch !== null) {
        $this->fill($this->heldBatch);
        $this->heldBatch = null;
        unset($this->accountOptions, $this->chequeOptions);
    }
    $this->clearItemFields();
};

$editRow = function (int $i) {
    if (! isset($this->rows[$i])) {
        return;
    }
    if ($this->editingRow === null) {
        $this->heldBatch = $this->only(TaxPaymentRules::BATCH_FIELDS);
    }
    $this->clearItemFields();
    $this->fill(Arr::only($this->rows[$i], [...TaxPaymentRules::BATCH_FIELDS, ...TaxPaymentRules::ITEM_FIELDS]));
    $this->editingRow = $i;
    unset($this->accountOptions, $this->chequeOptions, $this->taxOptions, $this->agentHolds);
};

$cancelEdit = function () {
    $this->finishEdit();
    unset($this->agentHolds);
};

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
    unset($this->lookups, $this->total, $this->agentHolds);
};

$saveAll = function () {
    if ($this->editingRow !== null) {
        $this->toast('error', 'Finish editing row '.($this->editingRow + 1).' first: Update row or Cancel.');

        return;
    }
    if ($this->rows === []) {
        $this->toast('error', 'Add at least one tax to the table first.');

        return;
    }

    // Re-check every row as the form would; nothing is saved unless all of them pass.
    $this->rowErrors = [];
    foreach ($this->rows as $i => $row) {
        $v = Validator::make($row, TaxPaymentRules::rules(), TaxPaymentRules::messages(), TaxPaymentRules::attributes());
        if ($v->fails()) {
            $this->rowErrors[$i] = $v->errors()->first();
        }
    }

    if ($this->rowErrors === []) {
        try {
            app(TaxPaymentService::class)->saveMany(array_map(fn ($r) => $this->serviceData($r), $this->rows), auth()->user());
        } catch (BusinessRuleException $e) {
            if (Str::startsWith((string) $e->field, 'rows.')) {
                $this->rowErrors[(int) Str::after($e->field, 'rows.')] = $e->getMessage();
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

    // Stay on the page for the next batch: empty table, details kept.
    $count = count($this->rows);
    $total = $this->total;
    $this->markDraftSaved([]);
    $this->rows = [];
    $this->rowErrors = [];
    $this->clearItemFields();
    unset($this->lookups, $this->total, $this->agentHolds, $this->companyOptions, $this->accountOptions);
    $this->toast('success', $count.' tax '.Str::plural('payment', $count).' of '.money($total).' saved.');
    $this->broadcastChange();
};

// ── Page: the browser's copy of the unsaved form and table ─────────────────────────────

$restoreDraft = function (array $draft) {
    abort_unless($this->asPage, 404);
    if ($this->draftWasSaved($draft['draftToken'] ?? null)) {
        return ['restored' => false]; // this batch was saved already
    }

    $batch = fn (array $d) => [
        'date' => $this->draftDate($d['date'] ?? null),
        'company_id' => $this->draftId($d['company_id'] ?? null),
        'account_id' => $this->draftId($d['account_id'] ?? null),
        'department_id' => $this->draftId($d['department_id'] ?? null),
    ];
    $item = fn (array $d) => [
        'tax_id' => $this->draftId($d['tax_id'] ?? null),
        'amount' => $this->draftAmount($d['amount'] ?? null),
        'invoice_number' => $this->draftText($d['invoice_number'] ?? '', 100),
        'cheque_id' => $this->draftId($d['cheque_id'] ?? null),
        'notes' => $this->draftText($d['notes'] ?? '', 2000),
    ];

    $rows = [];
    foreach ($this->draftRows($draft['rows'] ?? null) as $r) {
        $row = $batch($r) + $item($r);
        if ($row['date'] === '' || $row['amount'] === '' || ! $row['department_id'] || ! $row['tax_id'] || $row['invoice_number'] === '') {
            continue;
        }
        $rows[] = array_merge($row, ['amount' => Money::of($row['amount'])]);
    }

    $editing = is_int($draft['editingRow'] ?? null) && isset($rows[$draft['editingRow']]) ? $draft['editingRow'] : null;

    $this->fill($batch($draft) + $item($draft) + [
        'rows' => $rows,
        'rowErrors' => [],
        'editingRow' => $editing,
        'heldBatch' => $editing !== null && is_array($draft['heldBatch'] ?? null) ? $batch($draft['heldBatch']) : null,
    ]);
    if ($this->date === '') {
        $this->date = now()->toDateString();
    }
    if (is_string($draft['draftToken'] ?? null) && Str::isUuid($draft['draftToken'])) {
        $this->draftToken = $draft['draftToken'];
    }
    $this->resetErrorBag();
    unset($this->accountOptions, $this->companyOptions, $this->departmentOptions, $this->chequeOptions, $this->taxOptions, $this->lookups, $this->total, $this->agentHolds);

    return ['restored' => true];
};

/** "Discard": empty the table and the tax fields; the details stay. */
$discardDraft = function () {
    abort_unless($this->asPage, 404);
    $this->rows = [];
    $this->rowErrors = [];
    $this->finishEdit();
    $this->newDraftToken();
    unset($this->lookups, $this->total, $this->agentHolds);
};

?>

@php
    // Page: details four a row (department on its own row), tax fields five a row; modal: two a row.
    $colBatch = $asPage ? 'col-lg-4 col-sm-6' : 'col-md-6';
    $colWide = $asPage ? 'col-12' : 'col-md-6';
    $colItem = $asPage ? 'col-xl col-lg-4 col-sm-6' : 'col-md-6';
    $label = $asPage ? 'form-label fw-semibold fs-13 mb-1' : 'form-label fs-12 mb-1';
    $req = '<span class="text-danger">*</span>';
    $isAgent = ! $this->isAdmin;
    $agentBank = $account_id && Account::withTrashed()->whereKey($account_id)->whereNotNull('agent_id')->exists();
@endphp

{{-- The fields are written once and placed into two cards (page) or one list (modal). --}}
@php(ob_start())
    {{-- 1. Date --}}
    <div class="{{ $colBatch }}">
        <label class="{{ $label }}">Date {!! $req !!}</label>
        <input type="date" class="form-control form-control-sm @error('date') is-invalid @enderror" wire:model="date" max="{{ now()->toDateString() }}">
        @error('date') <div class="invalid-feedback">{{ $message }}</div> @enderror
    </div>

    {{-- 2. Company --}}
    <div class="{{ $colBatch }}">
        <label class="{{ $label }}">{{ $isAgent || $agentBank ? 'For company' : 'Company' }} {!! $req !!}</label>
        <x-searchable-select wire:model.live="company_id" :options="$this->companyOptions" placeholder="Select company" size="sm" :invalid="$errors->has('company_id')" />
        @error('company_id') <div class="invalid-feedback d-block">{{ $message }}</div> @enderror
        @if ($this->agentHolds !== null)
            <div class="form-text fs-11 mt-0 ams-balance">
                @if (Money::isNegative($this->agentHolds))
                    The company owes you {{ money(Money::sub(0, $this->agentHolds)) }}
                @else
                    You hold {{ money($this->agentHolds) }} of its money
                @endif
                @if (is_numeric($amount) && $amount > 0)
                    → {{ Money::isNegative($h = Money::sub($this->agentHolds, $amount)) ? 'it owes you '.money(Money::sub(0, $h)) : money($h).' left' }}
                @endif
            </div>
        @endif
    </div>

    {{-- 3. Bank the tax was paid from --}}
    <div class="{{ $colBatch }}">
        <label class="{{ $label }}">{{ $isAgent ? 'Your bank' : ($agentBank ? "Agent's bank" : 'Bank') }} {!! $req !!}</label>
        <x-searchable-select wire:model.live="account_id" :options="$this->accountOptions" size="sm"
            :placeholder="$isAgent ? (count($this->accountOptions) ? 'Select your bank' : 'No bank account') : (! $company_id ? 'Select a company first' : (count($this->accountOptions) ? 'Select bank' : 'No bank account'))"
            :disabled="! $isAgent && ! $company_id && ! $agentBank" :invalid="$errors->has('account_id')" />
        @error('account_id') <div class="invalid-feedback d-block">{{ $message }}</div> @enderror
        @if ($isAgent && ! count($this->accountOptions))
            <div class="form-text fs-11 mt-0"><a href="{{ route('my-accounts') }}">Add your bank account</a> first.</div>
        @elseif (! $isAgent && $company_id && ! count($this->accountOptions))
            <div class="form-text fs-11 mt-0"><a href="{{ route('accounts.index') }}">Add a bank account</a> first.</div>
        @endif
    </div>

    {{-- 4. Department, on its own row --}}
    <div class="{{ $colWide }}">
        <label class="{{ $label }}">Department {!! $req !!}</label>
        <x-searchable-select wire:model.live="department_id" :options="$this->departmentOptions" placeholder="Select department" size="sm" :invalid="$errors->has('department_id')" />
        @error('department_id') <div class="invalid-feedback d-block">{{ $message }}</div> @enderror
    </div>
@php($batchFields = ob_get_clean())

@php(ob_start())
    {{-- 5. Tax --}}
    <div class="{{ $colItem }}">
        <label class="{{ $label }} d-flex justify-content-between">
            <span>Tax type {!! $req !!}</span>
            @if (! $isAgent)
                <a href="#" class="fs-11 fw-normal" wire:click.prevent="$toggle('addingTax')">{{ $addingTax ? 'Cancel' : '+ New tax' }}</a>
            @endif
        </label>
        @if ($addingTax)
            <div class="input-group input-group-sm has-validation">
                <input type="text" class="form-control @error('newTax') is-invalid @enderror" wire:model="newTax" placeholder="Tax name" wire:keydown.enter.prevent="addTax">
                <button type="button" class="btn btn-primary" wire:click="addTax">Add</button>
                @error('newTax') <div class="invalid-feedback">{{ $message }}</div> @enderror
            </div>
        @else
            <x-searchable-select wire:model="tax_id" :options="$this->taxOptions" placeholder="Select tax" size="sm" :invalid="$errors->has('tax_id')" />
            @error('tax_id') <div class="invalid-feedback d-block">{{ $message }}</div> @enderror
        @endif
    </div>

    {{-- 6. Amount --}}
    <div class="{{ $colItem }}">
        <label class="{{ $label }}">Amount {!! $req !!}</label>
        <div class="input-group input-group-sm has-validation">
            <span class="input-group-text">Rs.</span>
            <input type="number" step="0.01" min="0" class="form-control @error('amount') is-invalid @enderror" wire:model.blur="amount" placeholder="0.00">
            @error('amount') <div class="invalid-feedback">{{ $message }}</div> @enderror
        </div>
    </div>

    {{-- 7. Invoice number --}}
    <div class="{{ $colItem }}">
        <label class="{{ $label }}">Invoice number {!! $req !!}</label>
        <input type="text" class="form-control form-control-sm @error('invoice_number') is-invalid @enderror" wire:model="invoice_number" maxlength="100" placeholder="Tax invoice / challan no.">
        @error('invoice_number') <div class="invalid-feedback">{{ $message }}</div> @enderror
    </div>

    {{-- 8. Cheque (optional) --}}
    <div class="{{ $colItem }}">
        <label class="{{ $label }}">Govt cheque <span class="text-muted fw-normal fs-11">(optional)</span></label>
        <x-searchable-select wire:model="cheque_id" :options="$this->chequeOptions" size="sm"
            :placeholder="! $department_id || ! $company_id ? 'Choose the department first' : (count($this->chequeOptions) ? 'No cheque' : 'No cheques')"
            :disabled="! count($this->chequeOptions)" :invalid="$errors->has('cheque_id')" />
        @error('cheque_id') <div class="invalid-feedback d-block">{{ $message }}</div> @enderror
    </div>

    {{-- 9. Notes --}}
    <div class="{{ $asPage ? 'col-xl col-lg-8 col-sm-12' : 'col-md-6' }}">
        <label class="{{ $label }}">Notes</label>
        <input type="text" class="form-control form-control-sm @error('notes') is-invalid @enderror" wire:model="notes" placeholder="Optional">
        @error('notes') <div class="invalid-feedback">{{ $message }}</div> @enderror
    </div>
@php($itemFields = ob_get_clean())

<div @if ($asPage) x-data="amsDraft(@js(['key' => 'ams-draft:'.auth()->id().':pay-tax', 'fields' => ['date', 'company_id', 'account_id', 'department_id', 'tax_id', 'amount', 'invoice_number', 'cheque_id', 'notes', 'rows', 'editingRow', 'heldBatch', 'draftToken'], 'itemFields' => ['tax_id', 'amount', 'invoice_number', 'cheque_id', 'notes']]))" x-on:draft-saved.window="clear()" x-on:beforeunload.window="if ($wire.rows.length) { $event.preventDefault(); $event.returnValue = ''; }" @endif>
    @if ($asPage)
        @include('layouts.partials.form-draft-notice')
        <form wire:submit="addRow" id="taxPaymentFormPage">
            @error('general') <div class="alert alert-danger py-2">{{ $message }}</div> @enderror

            {{-- Details: stay the same from one tax to the next --}}
            <div class="card mb-3" id="taxPaymentBatchDetails">
                <div class="card-header d-flex flex-wrap align-items-center gap-2 py-2">
                    <h5 class="card-title mb-0 me-auto d-flex align-items-center gap-2"><i class="ri-pushpin-line text-primary"></i>Payment details</h5>
                    <span class="fs-12 text-muted">Stay the same for every tax you add</span>
                </div>
                <div class="card-body">
                    @if ($editingRow !== null)
                        <div class="alert alert-warning py-2 fs-13 mb-2"><i class="ri-edit-line me-1"></i>Editing row {{ $editingRow + 1 }}: both cards show that row. <strong>Update row</strong> or <strong>Cancel</strong> brings your payment details back.</div>
                    @endif
                    <div class="row g-2">{!! $batchFields !!}</div>
                </div>
            </div>

            {{-- The tax: cleared after each "Add to table" --}}
            <div class="card mb-3 bg-primary-subtle border border-primary-subtle" id="taxPaymentItemDetails">
                <div class="card-header d-flex flex-wrap align-items-center gap-2 py-2 bg-transparent border-primary-subtle">
                    <h5 class="card-title mb-0 me-auto d-flex align-items-center gap-2"><i class="ri-percent-line text-primary"></i>Tax</h5>
                    <span class="fs-12 text-muted">Cleared after each tax is added</span>
                </div>
                <div class="card-body">
                    <div class="row g-2">{!! $itemFields !!}</div>
                    <div class="d-flex justify-content-end gap-2 mt-3">
                        @if ($editingRow !== null)
                            <button type="button" class="btn btn-sm btn-light" wire:click="cancelEdit">Cancel</button>
                        @endif
                        <button type="submit" class="btn btn-sm btn-primary px-4" wire:loading.attr="disabled" wire:offline.attr="disabled" wire:target="addRow">
                            <span wire:loading.remove wire:target="addRow">
                                <i class="{{ $editingRow !== null ? 'ri-check-line' : 'ri-add-line' }} me-1"></i>{{ $editingRow !== null ? 'Update row '.($editingRow + 1) : 'Add to table' }}
                            </span>
                            <span wire:loading wire:target="addRow"><i class="ri-loader-4-line me-1"></i>Checking…</span>
                        </button>
                    </div>
                </div>
            </div>
        </form>

        {{-- Taxes waiting to be saved --}}
        <div class="card" id="taxPaymentBatch">
            <div class="card-header d-flex align-items-center gap-2">
                <h5 class="card-title mb-0 me-auto">Taxes to save <span class="badge bg-primary-subtle text-primary ms-1">{{ count($rows) }}</span></h5>
            </div>
            <div class="table-responsive">
                <table class="table table-sm table-hover align-middle mb-0 fs-13">
                    <thead class="table-light">
                        <tr>
                            <th>#</th><th>Date</th><th>Paid from</th><th>Department</th><th>Tax</th>
                            <th>Invoice no.</th><th class="money text-end">Amount</th><th>Cheque / notes</th><th></th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($rows as $i => $row)
                            @php($error = $rowErrors[$i] ?? null)
                            <tr wire:key="txrow-{{ $i }}-{{ $row['invoice_number'] }}" class="{{ $error ? 'table-danger' : ($editingRow === $i ? 'table-warning' : '') }}">
                                <td class="text-muted">{{ $i + 1 }}</td>
                                <td class="text-nowrap">{{ \Illuminate\Support\Carbon::parse($row['date'])->format('d M Y') }}</td>
                                <td class="text-nowrap">
                                    {{ $this->lookups['accounts'][$row['account_id']] ?? '—' }}
                                    <div class="fs-11 text-muted">{{ $this->lookups['companies'][$row['company_id']] ?? '' }}</div>
                                </td>
                                <td>{{ $this->lookups['departments'][$row['department_id']] ?? '—' }}</td>
                                <td>{{ $this->lookups['taxes'][$row['tax_id']] ?? '—' }}</td>
                                <td class="text-nowrap">{{ $row['invoice_number'] }}</td>
                                <td class="money text-end text-nowrap fw-semibold">{{ money($row['amount']) }}</td>
                                <td class="text-truncate" style="max-width: 16rem" title="{{ $row['notes'] }}">
                                    {{ collect([$row['cheque_id'] ? 'Cheque #'.($this->lookups['cheques'][$row['cheque_id']] ?? '?') : null, $row['notes'] ?: null])->filter()->implode(' · ') ?: '—' }}
                                </td>
                                <td class="text-end text-nowrap">
                                    <button type="button" class="btn btn-sm btn-icon btn-light" wire:click="editRow({{ $i }})" title="Edit"><i class="ri-pencil-line"></i></button>
                                    <button type="button" class="btn btn-sm btn-icon btn-light text-danger" wire:click="removeRow({{ $i }})" wire:confirm="Remove this tax of {{ money($row['amount']) }} from the table?" title="Remove"><i class="ri-delete-bin-line"></i></button>
                                </td>
                            </tr>
                            @if ($error)
                                <tr class="table-danger" wire:key="txrow-error-{{ $i }}">
                                    <td></td>
                                    <td colspan="8" class="text-danger fs-12 pt-0"><i class="ri-error-warning-line me-1"></i>{{ $error }}</td>
                                </tr>
                            @endif
                        @empty
                            <tr>
                                <td colspan="9" class="text-center text-muted py-4">
                                    <i class="ri-inbox-line fs-24 d-block mb-1 opacity-50"></i>
                                    Fill in the tax and click <strong>Add to table</strong>. Add as many as you need, then save them together.
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                    @if ($rows)
                        <tfoot class="table-light fw-semibold">
                            <tr>
                                <td colspan="6" class="text-end">Total ({{ count($rows) }} {{ Str::plural('tax', count($rows)) }})</td>
                                <td class="money text-end text-nowrap">{{ money($this->total) }}</td>
                                <td colspan="2"></td>
                            </tr>
                        </tfoot>
                    @endif
                </table>
            </div>
            <div class="card-footer d-flex flex-wrap align-items-center justify-content-end gap-2">
                <a href="{{ route('reports.tax-payments') }}" class="btn btn-light me-auto"
                    @if ($rows) x-on:click="if (! confirm('Leave without saving the taxes in the table?')) $event.preventDefault()" @endif>See tax payments</a>
                <button type="button" class="btn btn-primary" wire:click="saveAll" wire:loading.attr="disabled" wire:offline.attr="disabled" wire:target="saveAll,addRow" @disabled(! $rows)>
                    <span wire:loading.remove wire:target="saveAll"><i class="ri-save-3-line me-1"></i>Save all</span>
                    <span wire:loading wire:target="saveAll"><i class="ri-loader-4-line me-1"></i>Saving…</span>
                </button>
            </div>
        </div>
    @else
        <x-modal id="taxPaymentModal" title="Edit Tax Payment" icon="ri-percent-line" size="lg">
            <form wire:submit="save">
                <div class="modal-body">
                    @error('general') <div class="alert alert-danger py-2">{{ $message }}</div> @enderror
                    @if ($isAgent)
                        <div class="alert alert-info py-2 fs-13 mb-2"><i class="ri-shield-check-line me-1"></i>Your changes go to the admin for approval. The tax payment stays as it is until then.</div>
                    @endif

                    <div class="row g-2">{!! $batchFields !!}{!! $itemFields !!}</div>

                    @if ($isAgent)
                        <div class="mt-2">
                            <label class="form-label fs-12 mb-1">Why the change? <span class="text-muted">(optional, shown to the admin)</span></label>
                            <input type="text" class="form-control form-control-sm" wire:model="changeReason" maxlength="500" placeholder="e.g. Wrong amount entered">
                        </div>
                    @endif
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary" wire:loading.attr="disabled" wire:target="save">
                        <span wire:loading.remove wire:target="save"><i class="ri-save-3-line me-1"></i>{{ $isAgent ? 'Send for approval' : 'Save changes' }}</span>
                        <span wire:loading wire:target="save"><i class="ri-loader-4-line me-1"></i>Saving…</span>
                    </button>
                </div>
            </form>
        </x-modal>
    @endif
</div>
