<?php

namespace App\Services;

use App\Enums\AccountType;
use App\Exceptions\BusinessRuleException;
use App\Models\Cheque;
use App\Models\PaymentTax;
use App\Models\Tax;
use App\Models\User;
use App\Services\Concerns\ChecksDocuments;
use App\Support\Money;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;

/**
 * Government cheques: entering a cheque deposits it (one step) into the same company's bank.
 * The deposit date is the day it is saved (unless given, e.g. by the demo seeder); an edit
 * keeps the original date. Govt cheques don't bounce; mistakes are fixed by editing or deleting.
 *
 * Taxes paid to the govt on a cheque are added afterwards (saveTaxes), each as a % of the cheque;
 * when the cheque amount is edited, taxes with a rate are worked out again.
 */
class ChequeService
{
    use ChecksDocuments;

    private const FIELDS = [
        'company_id', 'department_id', 'cheque_number', 'issuing_branch', 'amount', 'cheque_date',
        'date', 'deposit_account_id', 'bank_charges', 'deposit_reference', 'scan_path', 'notes',
    ];

    public function __construct(private LedgerService $ledger) {}

    public function save(?Cheque $cheque, array $data, ?User $by = null): Cheque
    {
        $cheque = $this->prepare($cheque, $data, $by);

        return $this->ledger->batch(function () use ($cheque) {
            if ($cheque->exists && $cheque->isDirty('amount')) {
                foreach ($cheque->taxes()->whereNotNull('rate')->get() as $tax) {
                    $tax->update(['amount' => Money::percent($cheque->amount, $tax->rate)]);
                }
            }

            return $this->ledger->record($cheque);
        });
    }

    /**
     * Replace the taxes taken from a cheque. Each line: tax_id, rate (% of the cheque, optional)
     * and amount (worked out from the rate when left blank). An empty list removes them all.
     *
     * @param  array<int, array{tax_id?: mixed, rate?: mixed, amount?: mixed}>  $lines
     */
    public function saveTaxes(Cheque $cheque, array $lines): Cheque
    {
        $clean = [];
        foreach (array_values($lines) as $i => $line) {
            $taxId = (int) ($line['tax_id'] ?? 0);
            $rate = $line['rate'] ?? null;
            $amount = $line['amount'] ?? null;
            if (! $taxId && blank($rate) && blank($amount)) {
                continue; // an empty row
            }
            if (! $taxId) {
                throw new BusinessRuleException('Choose the tax.', "taxes.{$i}.tax_id");
            }
            if (isset($clean[$taxId])) {
                throw new BusinessRuleException('The same tax is listed twice.', "taxes.{$i}.tax_id");
            }
            if (filled($rate) && (! is_numeric($rate) || (float) $rate <= 0 || (float) $rate >= 100)) {
                throw new BusinessRuleException('The % must be more than 0 and less than 100.', "taxes.{$i}.rate");
            }
            if (blank($amount) && filled($rate)) {
                $amount = Money::percent($cheque->amount, $rate);
            }
            if (! is_numeric($amount) || ! Money::isPositive($amount)) {
                throw new BusinessRuleException('Enter the tax % or amount.', "taxes.{$i}.amount");
            }
            $clean[$taxId] = ['tax_id' => $taxId, 'rate' => filled($rate) ? Money::of($rate) : null, 'amount' => Money::of($amount)];
        }

        $had = $cheque->taxes()->pluck('tax_id')->all();
        $taxes = Tax::whereKey(array_keys($clean))->get()->keyBy('id');
        foreach (array_keys($clean) as $taxId) {
            $tax = $taxes->get($taxId);
            if (! $tax) {
                throw new BusinessRuleException('That tax no longer exists.', 'taxes');
            }
            if (! $tax->is_active && ! in_array($taxId, $had)) {
                throw new BusinessRuleException("{$tax->name} is turned off.", 'taxes');
            }
        }

        $this->assertTaxesFit($cheque, Money::add('0', ...array_column($clean, 'amount')));

        return $this->ledger->batch(function () use ($cheque, $clean) {
            $cheque->taxes()->delete();
            foreach ($clean as $line) {
                $cheque->taxes()->create($line);
            }
            $this->ledger->sync($cheque);

            return $cheque->load('taxes.tax');
        });
    }

