<?php

namespace App\Support;

use App\Models\Account;
use App\Models\Company;
use Illuminate\Validation\Rule;

/**
 * Form validation for the four batch Transfer pages (Transfer Forms in the sidebar). Each page is
 * one kind of transfer; the white card (batch fields) stays filled from one row to the next, the
 * blue card (item fields) clears after each "Add to table".
 *
 *  own           Cash & Bank:            date, from account        → to account (same company, or the admin's cash)
 *  intercompany  Between Companies:      date, from company + bank → to company + bank
 *  advance       Advance to Agent:       date, company, from account → agent account
 *  return        Return from Agent:      date, company, receiving account ← agent account
 */
class TransferRules
{
    public const MODES = ['own', 'intercompany', 'advance', 'return'];

    /** Every field a table row carries. */
    public const FIELDS = ['date', 'from_company_id', 'from_account_id', 'to_company_id', 'to_account_id', 'amount', 'reference', 'notes'];

    private const BATCH = [
        'own' => ['date', 'from_account_id'],
        'intercompany' => ['date', 'from_company_id', 'from_account_id'],
        'advance' => ['date', 'from_company_id', 'from_account_id'],
        'return' => ['date', 'from_company_id', 'to_account_id'],
    ];

    /** Page titles (sidebar, page header). */
    public const TITLES = [
        'own' => 'Cash & Bank',
        'intercompany' => 'Between Companies',
        'advance' => 'Advance to Agent',
        'return' => 'Return from Agent',
    ];

    public static function batchFields(string $mode): array
    {
        return self::BATCH[$mode];
    }

    public static function itemFields(string $mode): array
    {
        return array_values(array_diff(self::FIELDS, self::BATCH[$mode]));
    }

    /** @return array<string, mixed> */
    public static function rules(string $mode): array
    {
        return [
            'date' => ['required', 'date', 'before_or_equal:today'],
            'from_company_id' => [Rule::requiredIf($mode !== 'own'), 'nullable', 'integer', 'exists:companies,id'],
            'to_company_id' => $mode === 'intercompany'
                ? ['required', 'integer', 'exists:companies,id', 'different:from_company_id']
                : ['nullable'],
            'from_account_id' => ['required', 'integer', 'exists:accounts,id'],
            'to_account_id' => ['required', 'integer', 'exists:accounts,id', 'different:from_account_id'],
            'amount' => ['required', 'numeric', 'gt:0', 'max:9999999999999'],
            'reference' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }

    /** @return array<string, string> */
    public static function messages(string $mode): array
    {
        return [
            'from_company_id.required' => match ($mode) {
                'advance' => 'Choose the company giving the advance.',
                'return' => 'Choose the company the money goes back to.',
                default => 'Choose the company sending the money.',
            },
            'to_company_id.required' => 'Choose the company receiving the money.',
            'to_company_id.different' => 'Choose a different company to receive the money.',
            'from_account_id.required' => $mode === 'return' ? 'Choose the agent account the money comes from.' : 'Choose the account the money leaves.',
            'to_account_id.required' => match ($mode) {
                'advance' => 'Choose the agent account the money goes to.',
                'return' => 'Choose the account that receives the money.',
                default => 'Choose the account the money goes to.',
            },
            'to_account_id.different' => 'Choose two different accounts.',
        ];
    }

    /** @return array<string, string> */
    public static function attributes(): array
    {
        return [
            'from_company_id' => 'company',
            'to_company_id' => 'receiving company',
            'from_account_id' => 'from account',
            'to_account_id' => 'to account',
        ];
    }

    /**
     * What makes a valid row the wrong kind for its page (e.g. a bank of another company on the
     * Cash & Bank page): [field, message], or null when it fits.
     */
    public static function problem(string $mode, array $row): ?array
    {
        $from = Account::find($row['from_account_id'] ?? null);
        $to = Account::find($row['to_account_id'] ?? null);
        if (! $from || ! $to) {
            return null; // the rules already say so
        }

        $companyName = fn ($id) => Company::withTrashed()->find($id)?->name ?? 'that company';

        switch ($mode) {
            case 'own':
                if ($from->isAgentAccount()) {
                    return ['from_account_id', 'That is an agent’s account: use Return from Agent.'];
                }
                if ($to->isAgentAccount()) {
                    return ['to_account_id', 'That is an agent’s account: use Advance to Agent.'];
                }
                if ($from->company_id && $to->company_id && (int) $from->company_id !== (int) $to->company_id) {
                    return ['to_account_id', 'That bank belongs to another company: use Between Companies.'];
                }
                break;

            case 'intercompany':
                if ($from->isAgentAccount() || $from->isCash() || (int) $from->company_id !== (int) $row['from_company_id']) {
                    return ['from_account_id', 'Choose a bank of '.$companyName($row['from_company_id']).'.'];
                }
                if ($to->isAgentAccount() || $to->isCash() || (int) $to->company_id !== (int) $row['to_company_id']) {
                    return ['to_account_id', 'Choose a bank of '.$companyName($row['to_company_id']).'.'];
                }
                break;

            case 'advance':
                if ($from->isAgentAccount()) {
                    return ['from_account_id', 'Choose a bank of the company or the admin cash in hand.'];
                }
                if (! $to->isAgentAccount()) {
                    return ['to_account_id', 'Choose one of an agent’s accounts.'];
                }
                break;

            case 'return':
                if (! $from->isAgentAccount()) {
                    return ['from_account_id', 'Choose one of an agent’s accounts.'];
                }
                if ($to->isAgentAccount()) {
                    return ['to_account_id', 'Choose a bank of the company or the admin cash in hand.'];
                }
                break;
        }

        return null;
    }
}
