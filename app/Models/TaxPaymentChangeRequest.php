<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An agent asking the admin to edit or delete a tax payment they made. Nothing changes
 * until the admin approves; the tax payment keeps its old values meanwhile.
 */
class TaxPaymentChangeRequest extends Model
{
    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    /** Fields an edit request may change, with their labels (in form order). */
    public const FIELDS = [
        'date' => 'Date',
        'company_id' => 'Company',
        'account_id' => 'Paid from',
        'department_id' => 'Department',
        'tax_id' => 'Tax',
        'amount' => 'Amount',
        'invoice_number' => 'Invoice no.',
        'cheque_id' => 'Cheque',
        'notes' => 'Notes',
    ];

    protected $fillable = ['tax_payment_id', 'requested_by', 'action', 'changes', 'reason', 'status', 'decided_by', 'decided_at', 'decision_note'];

    protected function casts(): array
    {
        return ['changes' => 'array', 'decided_at' => 'datetime'];
    }

    public function taxPayment(): BelongsTo
    {
        return $this->belongsTo(TaxPayment::class)->withTrashed();
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function scopePending(Builder $q): Builder
    {
        return $q->where('status', self::PENDING);
    }

    public function isPending(): bool
    {
        return $this->status === self::PENDING;
    }

    public function isDelete(): bool
    {
        return $this->action === 'delete';
    }
}
