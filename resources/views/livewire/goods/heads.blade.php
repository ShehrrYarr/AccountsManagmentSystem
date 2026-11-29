<?php

/**
 * Goods Heads (settings): the heads goods are grouped by (Wheat products), with how much was
 * bought under each (filter by company and period); open a head for its items. The Units tab
 * keeps the units items are counted in (KG, Litre…). Used ones are turned off, not deleted.
 */

use App\Livewire\Concerns\InteractsWithUi;
use App\Models\GoodsHead;
use App\Models\Unit;
use App\Services\Balances;
use App\Support\Money;
use App\Support\Options;
use Illuminate\Validation\Rule;

use function Livewire\Volt\{computed, mount, on, state, uses};

uses([InteractsWithUi::class]);

state(['recordId' => null, 'kind' => 'head'])->locked();
state(['tab' => 'heads', 'search' => '', 'filter' => 'active', 'from' => '', 'to' => '', 'companyId' => '']);
state(['name' => '', 'is_active' => true]);

mount(function () {
    $this->tab = request()->query('tab') === 'units' ? 'units' : 'heads';
});

$bought = computed(fn () => Balances::goods($this->companyId ? (int) $this->companyId : null, $this->from ?: null, $this->to ?: null));

$heads = computed(fn () => GoodsHead::query()->withCount('items')
    ->when($this->search, fn ($q) => $q->where('name', 'like', "%{$this->search}%"))
    ->where('is_active', $this->filter !== 'inactive')
    ->orderBy('name')->get());

$units = computed(fn () => Unit::query()->withCount('items')
    ->when($this->search, fn ($q) => $q->where('name', 'like', "%{$this->search}%"))
    ->where('is_active', $this->filter !== 'inactive')
    ->orderBy('name')->get());

$total = computed(fn () => Money::add('0', ...$this->bought->pluck('amount')->all()));

$companyOptions = computed(fn () => Options::companies());

on(['transaction-updated' => function () {
    unset($this->bought, $this->total);
}]);

$recordClass = fn () => $this->kind === 'unit' ? Unit::class : GoodsHead::class;

$create = function (string $kind) {
    $this->resetErrorBag();
    $this->kind = $kind === 'unit' ? 'unit' : 'head';
    $this->recordId = null;
    $this->fill(['name' => '', 'is_active' => true]);
    $this->showModal('goodsModal');
};

$edit = function (string $kind, int $id) {
    $this->resetErrorBag();
    $this->kind = $kind === 'unit' ? 'unit' : 'head';
    $record = ($this->recordClass())::findOrFail($id);
    $this->recordId = $record->id;
    $this->fill(['name' => $record->name, 'is_active' => $record->is_active]);
    $this->showModal('goodsModal');
};

$save = function () {
    $table = $this->kind === 'unit' ? 'units' : 'goods_heads';
    $data = $this->validate([
        'name' => ['required', 'string', 'max:255', Rule::unique($table, 'name')->ignore($this->recordId)],
        'is_active' => ['boolean'],
    ], ['name.unique' => 'That name is already in the list.']);
    $data['name'] = trim($data['name']);
    $class = $this->recordClass();
    $record = $this->recordId ? tap($class::findOrFail($this->recordId))->update($data) : $class::create($data);
    $this->toast('success', ($this->recordId ? 'Saved ' : 'Added ').$record->name.'.');
    $this->hideModal('goodsModal');
    unset($this->heads, $this->units);
};

$toggle = function (string $kind, int $id) {
    $this->kind = $kind === 'unit' ? 'unit' : 'head';
    $record = ($this->recordClass())::findOrFail($id);
    $record->update(['is_active' => ! $record->is_active]);
    $this->toast('success', $record->name.($record->is_active ? ' turned on.' : ' turned off: it is no longer offered on new payments.'));
    unset($this->heads, $this->units);
};

