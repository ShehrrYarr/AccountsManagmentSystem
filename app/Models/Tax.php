<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A kind of govt tax (e.g. "Withholding tax"), paid on supplier payments or for a department (Pay Tax). Only the name is kept. */
class Tax extends Model
{
    use Auditable;

    protected $fillable = ['name', 'is_active'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function paymentTaxes(): HasMany
    {
        return $this->hasMany(PaymentTax::class);
    }

    public function taxPayments(): HasMany
    {
        return $this->hasMany(TaxPayment::class);
    }

    /** Used anywhere (deleted tax payments too, which still point at it): then it can only be turned off. */
    public function isUsed(): bool
    {
        return $this->paymentTaxes()->exists() || $this->taxPayments()->withTrashed()->exists();
    }

    public function scopeActive(Builder $q): Builder
    {
        return $q->where('is_active', true);
    }
}
