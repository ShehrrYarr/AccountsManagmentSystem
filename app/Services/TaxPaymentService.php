<?php

namespace App\Services;

use App\Enums\AccountType;
use App\Exceptions\BusinessRuleException;
use App\Models\Account;
use App\Models\Cheque;
use App\Models\Company;
use App\Models\Department;
use App\Models\Tax;
use App\Models\TaxPayment;
use App\Models\User;
use App\Services\Concerns\ChecksDocuments;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;

/**
 * Govt taxes paid for departments (the Pay Tax page). The admin pays from a company bank; an
 * agent from one of their own banks, naming the company whose money they used. Each needs a tax,
 * an amount and an invoice number that no other tax payment uses; it may name one of the
 * department's cheques from the same company.
 */
class TaxPaymentService
{
    use ChecksDocuments;

    public const FIELDS = ['date', 'company_id', 'account_id', 'department_id', 'cheque_id', 'tax_id', 'amount', 'invoice_number', 'notes'];

    public function __construct(private LedgerService $ledger) {}

    public function save(?TaxPayment $payment, array $data, ?User $by = null): TaxPayment
    {
        return $this->ledger->record($this->prepare($payment, $data, $by));
    }

    /**
     * Save several new tax payments all-or-nothing. A failing row is reported as a
     * BusinessRuleException whose field is "rows.<index>".
     *
     * @return array<int, TaxPayment>
     */
    public function saveMany(array $rows, ?User $by = null): array
    {
        return $this->ledger->batch(function () use ($rows, $by) {
            $saved = [];
            $invoices = [];
            foreach (array_values($rows) as $i => $row) {
                try {
                    $invoice = mb_strtolower(trim((string) ($row['invoice_number'] ?? '')));
                    if ($invoice !== '' && isset($invoices[$invoice])) {
                        throw new BusinessRuleException('Invoice #'.trim($row['invoice_number']).' is already in row '.($invoices[$invoice] + 1).'.', 'invoice_number');
                    }
                    $invoices[$invoice] = $i;
                    $saved[] = $this->save(null, $row, $by);
                } catch (BusinessRuleException $e) {
                    throw new BusinessRuleException($e->getMessage(), "rows.{$i}");
                }
            }

            return $saved;
        });
    }

    /** Every check a save would run, without saving (before "Add to table" or an agent's edit request). */
    public function check(array $data, ?TaxPayment $payment = null, ?User $by = null): TaxPayment
    {
        return $this->prepare($payment ? clone $payment : null, $data, $by);
    }

    public function delete(TaxPayment $payment): void
    {
        $this->ledger->remove($payment);
    }

    private function prepare(?TaxPayment $payment, array $data, ?User $by): TaxPayment
    {
        $by ??= auth()->user();
        $payment ??= new TaxPayment(['created_by' => $by?->id]);
        $keepAccount = $payment->getOriginal('account_id');
        $keepTax = $payment->getOriginal('tax_id');

        $fields = Arr::only($data, self::FIELDS);
        foreach (['cheque_id', 'notes'] as $optional) {
            if (array_key_exists($optional, $fields) && blank($fields[$optional])) {
                $fields[$optional] = null;
            }
        }
        $payment->fill($fields);

        if (blank($payment->date)) {
            throw new BusinessRuleException('Choose the date.', 'date');
        }
        if (Carbon::parse($payment->date)->isAfter(today())) {
            throw new BusinessRuleException('The date cannot be in the future.', 'date');
        }
        if (! $payment->company_id || ! Company::whereKey($payment->company_id)->exists()) {
            throw new BusinessRuleException('Choose the company.', 'company_id');
        }
        if (! $payment->department_id || ! Department::whereKey($payment->department_id)->exists()) {
            throw new BusinessRuleException('Choose the department.', 'department_id');
        }

        // Where the money came from: an agent's own bank (the agent pays), else a bank of the company.
        $account = $payment->account_id ? Account::find($payment->account_id) : null;
        if (($by && ! $by->isAdmin()) || $account?->isAgentAccount()) {
            if (! $account?->isAgentAccount() || $account->type !== AccountType::Bank) {
                throw new BusinessRuleException('Choose your bank account the tax was paid from.', 'account_id');
            }
            if ($by && ! $by->isAdmin() && (int) $account->agent_id !== $by->id) {
                throw new BusinessRuleException('Choose one of your own bank accounts.', 'account_id');
            }
            if (! $account->is_active && $account->id !== $keepAccount) {
                throw new BusinessRuleException("{$account->shortLabel()} is inactive.", 'account_id');
            }
        } else {
            $this->accountOf((int) $payment->company_id, $payment->account_id, AccountType::Bank, 'account_id', $keepAccount);
        }

        $tax = $payment->tax_id ? Tax::find($payment->tax_id) : null;
        if (! $tax) {
            throw new BusinessRuleException('Choose the tax.', 'tax_id');
        }
        if (! $tax->is_active && (int) $tax->id !== (int) $keepTax) {
            throw new BusinessRuleException("{$tax->name} is turned off.", 'tax_id');
        }

        $payment->amount = $this->positiveAmount($payment->amount);

        $payment->invoice_number = trim((string) $payment->invoice_number);
        if ($payment->invoice_number === '') {
            throw new BusinessRuleException('Enter the invoice number.', 'invoice_number');
        }
        $used = TaxPayment::where('invoice_number', $payment->invoice_number)
            ->when($payment->exists, fn ($q) => $q->whereKeyNot($payment->getKey()))
            ->first();
        if ($used) {
            throw new BusinessRuleException("Invoice #{$payment->invoice_number} is already entered (".$used->date->format('d M Y').', '.money($used->amount).').', 'invoice_number');
        }

        if ($payment->cheque_id) {
            $cheque = ($by ? Cheque::visibleTo($by) : Cheque::query())->find($payment->cheque_id);
            if (! $cheque || (int) $cheque->department_id !== (int) $payment->department_id || (int) $cheque->company_id !== (int) $payment->company_id) {
                throw new BusinessRuleException('Choose a cheque of this department and company, or none.', 'cheque_id');
            }
        }

        $payment->notes = filled($payment->notes) ? trim($payment->notes) : null;

        return $payment;
    }
}
