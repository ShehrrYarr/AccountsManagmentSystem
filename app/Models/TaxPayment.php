<?php

namespace App\Models;

use App\Enums\LedgerAccount;
use App\Enums\TransactionType;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\HasTransactions;
use App\Models\Contracts\PostsToLedger;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A govt tax paid for a department (the Pay Tax page): it leaves a company bank, or an agent's
 * own bank (then the agent holds that much less of the company's money), and is charged to the
 * department, so the department ledger shows it next to its cheques:
 *
 *   Dr Department (tax_id) / Cr Bank            (an agent's bank: Cr Agent)
 *
 * The invoice number is required and used once. It may name one of the department's cheques.
 */
class TaxPayment extends Model implements PostsToLedger
{
    use Auditable, HasTransactions, SoftDeletes;

    protected $fillable = [
        'date', 'company_id', 'account_id', 'department_id', 'cheque_id', 'tax_id', 'amount', 'invoice_number', 'notes', 'created_by',
    ];

    protected function casts(): array
    {
        return ['date' => 'date', 'amount' => 'decimal:2'];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class)->withTrashed();
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class)->withTrashed();
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function cheque(): BelongsTo
    {
        return $this->belongsTo(Cheque::class)->withTrashed();
    }

    public function tax(): BelongsTo
    {
        return $this->belongsTo(Tax::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function changeRequests(): HasMany
    {
        return $this->hasMany(TaxPaymentChangeRequest::class);
    }

    /** The agent's request waiting for the admin, if any. */
    public function pendingRequest(): HasOne
    {
        return $this->hasOne(TaxPaymentChangeRequest::class)->where('status', TaxPaymentChangeRequest::PENDING)->latestOfMany();
    }

    /** The admin sees all; an agent only what they entered. */
    public function scopeVisibleTo(Builder $q, ?User $user): Builder
    {
        return $user?->isAdmin() ? $q : $q->where('created_by', $user?->id ?? 0);
    }

    /** Paid by an agent from their own bank. */
    public function isByAgent(): bool
    {
        return (bool) $this->account?->isAgentAccount();
    }

    /**
     * "VAT on: invoice #INV-7 for Health Dept (cheque #4521)". No bank or company names:
     * department logins read these descriptions.
     */
    public function describe(): string
    {
        $cheque = $this->cheque_id && $this->cheque ? " (cheque #{$this->cheque->cheque_number})" : '';

        return ($this->tax?->name ?? 'Tax')." on: invoice #{$this->invoice_number} for ".($this->department?->name ?? 'department').$cheque;
    }

    public function ledgerPostings(): array
    {
        return [[
            'type' => TransactionType::Tax,
            'date' => $this->date,
            'lines' => [
                ['account' => LedgerAccount::Department, 'debit' => $this->amount, 'company_id' => $this->company_id, 'department_id' => $this->department_id, 'tax_id' => $this->tax_id],
                ['account' => $this->isByAgent() ? LedgerAccount::Agent : LedgerAccount::Money, 'credit' => $this->amount, 'company_id' => $this->company_id, 'account_id' => $this->account_id],
            ],
            'attributes' => [
                'company_id' => $this->company_id,
                'department_id' => $this->department_id,
                'account_id' => $this->account_id,
                'amount' => $this->amount,
                'reference' => $this->invoice_number,
                'description' => $this->describe(),
                'notes' => $this->notes,
            ],
        ]];
    }
}
