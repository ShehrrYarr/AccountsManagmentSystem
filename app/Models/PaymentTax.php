<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * One tax on one payment or govt cheque: which tax and how much. On a supplier payment it is paid
 * from the payment's bank on top of it; on a cheque it is taken from the cheque (rate = % of it).
 */
class PaymentTax extends Model
{
    protected $fillable = ['tax_id', 'rate', 'amount'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'rate' => 'decimal:2'];
    }

    public function tax(): BelongsTo
    {
        return $this->belongsTo(Tax::class);
    }

    public function taxable(): MorphTo
    {
        return $this->morphTo();
    }
}
