<?php

/**
 * The "Taxes" popup of a govt cheque: the taxes paid to the govt on it, each a % of the cheque
 * (picking a tax fills its default %; the % and the amount can both be changed). They are taken
 * from the cheque: out of its bank and off the department's credit. Open with
 *     $dispatch('cheque-taxes', { id: 12 })
 * The admin can do this on any cheque, an agent on the cheques they received (no approval).
 */

use App\Livewire\Concerns\InteractsWithUi;
use App\Models\Cheque;
use App\Models\Tax;
use App\Services\ChequeService;
use App\Support\Money;

use function Livewire\Volt\{computed, on, state, uses};

uses([InteractsWithUi::class]);

state(['chequeId' => null])->locked();
state(['taxes' => [], 'addingTax' => false, 'newTax' => '', 'newRate' => '']);

$cheque = computed(fn () => $this->chequeId
    ? Cheque::visibleTo(auth()->user())->with(['department', 'company', 'depositAccount'])->find($this->chequeId)
    : null);

$isAdmin = computed(fn () => (bool) auth()->user()?->isAdmin());

/** Active taxes, plus any turned-off one already on this cheque. */
$taxOptions = computed(function () {
    $chosen = collect($this->taxes)->pluck('tax_id')->filter()->all();

    return Tax::query()->where(fn ($q) => $q->where('is_active', true)->orWhereIn('id', $chosen))->orderBy('name')->get()
        ->map(fn (Tax $t) => [
            'value' => $t->id,
            'label' => $t->name.($t->is_active ? '' : ' (turned off)'),
            'hint' => $t->rate !== null ? Cheque::rateLabel($t->rate) : null,
        ])->all();
});

on(['cheque-taxes' => function (int $id) {
    $cheque = Cheque::visibleTo(auth()->user())->with('taxes')->findOrFail($id);
    $this->resetErrorBag();
    $this->chequeId = $cheque->id;
    $this->taxes = $cheque->taxes->map(fn ($t) => [
        'tax_id' => $t->tax_id,
        'rate' => $t->rate !== null ? (string) (float) $t->rate : '',
        'amount' => $t->amount,
    ])->values()->all() ?: [['tax_id' => null, 'rate' => '', 'amount' => '']];
    $this->fill(['addingTax' => false, 'newTax' => '', 'newRate' => '']);
    unset($this->cheque, $this->taxOptions);
    $this->showModal('chequeTaxesModal');
}]);

// Keep % and amount in step: a tax brings its default %, a % gives the amount, an amount gives the %.
$updated = function (string $property) {
    if (! preg_match('/^taxes\.(\d+)\.(tax_id|rate|amount)$/', $property, $m) || ! isset($this->taxes[(int) $m[1]]) || ! $this->cheque) {
        return;
    }
    $i = (int) $m[1];
    $row = &$this->taxes[$i];
    $gross = $this->cheque->amount;

    if ($m[2] === 'tax_id') {
        $row['tax_id'] = is_numeric($row['tax_id']) ? (int) $row['tax_id'] : null;
        $rate = $row['tax_id'] ? Tax::find($row['tax_id'])?->rate : null;
        if ($rate !== null) {
            $row['rate'] = (string) (float) $rate;
            $row['amount'] = Money::percent($gross, $rate);
        }
        unset($this->taxOptions);
    } elseif ($m[2] === 'rate') {
        $row['amount'] = is_numeric($row['rate']) && (float) $row['rate'] > 0 ? Money::percent($gross, $row['rate']) : '';
    } elseif (is_numeric($row['amount']) && Money::isPositive($gross)) {
        $row['rate'] = (string) round((float) $row['amount'] * 100 / (float) $gross, 2);
    }
    $this->resetErrorBag("taxes.{$i}.{$m[2]}");
};

$addRow = function () {
    if (count($this->taxes) < 10) {
        $this->taxes[] = ['tax_id' => null, 'rate' => '', 'amount' => ''];
    }
};

