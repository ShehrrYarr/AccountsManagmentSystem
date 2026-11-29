<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One kind of goods under a head (e.g. Atta under Wheat products), counted in its unit (KG). */
class GoodsItem extends Model
{
    use Auditable;

    protected $fillable = ['goods_head_id', 'unit_id', 'name', 'is_active'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function head(): BelongsTo
    {
        return $this->belongsTo(GoodsHead::class, 'goods_head_id');
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function scopeActive(Builder $q): Builder
    {
        return $q->where('is_active', true);
    }

    /** The unit price paid on the latest goods payment for this item (to fill in the next one). */
    public function lastPrice(): ?string
    {
        return Payment::where('goods_item_id', $this->id)->whereNotNull('unit_price')
            ->orderByDesc('date')->orderByDesc('id')->value('unit_price');
    }
}
