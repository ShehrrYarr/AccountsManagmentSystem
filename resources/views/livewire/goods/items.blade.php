<?php

/**
 * One goods head's items (Atta, Maida, Suji under Wheat products), each counted in its unit, with
 * the quantity and amount bought (filter by company and period) and the last price paid.
 *     <livewire:goods.items :head-id="$head->id" />
 */

use App\Livewire\Concerns\InteractsWithUi;
use App\Models\GoodsHead;
use App\Models\GoodsItem;
use App\Models\Payment;
use App\Services\Balances;
use App\Support\Money;
use App\Support\Options;
use Illuminate\Validation\Rule;

use function Livewire\Volt\{computed, mount, on, state, uses};

uses([InteractsWithUi::class]);

state(['headId' => null, 'recordId' => null])->locked();
state(['search' => '', 'filter' => 'active', 'from' => '', 'to' => '', 'companyId' => '']);
state(['name' => '', 'unit_id' => null, 'is_active' => true]);

mount(function (int $headId) {
    $this->headId = $headId;
});

$head = computed(fn () => GoodsHead::findOrFail($this->headId));

$bought = computed(fn () => Balances::goods($this->companyId ? (int) $this->companyId : null, $this->from ?: null, $this->to ?: null, $this->headId));

$items = computed(fn () => GoodsItem::query()->with('unit')->where('goods_head_id', $this->headId)
    ->when($this->search, fn ($q) => $q->where('name', 'like', "%{$this->search}%"))
    ->where('is_active', $this->filter !== 'inactive')
    ->orderBy('name')->get());

// The last unit price paid for each item.
$lastPrices = computed(fn () => $this->items->mapWithKeys(fn ($i) => [$i->id => $i->lastPrice()]));

$total = computed(fn () => Money::add('0', ...$this->bought->pluck('amount')->all()));

$companyOptions = computed(fn () => Options::companies());
$unitOptions = computed(fn () => Options::units($this->unit_id ? (int) $this->unit_id : null));

on(['transaction-updated' => function () {
    unset($this->bought, $this->total, $this->lastPrices);
}]);

$create = function () {
    $this->resetErrorBag();
    $this->recordId = null;
    $this->fill(['name' => '', 'unit_id' => null, 'is_active' => true]);
    unset($this->unitOptions);
    $this->showModal('itemModal');
};

$edit = function (int $id) {
    $this->resetErrorBag();
    $item = GoodsItem::where('goods_head_id', $this->headId)->findOrFail($id);
    $this->recordId = $item->id;
    $this->fill(['name' => $item->name, 'unit_id' => $item->unit_id, 'is_active' => $item->is_active]);
    unset($this->unitOptions);
    $this->showModal('itemModal');
};

$save = function () {
    $data = $this->validate([
        'name' => ['required', 'string', 'max:255', Rule::unique('goods_items', 'name')->where('goods_head_id', $this->headId)->ignore($this->recordId)],
        'unit_id' => ['required', 'integer', 'exists:units,id'],
        'is_active' => ['boolean'],
    ], ['name.unique' => 'This head already has that item.', 'unit_id.required' => 'Choose the unit.'], ['unit_id' => 'unit']);
    $data['name'] = trim($data['name']);
    $item = $this->recordId
        ? tap(GoodsItem::where('goods_head_id', $this->headId)->findOrFail($this->recordId))->update($data)
        : GoodsItem::create($data + ['goods_head_id' => $this->headId]);
    $this->toast('success', ($this->recordId ? 'Saved ' : 'Added ').$item->name.'.');
    $this->hideModal('itemModal');
    unset($this->items, $this->lastPrices);
};

$toggle = function (int $id) {
    $item = GoodsItem::where('goods_head_id', $this->headId)->findOrFail($id);
    $item->update(['is_active' => ! $item->is_active]);
    $this->toast('success', $item->name.($item->is_active ? ' turned on.' : ' turned off: it is no longer offered on new payments.'));
    unset($this->items, $this->lastPrices);
};