$removeRow = function (int $i) {
    unset($this->taxes[$i]);
    $this->taxes = array_values($this->taxes);
    $this->resetErrorBag();
    unset($this->taxOptions);
};

// Only the admin adds tax names (with their default %); the new one goes into the first empty row.
$addTax = function () {
    abort_unless($this->isAdmin, 403);
    $this->validate([
        'newTax' => ['required', 'string', 'max:255', 'unique:taxes,name'],
        'newRate' => ['nullable', 'numeric', 'gt:0', 'lt:100'],
    ], [], ['newTax' => 'tax name', 'newRate' => 'default %']);
    $tax = Tax::create(['name' => trim($this->newTax), 'rate' => filled($this->newRate) ? $this->newRate : null, 'is_active' => true]);

    $empty = collect($this->taxes)->search(fn ($t) => empty($t['tax_id']));
    if ($empty === false) {
        $this->taxes[] = ['tax_id' => null, 'rate' => '', 'amount' => ''];
        $empty = count($this->taxes) - 1;
    }
    $this->taxes[$empty]['tax_id'] = $tax->id;
    $this->updated("taxes.{$empty}.tax_id");
    $this->fill(['newTax' => '', 'newRate' => '', 'addingTax' => false]);
};

$save = function () {
    $cheque = Cheque::visibleTo(auth()->user())->findOrFail($this->chequeId);
    $this->resetErrorBag();
    $saved = $this->attempt(fn () => app(ChequeService::class)->saveTaxes($cheque, $this->taxes), 'taxes');
    if ($saved === false) {
        return;
    }
    $this->toast('success', Money::isPositive($saved->taxTotal())
        ? "Taxes of ".money($saved->taxTotal())." taken from cheque #{$saved->cheque_number}. Received: ".money($saved->netReceived()).'.'
        : "Cheque #{$saved->cheque_number} has no taxes now.");
    $this->hideModal('chequeTaxesModal');
    $this->broadcastChange();
};

?>