    /**
     * Save several new cheques all-or-nothing. A failing row is reported as a
     * BusinessRuleException whose field is "rows.<index>".
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, Cheque>
     */
    public function saveMany(array $rows, ?User $by = null): array
    {
        return $this->ledger->batch(function () use ($rows, $by) {
            $saved = [];
            foreach ($rows as $i => $row) {
                try {
                    $saved[] = $this->save(null, $row, $by);
                } catch (BusinessRuleException $e) {
                    throw new BusinessRuleException($e->getMessage(), "rows.{$i}");
                }
            }

            return $saved;
        });
    }

    /**
     * Run every check a save would, without saving: before adding a cheque to the batch table,
     * or before an agent's edit request (on a copy of the saved cheque).
     */
    public function check(array $data, ?Cheque $cheque = null): Cheque
    {
        return $this->prepare($cheque ? clone $cheque : null, $data, null);
    }

    public function delete(Cheque $cheque): void
    {
        $this->ledger->remove($cheque);
    }

    private function prepare(?Cheque $cheque, array $data, ?User $by): Cheque
    {
        $cheque ??= new Cheque(['created_by' => $by?->id ?? auth()->id()]);

        $fields = Arr::only($data, self::FIELDS);
        if (array_key_exists('scan_path', $fields) && blank($fields['scan_path'])) {
            unset($fields['scan_path']); // keep the existing scan
        }
        if (array_key_exists('bank_charges', $fields)) {
            $fields['bank_charges'] = Money::of($fields['bank_charges']); // blank → 0.00
        }
        if (blank($fields['date'] ?? null)) {
            unset($fields['date']); // an edit keeps its date
        }

        $cheque->fill($fields);
        $cheque->date ??= now()->toDateString(); // deposited the day it is entered
        $cheque->amount = $this->positiveAmount($cheque->amount);
        $cheque->bank_charges = Money::of($cheque->bank_charges);
        $cheque->cheque_number = trim((string) $cheque->cheque_number);
        $cheque->issuing_branch = filled($cheque->issuing_branch) ? trim($cheque->issuing_branch) : null;

        $duplicate = Cheque::where('cheque_number', $cheque->cheque_number)
            ->when($cheque->exists, fn ($q) => $q->whereKeyNot($cheque->getKey()))
            ->exists();
        if ($duplicate) {
            throw new BusinessRuleException("Cheque #{$cheque->cheque_number} is already entered.", 'cheque_number');
        }

        $this->accountOf((int) $cheque->company_id, $cheque->deposit_account_id, AccountType::Bank, 'deposit_account_id', $cheque->getOriginal('deposit_account_id'));

        if (Money::isNegative($cheque->bank_charges) || Money::cmp($cheque->bank_charges, $cheque->amount) >= 0) {
            throw new BusinessRuleException('Bank charges must be less than the cheque amount.', 'bank_charges');
        }

        $chequeDate = Carbon::parse($cheque->cheque_date)->startOfDay();
        $date = Carbon::parse($cheque->date)->startOfDay();

        if ($date->lt($chequeDate)) {
            throw new BusinessRuleException('The cheque date cannot be after the deposit date ('.$date->format('d M Y').').', 'cheque_date');
        }

        $expiry = Cheque::expiryFor($chequeDate);
        if ($date->gt($expiry)) {
            throw new BusinessRuleException('This cheque expired on '.$expiry->format('d M Y').' (6 months after its date) and cannot be deposited.', 'cheque_date');
        }

        // The taxes already taken from it still have to fit (those with a rate follow the new amount).
        if ($cheque->exists) {
            $taxes = $cheque->taxes()->get()->map(fn (PaymentTax $t) => $t->rate !== null ? Money::percent($cheque->amount, $t->rate) : $t->amount);
            if ($taxes->isNotEmpty()) {
                $this->assertTaxesFit($cheque, Money::add('0', ...$taxes->all()), 'amount');
            }
        }

        return $cheque;
    }

    /** Bank charges and taxes together must leave something of the cheque. */
    private function assertTaxesFit(Cheque $cheque, string $taxTotal, string $field = 'taxes'): void
    {
        if (Money::cmp($taxTotal, $cheque->netDeposit()) >= 0) {
            throw new BusinessRuleException('The taxes ('.money($taxTotal).') must be less than what the cheque left in the bank ('.money($cheque->netDeposit()).').', $field);
        }
    }
}
