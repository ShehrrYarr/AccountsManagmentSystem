<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A kind of tax (e.g. "Withholding tax"): paid on supplier bank payments (in rupees), and taken
 * from govt cheques as a percentage of the cheque (the rate here is the default one).
 */
class Tax extends Model
{
    use Auditable;

    protected $fillable = ['name', 'rate', 'is_active'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'rate' => 'decimal:2'];
    }

    public function paymentTaxes(): HasMany
    {
        return $this->hasMany(PaymentTax::class);
    }

    public function scopeActive(Builder $q): Builder
    {
        return $q->where('is_active', true);
    }
}
