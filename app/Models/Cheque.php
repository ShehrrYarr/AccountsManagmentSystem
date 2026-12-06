<?php

namespace App\Models;

use App\Enums\LedgerAccount;
use App\Enums\TransactionType;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\HasTaxes;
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
 * Taxes paid to the govt on the cheque (HasTaxes, added after the deposit, each a % of the cheque)
 * are taken from it: each one leaves the cheque's bank and is charged to the department, on the
 * deposit date, so the department is credited with what was actually received:
 *
 *   Dr Department (tax_id) / Cr Bank
 */
class Cheque extends Model implements PostsToLedger
{
    use Auditable, HasFactory, HasTaxes, HasTransactions, SoftDeletes;

    /** Pakistani cheques are valid for 6 months from the cheque date. */
    public const VALIDITY_MONTHS = 6;

    protected $fillable = [
        'company_id', 'department_id', 'cheque_number', 'issuing_branch', 'amount', 'cheque_date',
        'date', 'deposit_account_id', 'bank_charges', 'deposit_reference', 'scan_path', 'notes', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'bank_charges' => 'decimal:2',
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

    /** What is left of the cheque after bank charges and the taxes taken from it. */
    public function netReceived(): string
    {
        return Money::sub($this->netDeposit(), $this->taxTotal());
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

        $deposit = [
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
        ];

        // No bank or company names here: department logins read these descriptions.
        $taxes = $this->taxes()->with('tax')->get()->map(fn (PaymentTax $t) => [
            'type' => TransactionType::Tax,
            'date' => $this->date,
            'lines' => [
                ['account' => LedgerAccount::Department, 'debit' => $t->amount, 'company_id' => $this->company_id, 'department_id' => $this->department_id, 'tax_id' => $t->tax_id],
                ['account' => LedgerAccount::Money, 'credit' => $t->amount, 'company_id' => $this->company_id, 'account_id' => $this->deposit_account_id],
            ],
            'attributes' => [
                'company_id' => $this->company_id,
                'department_id' => $this->department_id,
                'account_id' => $this->deposit_account_id,
                'reference' => $this->cheque_number,
                'amount' => $t->amount,
                'description' => ($t->tax?->name ?? 'Tax').($t->rate !== null ? ' '.self::rateLabel($t->rate) : '')." on: Govt cheque #{$this->cheque_number} ({$dept})",
            ],
        ])->all();

        return [$deposit, ...$taxes];
    }

    /** 10.00 → "10%", 4.50 → "4.5%". */
    public static function rateLabel(mixed $rate): string
    {
        return rtrim(rtrim(number_format((float) $rate, 2, '.', ''), '0'), '.').'%';
    }
}