// A head with items or payments, or a unit given to items, is kept (turned off) so the books still name it.
$delete = function (string $kind, int $id) {
    $this->kind = $kind === 'unit' ? 'unit' : 'head';
    $record = ($this->recordClass())::findOrFail($id);
    $used = $this->kind === 'unit'
        ? $record->items()->exists()
        : $record->items()->exists() || $record->payments()->withTrashed()->exists();
    if ($used) {
        $record->update(['is_active' => false]);
        $this->toast('success', $record->name.($this->kind === 'unit' ? ' is given to items' : ' has items or payments').', so it was turned off instead.');
    } else {
        $record->delete();
        $this->toast('success', $record->name.' deleted.');
    }
    unset($this->heads, $this->units);
};

?>

<div>
    <ul class="nav nav-tabs mb-3" role="tablist">
        <li class="nav-item"><a href="#" class="nav-link {{ $tab === 'heads' ? 'active' : '' }}" wire:click.prevent="$set('tab', 'heads')"><i class="ri-shopping-basket-line me-1"></i>Heads &amp; items</a></li>
        <li class="nav-item"><a href="#" class="nav-link {{ $tab === 'units' ? 'active' : '' }}" wire:click.prevent="$set('tab', 'units')"><i class="ri-scales-3-line me-1"></i>Units</a></li>
    </ul>

    @if ($tab === 'heads')
        <div class="row g-3 mb-3">
            <div class="col-sm-6 col-xl-4">
                <x-stat-card label="Goods bought{{ $from || $to ? ' in the period' : '' }}" :value="money($this->total)" icon="ri-shopping-basket-line" color="warning"
                    hint="Goods payments that name a head" />
            </div>
        </div>
    @endif

    <div class="card">
        <div class="card-header d-flex flex-wrap gap-2 align-items-center">
            <div class="flex-grow-1" style="min-width:180px">
                <input type="search" class="form-control form-control-sm" placeholder="Search {{ $tab === 'units' ? 'units' : 'heads' }}…" aria-label="Search" wire:model.live.debounce.350ms="search">
            </div>
            @if ($tab === 'heads')
                <select class="form-select form-select-sm w-auto" wire:model.live="companyId" aria-label="Company">
                    <option value="">All companies</option>
                    @foreach ($this->companyOptions as $c)
                        <option value="{{ $c['value'] }}">{{ $c['label'] }}</option>
                    @endforeach
                </select>
                <input type="date" class="form-control form-control-sm w-auto" wire:model.live="from" aria-label="From date">
                <input type="date" class="form-control form-control-sm w-auto" wire:model.live="to" aria-label="To date">
            @endif
            <div class="btn-group btn-group-sm" role="group">
                <input type="radio" class="btn-check" id="gh-f-active" value="active" wire:model.live="filter">
                <label class="btn btn-outline-secondary" for="gh-f-active">Active</label>
                <input type="radio" class="btn-check" id="gh-f-inactive" value="inactive" wire:model.live="filter">
                <label class="btn btn-outline-secondary" for="gh-f-inactive">Turned off</label>
            </div>
            <button type="button" class="btn btn-sm btn-primary" wire:click="create('{{ $tab === 'units' ? 'unit' : 'head' }}')"><i class="ri-add-line me-1"></i>Add {{ $tab === 'units' ? 'unit' : 'head' }}</button>
        </div>
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0 ams-table">
                    @if ($tab === 'heads')
                        <thead class="table-light">
                            <tr><th>Head</th><th class="d-none d-md-table-cell">Items</th><th class="d-none d-md-table-cell">Times bought</th><th class="money">Amount</th><th></th></tr>
                        </thead>
                        <tbody>
                            @forelse ($this->heads as $head)
                                @php($b = $this->bought->get($head->id))
                                <tr wire:key="head-{{ $head->id }}">
                                    <td>
                                        <a href="{{ route('goods-heads.show', $head) }}" class="fw-medium text-body">{{ $head->name }}</a>
                                        @unless ($head->is_active)<span class="badge bg-secondary-subtle text-secondary ms-1">Turned off</span>@endunless
                                    </td>
                                    <td class="fs-13 d-none d-md-table-cell">{{ $head->items_count }}</td>
                                    <td class="fs-13 d-none d-md-table-cell">{{ $b?->times ?? 0 }}</td>
                                    <td class="money fw-semibold">{{ money($b?->amount ?? 0) }}</td>
                                    <td class="text-end text-nowrap">
                                        <a href="{{ route('goods-heads.show', $head) }}" class="btn btn-sm btn-light icon-btn-sm" title="Items"><i class="ri-list-check-2"></i></a>
                                        <button type="button" class="btn btn-sm btn-light icon-btn-sm" title="Rename" wire:click="edit('head', {{ $head->id }})"><i class="ri-edit-line"></i></button>
                                        <button type="button" class="btn btn-sm btn-light icon-btn-sm" title="{{ $head->is_active ? 'Turn off' : 'Turn on' }}" wire:click="toggle('head', {{ $head->id }})"><i class="{{ $head->is_active ? 'ri-toggle-fill text-success' : 'ri-toggle-line' }}"></i></button>
                                        <button type="button" class="btn btn-sm btn-light-danger icon-btn-sm" title="Delete"
                                            x-on:click="amsConfirm(@js('Delete '.$head->name.'? If it has items or payments it is turned off instead.'), 'Delete').then(ok => ok && $wire.delete('head', {{ $head->id }}))"><i class="ri-delete-bin-line"></i></button>
                                    </td>
                                </tr>
                            @empty
                                <x-empty-row :colspan="5" icon="ri-shopping-basket-line" message="No heads yet. Add one here (e.g. Wheat products), then open it to add its items." />
                            @endforelse
                        </tbody>
                    @else
                        <thead class="table-light">
                            <tr><th>Unit</th><th>Items using it</th><th></th></tr>
                        </thead>
                        <tbody>
                            @forelse ($this->units as $unit)
                                <tr wire:key="unit-{{ $unit->id }}">
                                    <td class="fw-medium">{{ $unit->name }}
                                        @unless ($unit->is_active)<span class="badge bg-secondary-subtle text-secondary ms-1">Turned off</span>@endunless
                                    </td>
                                    <td class="fs-13">{{ $unit->items_count }}</td>
                                    <td class="text-end text-nowrap">
                                        <button type="button" class="btn btn-sm btn-light icon-btn-sm" title="Rename" wire:click="edit('unit', {{ $unit->id }})"><i class="ri-edit-line"></i></button>
                                        <button type="button" class="btn btn-sm btn-light icon-btn-sm" title="{{ $unit->is_active ? 'Turn off' : 'Turn on' }}" wire:click="toggle('unit', {{ $unit->id }})"><i class="{{ $unit->is_active ? 'ri-toggle-fill text-success' : 'ri-toggle-line' }}"></i></button>
                                        <button type="button" class="btn btn-sm btn-light-danger icon-btn-sm" title="Delete"
                                            x-on:click="amsConfirm(@js('Delete '.$unit->name.'? If items use it, it is turned off instead.'), 'Delete').then(ok => ok && $wire.delete('unit', {{ $unit->id }}))"><i class="ri-delete-bin-line"></i></button>
                                    </td>
                                </tr>
                            @empty
                                <x-empty-row :colspan="3" icon="ri-scales-3-line" message="No units yet. Add the units goods are counted in, e.g. KG, Litre, Piece." />
                            @endforelse
                        </tbody>
                    @endif
                </table>
            </div>
        </div>
    </div>

    <x-modal id="goodsModal" :title="($recordId ? 'Rename ' : 'Add ').($kind === 'unit' ? 'Unit' : 'Head')" :icon="$kind === 'unit' ? 'ri-scales-3-line' : 'ri-shopping-basket-line'" size="sm">
        <form wire:submit="save">
            <div class="modal-body">
                <label class="form-label">Name <span class="text-danger">*</span></label>
                <input type="text" class="form-control @error('name') is-invalid @enderror" wire:model="name" placeholder="{{ $kind === 'unit' ? 'e.g. KG' : 'e.g. Wheat products' }}" maxlength="255">
                @error('name') <div class="invalid-feedback">{{ $message }}</div> @enderror
                <div class="form-check form-switch mt-3">
                    <input class="form-check-input" type="checkbox" id="goods-active" wire:model="is_active">
                    <label class="form-check-label" for="goods-active">Offered on new payments</label>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary" wire:loading.attr="disabled" wire:target="save"><i class="ri-save-3-line me-1"></i>Save</button>
            </div>
        </form>
    </x-modal>
</div>
