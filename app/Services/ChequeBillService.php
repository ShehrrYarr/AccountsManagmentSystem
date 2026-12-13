<?php

namespace App\Services;

use App\Exceptions\BusinessRuleException;
use App\Models\Cheque;
use App\Models\ChequeTax;
use App\Models\Tax;
use App\Models\User;
use App\Support\Money;

/**
 * The bill's figures on a govt cheque, typed straight into the Govt Cheques table: rate amount,
 * GST and one amount per tax. A record only: no balances or ledgers change, and the cheque
 * amount is left as it is. The admin and agents (on the cheques they can see) save directly.
 * An empty value clears the figure.
 *
 * The tax columns are picked from the Taxes list with "+ Tax" (admin or agent) and shared by
 * everyone; × takes one off again, but only while no cheque has an amount in it.
 */
class ChequeBillService
{
    public const FIELDS = ['rate_amount' => 'Rate amount', 'gst' => 'GST'];

    /** Set the rate amount or the GST. */
    public function setFigure(Cheque $cheque, string $field, ?string $value, User $by): Cheque
    {
        if (! array_key_exists($field, self::FIELDS)) {
            throw new BusinessRuleException('That column cannot be changed here.');
        }
        $this->check($cheque, $by);
        $cheque->update([$field => $this->amount($value, self::FIELDS[$field])]);

        return $cheque;
    }

    /** Set (or clear, with an empty value) one tax's amount on the cheque. */
    public function setTax(Cheque $cheque, Tax $tax, ?string $value, User $by): ?ChequeTax
    {
        $this->check($cheque, $by);
        $amount = $this->amount($value, $tax->name);
        $line = $cheque->chequeTaxes()->where('tax_id', $tax->id)->first();

        if ($amount === null) {
            $line?->delete();

            return null;
        }
        if (! $line && ! $tax->is_active) {
            throw new BusinessRuleException("{$tax->name} is turned off. Turn it on in Taxes to use it.");
        }
        if (! $line && ! $tax->on_cheques) {
            throw new BusinessRuleException("{$tax->name} is not a column. Add it with + Tax first.");
        }
        $line ??= new ChequeTax(['cheque_id' => $cheque->id, 'tax_id' => $tax->id]);
        $line->amount = $amount;
        $line->save();

        return $line;
    }

    /** "+ Tax": show a tax from the Taxes list as a column. */
    public function addColumn(Tax $tax): Tax
    {
        if (! $tax->is_active) {
            throw new BusinessRuleException("{$tax->name} is turned off. Turn it on in Taxes to use it.");
        }
        if ($tax->on_cheques) {
            throw new BusinessRuleException("{$tax->name} is already a column.");
        }
        $tax->update(['on_cheques' => true]);

        return $tax;
    }

    /** ×: take a tax column off, only while no cheque (any user's) has an amount in it. */
    public function removeColumn(Tax $tax): Tax
    {
        $used = $tax->chequeTaxes()->count();
        if ($used > 0) {
            throw new BusinessRuleException("{$tax->name} has amounts on {$used} ".str('cheque')->plural($used).'. Clear them first, then remove the column.');
        }
        $tax->update(['on_cheques' => false]);

        return $tax;
    }

    private function check(Cheque $cheque, User $by): void
    {
        if (! Cheque::query()->visibleTo($by)->whereKey($cheque->id)->exists()) {
            throw new BusinessRuleException('You cannot change this cheque.');
        }
    }

    /** "1,250.5" → "1250.50"; empty → null. Zero is allowed (e.g. no GST on this bill). */
    private function amount(?string $value, string $label): ?string
    {
        $value = trim(str_replace([',', ' ', 'Rs.', 'Rs'], '', (string) $value));
        if ($value === '') {
            return null;
        }
        if (! preg_match('/^\d{1,13}(\.\d{1,2})?$/', $value)) {
            throw new BusinessRuleException("{$label}: enter an amount like 1250 or 1250.50.");
        }

        return Money::of($value);
    }
}
