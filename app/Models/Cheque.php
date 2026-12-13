<?php

namespace App\Models;

use App\Enums\LedgerAccount;
use App\Enums\TransactionType;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\HasTransactions;
use App\Models\Contracts\PostsToLedger;
use App\Support\Money;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * Government cheque for a department, deposited into one of the same company's banks
 * in a single step:
 *
 *   Dr Bank (amount − charges)
 *   Dr Bank charges            / Cr Department (full amount)
 *
 * The bill's figures are kept with it as a record only (no postings): rate amount, GST
 * (total = rate + GST) and its taxes, one amount per tax (ChequeTax), typed in the Govt Cheques table.
 */
class Cheque extends Model implements PostsToLedger
{
    use Auditable, HasFactory, HasTransactions, SoftDeletes;

    /** Pakistani cheques are valid for 6 months from the cheque date. */
    public const VALIDITY_MONTHS = 6;

    protected $fillable = [
        'company_id', 'department_id', 'cheque_number', 'issuing_branch', 'amount', 'cheque_date',
        'date', 'deposit_account_id', 'bank_charges', 'deposit_reference', 'scan_path', 'notes', 'created_by',
        'rate_amount', 'gst',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'bank_charges' => 'decimal:2',
            'rate_amount' => 'decimal:2',
            'gst' => 'decimal:2',
            'cheque_date' => 'date',
            'date' => 'date',
        ];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class)->withTrashed();
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function depositAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'deposit_account_id')->withTrashed();
    }

    /** Who received (entered) the cheque: the admin or an agent. */
    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** The taxes on this cheque's bill, one per tax name. */
    public function chequeTaxes(): HasMany
    {
        return $this->hasMany(ChequeTax::class);
    }

    /** Rate amount + GST; null while neither is filled in. */
    public function billTotal(): ?string
    {
        return $this->rate_amount === null && $this->gst === null ? null : Money::add($this->rate_amount ?? '0', $this->gst ?? '0');
    }

    /** Every tax on this cheque added up (all taxes, even ones turned off since). */
    public function taxesTotal(): string
    {
        return Money::add('0', ...$this->chequeTaxes->pluck('amount')->all());
    }

    /**
     * Cheque amount − total (rate + GST) + all its taxes. 0: the cheque matches the bill after
     * taxes; below 0 the cheque is short of it, above 0 more than it. Empty rate / GST count as 0.
     */
    public function billBalance(): string
    {
        return Money::add(Money::sub($this->amount, $this->billTotal() ?? '0'), $this->taxesTotal());
    }

    public function changeRequests(): HasMany
    {
        return $this->hasMany(ChequeChangeRequest::class);
    }

    /** The agent's request waiting for the admin, if any. */
    public function pendingRequest(): HasOne
    {
        return $this->hasOne(ChequeChangeRequest::class)->where('status', ChequeChangeRequest::PENDING)->latestOfMany();
    }

    /** The most recent request (to show the agent its outcome). */
    public function latestRequest(): HasOne
    {
        return $this->hasOne(ChequeChangeRequest::class)->latestOfMany();
    }

    /** Cheques a user may see: the admin sees all, an agent only those they received. */
    public function scopeVisibleTo(Builder $q, ?User $user): Builder
    {
        return $user?->isAdmin() ? $q : $q->where('created_by', $user?->id ?? 0);
    }

    /** What actually landed in the bank. */
    public function netDeposit(): string
    {
        return Money::sub($this->amount, $this->bank_charges);
    }

    /** Last day the cheque can be deposited. */
    public static function expiryFor(\DateTimeInterface|string $chequeDate): Carbon
    {
        return Carbon::parse($chequeDate)->addMonthsNoOverflow(self::VALIDITY_MONTHS);
    }

    public function ledgerPostings(): array
    {
        $dept = $this->department?->name ?? 'department';
        $charges = Money::isPositive($this->bank_charges) ? ' (bank charges '.money($this->bank_charges).')' : '';

        return [[
            'type' => TransactionType::ChequeDeposit,
            'date' => $this->date,
            'lines' => [
                ['account' => LedgerAccount::Money, 'debit' => $this->netDeposit(), 'account_id' => $this->deposit_account_id, 'company_id' => $this->company_id],
                ['account' => LedgerAccount::BankCharges, 'debit' => $this->bank_charges, 'company_id' => $this->company_id],
                ['account' => LedgerAccount::Department, 'credit' => $this->amount, 'company_id' => $this->company_id, 'department_id' => $this->department_id],
            ],
            'attributes' => [
                'company_id' => $this->company_id,
                'department_id' => $this->department_id,
                'to_account_id' => $this->deposit_account_id,
                'reference' => $this->cheque_number,
                'amount' => $this->amount,
                'description' => "Govt cheque #{$this->cheque_number} for {$dept} deposited into {$this->depositAccount?->shortLabel()}{$charges}",
                'notes' => collect([$this->deposit_reference ? 'Slip '.$this->deposit_reference : null, $this->notes])->filter()->implode(' · ') ?: null,
            ],
        ]];
    }
}
