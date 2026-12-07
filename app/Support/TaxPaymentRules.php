<?php

namespace App\Support;

/**
 * Form validation for Pay Tax (govt taxes paid for a department), shared by the batch page, its
 * final re-check of every table row and the edit pop-up.
 */
class TaxPaymentRules
{
    /** Fields that stay the same from one tax to the next. */
    public const BATCH_FIELDS = ['date', 'company_id', 'account_id', 'department_id'];

    /** Cleared after each "Add to table". */
    public const ITEM_FIELDS = ['tax_id', 'amount', 'invoice_number', 'cheque_id', 'notes'];

    /** @return array<string, mixed> */
    public static function rules(): array
    {
        return [
            'date' => ['required', 'date', 'before_or_equal:today'],
            'company_id' => ['required', 'integer', 'exists:companies,id'],
            'account_id' => ['required', 'integer', 'exists:accounts,id'],
            'department_id' => ['required', 'integer', 'exists:departments,id'],
            'tax_id' => ['required', 'integer', 'exists:taxes,id'],
            'amount' => ['required', 'numeric', 'gt:0', 'max:9999999999999'],
            'invoice_number' => ['required', 'string', 'max:100'],
            'cheque_id' => ['nullable', 'integer', 'exists:cheques,id'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }

    /** @return array<string, string> */
    public static function messages(): array
    {
        return [
            'date.before_or_equal' => 'The date cannot be in the future.',
            'company_id.required' => 'Choose the company.',
            'account_id.required' => 'Choose the bank the tax was paid from.',
            'department_id.required' => 'Choose the department.',
            'tax_id.required' => 'Choose the tax.',
            'amount.gt' => 'The amount must be more than 0.',
            'invoice_number.required' => 'Enter the invoice number.',
        ];
    }

    /** @return array<string, string> */
    public static function attributes(): array
    {
        return ['company_id' => 'company', 'account_id' => 'bank', 'department_id' => 'department', 'tax_id' => 'tax', 'invoice_number' => 'invoice number', 'cheque_id' => 'cheque'];
    }
}
