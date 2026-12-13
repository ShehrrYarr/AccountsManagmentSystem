<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A kind of govt tax (e.g. "Withholding tax"): paid on supplier payments, and, once picked with
 * "+ Tax" (on_cheques), a column on the Govt Cheques table. Only the name is kept.
 */
class Tax extends Model
{
    use Auditable;

    protected $fillable = ['name', 'is_active', 'on_cheques'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'on_cheques' => 'boolean'];
    }

    public function paymentTaxes(): HasMany
    {
        return $this->hasMany(PaymentTax::class);
    }

    public function chequeTaxes(): HasMany
    {
        return $this->hasMany(ChequeTax::class);
    }

    /** Used anywhere (on a payment or a cheque): then it can only be turned off. */
    public function isUsed(): bool
    {
        return $this->paymentTaxes()->exists() || $this->chequeTaxes()->exists();
    }

    public function scopeActive(Builder $q): Builder
    {
        return $q->where('is_active', true);
    }

    /** The tax columns of the Govt Cheques table (picked with "+ Tax", turned on). */
    public function scopeChequeColumns(Builder $q): Builder
    {
        return $q->active()->where('on_cheques', true);
    }
}
