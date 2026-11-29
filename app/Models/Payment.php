<?php

namespace App\Models;

use App\Enums\LedgerAccount;
use App\Enums\PaymentMethod;
use App\Enums\TransactionType;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\HasTaxes;
use App\Models\Concerns\HasTransactions;
use App\Models\Contracts\PostsToLedger;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

/**
 * Money spent for a department: cash handed over, a bank transfer, or goods bought from a supplier.
 *
 *   Cash              : Dr Department / Cr Admin cash          — no company (the cash is one pot)
 *   Bank transfer     : Dr Department / Cr Company bank        — that bank's company
 *   By an agent       : Dr Department / Cr Agent(agent's bank) — the company the agent chose; the
 *                       agent owes it less (below zero: the company owes the agent)
 *   Goods, paid now   : Dr Department / Cr Supplier,  Dr Supplier / Cr Company bank   (supplier ledger shows both)
 *   Goods, on credit  : Dr Department / Cr Supplier
 *
 * item_description is the payment's description (for goods: notes on what was bought).
 * Goods may name a head (Wheat products) and one of its items (Atta, counted in KG).
 *
 * Taxes (HasTaxes): a bank transfer, or goods paid from a bank, may carry taxes paid from the same
 * bank on top of the amount (the company's cost):  Dr Tax / Cr Company bank (or Cr Agent).
 */
class Payment extends Model implements PostsToLedger
{
    use Auditable, HasTaxes, HasTransactions, SoftDeletes;

    protected $fillable = [
        'company_id', 'department_id', 'method', 'account_id', 'supplier_id', 'goods_head_id', 'goods_item_id', 'on_credit', 'amount', 'date',
        'reference', 'received_by', 'item_description', 'quantity', 'unit_price', 'receipt_path', 'notes', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'method' => PaymentMethod::class,
            'on_credit' => 'boolean',
            'amount' => 'decimal:2',
            'quantity' => 'decimal:3',
            'unit_price' => 'decimal:2',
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

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class)->withTrashed();
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function goodsHead(): BelongsTo
    {
        return $this->belongsTo(GoodsHead::class);
    }

    public function goodsItem(): BelongsTo
    {
        return $this->belongsTo(GoodsItem::class);
    }

    /** "Wheat products › Atta", "Wheat products", or null. */
    public function goodsLabel(): ?string
    {
        if (! $this->goods_head_id) {
            return null;
        }

        return $this->goodsHead?->name.($this->goods_item_id ? ' › '.$this->goodsItem?->name : '');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function changeRequests(): HasMany
    {
        return $this->hasMany(PaymentChangeRequest::class);
    }

    /** The agent's request waiting for the admin, if any. */
    public function pendingRequest(): HasOne
    {
        return $this->hasOne(PaymentChangeRequest::class)->where('status', PaymentChangeRequest::PENDING)->latestOfMany();
    }

    /** The most recent request (to show the agent its outcome). */
    public function latestRequest(): HasOne
    {
        return $this->hasOne(PaymentChangeRequest::class)->latestOfMany();
    }

    /** Payments a user may see: the admin sees all, an agent only their own. */
    public function scopeVisibleTo(Builder $q, ?User $user): Builder
    {
        return $user?->isAdmin() ? $q : $q->where('created_by', $user?->id ?? 0);
    }

    /** Paid by an agent from their own account. */
    public function isByAgent(): bool
    {
        return (bool) $this->account?->isAgentAccount();
    }

    /** Goods: "10 KG × Rs. 1,200.00" (2.5 shows as 2.5), or null when no quantity and price were given. */
    public static function quantityLine(mixed $quantity, mixed $unitPrice, ?string $unit = null): ?string
    {
        if (! is_numeric($quantity) || ! is_numeric($unitPrice)) {
            return null;
        }

        return self::quantity($quantity, $unit).' × '.money($unitPrice);
    }

    /** "1,250.5 KG": a quantity without trailing zeros, with its unit. */
    public static function quantity(mixed $quantity, ?string $unit = null): string
    {
        $qty = rtrim(rtrim(number_format((float) $quantity, 3, '.', ','), '0'), '.');

        return trim($qty.' '.$unit);
    }

    public function unitName(): ?string
    {
        return $this->goods_item_id ? $this->goodsItem?->unit?->name : null;
    }

    /** One line a person can read in any ledger, e.g. "Bank transfer to Health Dept from HBL — ref IBFT-55". */
    public function describe(): string
    {
        $dept = $this->department?->name ?? 'department';
        $ref = $this->reference ? " — ref {$this->reference}" : '';

        return match ($this->method) {
            PaymentMethod::Cash => "Cash given to {$dept}".($this->received_by ? " (received by {$this->received_by})" : '').$ref,
            PaymentMethod::BankTransfer => $this->isByAgent()
                ? "Bank transfer to {$dept} by {$this->account->holderName()} from {$this->account->shortLabel()}{$ref}"
                : "Bank transfer to {$dept} from {$this->account?->shortLabel()}{$ref}",
            PaymentMethod::Goods => "Goods for {$dept} from {$this->supplier?->name}"
                .(($what = collect([$this->goodsLabel(), $this->item_description ? Str::limit($this->item_description, 80) : null])->filter()->implode(' — ')) ? ': '.$what : '')
                .(($qty = self::quantityLine($this->quantity, $this->unit_price, $this->unitName())) ? " ({$qty})" : '')
                .($this->on_credit ? ' (on credit)' : " (paid from {$this->account?->shortLabel()})").$ref,
        };
    }

    public function ledgerPostings(): array
    {
        $dept = ['account' => LedgerAccount::Department, 'debit' => $this->amount, 'company_id' => $this->company_id, 'department_id' => $this->department_id];
        $money = ['account' => $this->isByAgent() ? LedgerAccount::Agent : LedgerAccount::Money, 'credit' => $this->amount, 'company_id' => $this->company_id, 'account_id' => $this->account_id];

        if ($this->method === PaymentMethod::Goods) {
            $lines = [$dept, ['account' => LedgerAccount::Supplier, 'credit' => $this->amount, 'company_id' => $this->company_id, 'supplier_id' => $this->supplier_id]];
            if (! $this->on_credit) {
                $lines[] = ['account' => LedgerAccount::Supplier, 'debit' => $this->amount, 'company_id' => $this->company_id, 'supplier_id' => $this->supplier_id];
                $lines[] = $money;
            }
            $type = TransactionType::GoodsPurchase;
        } else {
            $lines = [$dept, $money];
            $type = TransactionType::DepartmentPayment;
        }

        $postings = [[
            'type' => $type,
            'date' => $this->date,
            'lines' => $lines,
            'attributes' => [
                'company_id' => $this->company_id,
                'department_id' => $this->department_id,
                'supplier_id' => $this->supplier_id,
                'account_id' => $this->on_credit ? null : $this->account_id,
                'amount' => $this->amount,
                'reference' => $this->reference,
                'description' => $this->describe(),
                'notes' => $this->notes,
            ],
        ]];

        // Taxes leave the same bank on top of the payment (nothing to pay from when on credit).
        if (! $this->on_credit && $this->account_id) {
            $postings = [...$postings, ...$this->taxPostings(
                $this->isByAgent() ? LedgerAccount::Agent : LedgerAccount::Money,
                $this->account_id,
                $this->describe(),
                ['company_id' => $this->company_id, 'department_id' => $this->department_id, 'supplier_id' => $this->supplier_id,
                    'account_id' => $this->account_id, 'reference' => $this->reference],
            )];
        }

        return $postings;
    }
}