// An item that was bought on any payment is kept (turned off) so the books still name it.
$delete = function (int $id) {
    $item = GoodsItem::where('goods_head_id', $this->headId)->findOrFail($id);
    if ($item->payments()->withTrashed()->exists()) {
        $item->update(['is_active' => false]);
        $this->toast('success', $item->name.' was bought on payments, so it was turned off instead.');
    } else {
        $item->delete();
        $this->toast('success', $item->name.' deleted.');
    }
    unset($this->items, $this->lastPrices);
};

?>

<div>
    <div class="row g-3 mb-3">
        <div class="col-sm-6 col-xl-4">
            <x-stat-card label="Bought{{ $from || $to ? ' in the period' : ' in total' }}" :value="money($this->total)" icon="ri-shopping-basket-line" color="warning"
                hint="{{ $this->bought->sum('times') }} goods {{ \Illuminate\Support\Str::plural('payment', $this->bought->sum('times')) }}" />
        </div>
        @unless ($this->head->is_active)
            <div class="col-sm-6 col-xl-4 d-flex align-items-center">
                <span class="badge bg-secondary-subtle text-secondary fs-13"><i class="ri-toggle-line me-1"></i>This head is turned off</span>
            </div>
        @endunless
    </div>

    <div class="card">
        <div class="card-header d-flex flex-wrap gap-2 align-items-center">
            <div class="flex-grow-1" style="min-width:180px">
                <input type="search" class="form-control form-control-sm" placeholder="Search items…" aria-label="Search items" wire:model.live.debounce.350ms="search">
            </div>
            <select class="form-select form-select-sm w-auto" wire:model.live="companyId" aria-label="Company">
                <option value="">All companies</option>
                @foreach ($this->companyOptions as $c)
                    <option value="{{ $c['value'] }}">{{ $c['label'] }}</option>
                @endforeach
            </select>
            <input type="date" class="form-control form-control-sm w-auto" wire:model.live="from" aria-label="From date">
            <input type="date" class="form-control form-control-sm w-auto" wire:model.live="to" aria-label="To date">
            <div class="btn-group btn-group-sm" role="group">
                <input type="radio" class="btn-check" id="gi-f-active" value="active" wire:model.live="filter">
                <label class="btn btn-outline-secondary" for="gi-f-active">Active</label>
                <input type="radio" class="btn-check" id="gi-f-inactive" value="inactive" wire:model.live="filter">
                <label class="btn btn-outline-secondary" for="gi-f-inactive">Turned off</label>
            </div>
            <a href="{{ route('payments.index', ['head' => $headId]) }}" class="btn btn-sm btn-light"><i class="ri-hand-coin-line me-1"></i>Payments</a>
            <button type="button" class="btn btn-sm btn-primary" wire:click="create"><i class="ri-add-line me-1"></i>Add item</button>
        </div>
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0 ams-table">
                    <thead class="table-light">
                        <tr><th>Item</th><th>Unit</th><th class="text-end">Quantity bought</th><th class="d-none d-md-table-cell">Times</th><th class="money d-none d-md-table-cell">Last price</th><th class="money">Amount</th><th></th></tr>
                    </thead>
                    <tbody>
                        @forelse ($this->items as $item)
                            @php($b = $this->bought->get($item->id))
                            @php($last = $this->lastPrices[$item->id] ?? null)
                            <tr wire:key="item-{{ $item->id }}">
                                <td>
                                    <span class="fw-medium">{{ $item->name }}</span>
                                    @unless ($item->is_active)<span class="badge bg-secondary-subtle text-secondary ms-1">Turned off</span>@endunless
                                </td>
                                <td class="fs-13">{{ $item->unit?->name }}</td>
                                <td class="text-end fs-13 text-nowrap">{{ $b?->quantity !== null ? Payment::quantity($b->quantity, $item->unit?->name) : '—' }}</td>
                                <td class="fs-13 d-none d-md-table-cell">{{ $b?->times ?? 0 }}</td>
                                <td class="money fs-13 d-none d-md-table-cell">{{ $last !== null ? money($last).' / '.$item->unit?->name : '—' }}</td>
                                <td class="money fw-semibold">{{ money($b?->amount ?? 0) }}</td>
                                <td class="text-end text-nowrap">
                                    <a href="{{ route('payments.index', ['head' => $headId, 'item' => $item->id]) }}" class="btn btn-sm btn-light icon-btn-sm" title="Payments"><i class="ri-list-check-2"></i></a>
                                    <button type="button" class="btn btn-sm btn-light icon-btn-sm" title="Edit" wire:click="edit({{ $item->id }})"><i class="ri-edit-line"></i></button>
                                    <button type="button" class="btn btn-sm btn-light icon-btn-sm" title="{{ $item->is_active ? 'Turn off' : 'Turn on' }}" wire:click="toggle({{ $item->id }})"><i class="{{ $item->is_active ? 'ri-toggle-fill text-success' : 'ri-toggle-line' }}"></i></button>
                                    <button type="button" class="btn btn-sm btn-light-danger icon-btn-sm" title="Delete"
                                        x-on:click="amsConfirm(@js('Delete '.$item->name.'? If it was bought on payments it is turned off instead.'), 'Delete').then(ok => ok && $wire.delete({{ $item->id }}))"><i class="ri-delete-bin-line"></i></button>
                                </td>
                            </tr>
                        @empty
                            <x-empty-row :colspan="7" icon="ri-shopping-basket-line" message="No items yet. Add the items under this head, e.g. Atta, Maida, Suji." />
                        @endforelse
                        @if ($noItem = $this->bought->get(0))
                            <tr class="text-muted">
                                <td colspan="2" class="fs-13 fst-italic">Head only (no item picked)</td>
                                <td class="text-end">—</td>
                                <td class="fs-13 d-none d-md-table-cell">{{ $noItem->times }}</td>
                                <td class="d-none d-md-table-cell"></td>
                                <td class="money fw-semibold">{{ money($noItem->amount) }}</td>
                                <td></td>
                            </tr>
                        @endif
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <x-modal id="itemModal" :title="$recordId ? 'Edit Item' : 'Add Item to '.$this->head->name" icon="ri-shopping-basket-line" size="sm">
        <form wire:submit="save">
            <div class="modal-body">
                <label class="form-label">Name <span class="text-danger">*</span></label>
                <input type="text" class="form-control @error('name') is-invalid @enderror" wire:model="name" placeholder="e.g. Atta" maxlength="255">
                @error('name') <div class="invalid-feedback">{{ $message }}</div> @enderror

                <label class="form-label mt-3">Unit <span class="text-danger">*</span></label>
                <select class="form-select @error('unit_id') is-invalid @enderror" wire:model="unit_id">
                    <option value="">Choose the unit</option>
                    @foreach ($this->unitOptions as $u)
                        <option value="{{ $u['value'] }}">{{ $u['label'] }}</option>
                    @endforeach
                </select>
                @error('unit_id') <div class="invalid-feedback">{{ $message }}</div> @enderror
                @unless (count($this->unitOptions))
                    <div class="form-text"><a href="{{ route('goods-heads.index', ['tab' => 'units']) }}">Add units</a> first (e.g. KG).</div>
                @endunless

                <div class="form-check form-switch mt-3">
                    <input class="form-check-input" type="checkbox" id="item-active" wire:model="is_active">
                    <label class="form-check-label" for="item-active">Offered on new payments</label>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary" wire:loading.attr="disabled" wire:target="save"><i class="ri-save-3-line me-1"></i>Save</button>
            </div>
        </form>
    </x-modal>
</div>