<div>
    <x-modal id="chequeTaxesModal" :title="$this->cheque ? 'Taxes on cheque #'.$this->cheque->cheque_number : 'Taxes on cheque'" icon="ri-percent-line" size="lg">
        <form wire:submit="save">
            <div class="modal-body">
                @if ($c = $this->cheque)
                    @php($taxTotal = Money::add('0', ...array_map(fn ($t) => is_numeric($t['amount'] ?? null) ? $t['amount'] : 0, $taxes)))
                    <div class="rounded border bg-light-subtle p-2 mb-3 fs-13">
                        <div class="fw-semibold">{{ $c->department?->name }}</div>
                        <div class="text-muted">{{ $c->company?->name }} · deposited into {{ $c->depositAccount?->shortLabel() }} on {{ $c->date->format('d M Y') }}</div>
                    </div>

                    <div class="d-flex align-items-center gap-2 mb-1">
                        <span class="form-label fw-semibold mb-0">Taxes paid to the govt</span>
                        <span class="fs-11 text-muted">% of the cheque amount {{ money($c->amount) }}</span>
                        @if ($this->isAdmin)
                            <a href="#" class="fs-11 ms-auto" wire:click.prevent="$toggle('addingTax')">{{ $addingTax ? 'Cancel' : '+ New tax' }}</a>
                        @endif
                    </div>

                    @if ($addingTax)
                        <div class="row g-2 mb-2">
                            <div class="col-sm-7">
                                <input type="text" class="form-control form-control-sm @error('newTax') is-invalid @enderror" wire:model="newTax" placeholder="Tax name, e.g. Income tax" wire:keydown.enter.prevent="addTax">
                                @error('newTax') <div class="invalid-feedback">{{ $message }}</div> @enderror
                            </div>
                            <div class="col-6 col-sm-3">
                                <div class="input-group input-group-sm has-validation">
                                    <input type="number" step="0.01" min="0" class="form-control @error('newRate') is-invalid @enderror" wire:model="newRate" placeholder="Default" wire:keydown.enter.prevent="addTax">
                                    <span class="input-group-text">%</span>
                                    @error('newRate') <div class="invalid-feedback">{{ $message }}</div> @enderror
                                </div>
                            </div>
                            <div class="col-auto"><button type="button" class="btn btn-sm btn-primary" wire:click="addTax">Add</button></div>
                        </div>
                    @endif

                    @foreach ($taxes as $ti => $t)
                        <div class="row g-2 mb-1 align-items-start" wire:key="ctax-{{ $chequeId }}-{{ $ti }}">
                            <div class="col-12 col-sm-6">
                                <x-searchable-select wire:model.live="taxes.{{ $ti }}.tax_id" :options="$this->taxOptions" placeholder="Select tax" size="sm" :invalid="$errors->has('taxes.'.$ti.'.tax_id')" />
                                @error('taxes.'.$ti.'.tax_id') <div class="invalid-feedback d-block">{{ $message }}</div> @enderror
                            </div>
                            <div class="col-4 col-sm-2">
                                <div class="input-group input-group-sm has-validation">
                                    <input type="number" step="0.01" min="0" max="99.99" class="form-control @error('taxes.'.$ti.'.rate') is-invalid @enderror" wire:model.live.debounce.400ms="taxes.{{ $ti }}.rate" placeholder="%" aria-label="Tax %">
                                    <span class="input-group-text">%</span>
                                </div>
                                @error('taxes.'.$ti.'.rate') <div class="invalid-feedback d-block">{{ $message }}</div> @enderror
                            </div>
                            <div class="col-6 col-sm-3">
                                <div class="input-group input-group-sm has-validation">
                                    <span class="input-group-text">Rs.</span>
                                    <input type="number" step="0.01" min="0" class="form-control @error('taxes.'.$ti.'.amount') is-invalid @enderror" wire:model.live.debounce.400ms="taxes.{{ $ti }}.amount" placeholder="Amount" aria-label="Tax amount">
                                </div>
                                @error('taxes.'.$ti.'.amount') <div class="invalid-feedback d-block">{{ $message }}</div> @enderror
                            </div>
                            <div class="col-auto">
                                <button type="button" class="btn btn-sm btn-light text-danger" wire:click="removeRow({{ $ti }})" title="Remove this tax"><i class="ri-close-line"></i></button>
                            </div>
                        </div>
                    @endforeach
                    @error('taxes') <div class="text-danger fs-12">{{ $message }}</div> @enderror
                    @if (count($taxes) < 10)
                        <a href="#" class="fs-12" wire:click.prevent="addRow"><i class="ri-add-line"></i> Add tax</a>
                    @endif

                    <table class="table table-sm mb-0 mt-3 fs-13">
                        <tbody>
                            <tr><td class="text-muted">Cheque amount</td><td class="money">{{ money($c->amount) }}</td></tr>
                            @if (Money::isPositive($c->bank_charges))
                                <tr><td class="text-muted">Bank charges</td><td class="money text-danger">− {{ money($c->bank_charges) }}</td></tr>
                            @endif
                            <tr><td class="text-muted">Taxes</td><td class="money text-danger">− {{ money($taxTotal) }}</td></tr>
                            <tr class="fw-semibold"><td>Received</td><td class="money">{{ money(Money::sub($c->netDeposit(), $taxTotal)) }}</td></tr>
                        </tbody>
                    </table>
                    <div class="form-text fs-11">Taken out of {{ $c->depositAccount?->shortLabel() }} and shown in the department ledger under the cheque, on the deposit date.</div>
                @endif
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary" wire:loading.attr="disabled" wire:target="save"><i class="ri-save-3-line me-1"></i>Save taxes</button>
            </div>
        </form>
    </x-modal>
</div>
