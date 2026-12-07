<?php

namespace App\Services;

use App\Enums\PaymentMethod;
use App\Models\Account;
use App\Models\Cheque;
use App\Models\DealClosing;
use App\Models\Department;
use App\Models\OpeningBalance;
use App\Models\Payment;
use App\Models\TaxPayment;
use App\Models\Transaction;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * What a department's own login sees: its ledger in the Balance Sheet layout
 * (cheques − payments = remaining), across all companies together.
 *
 * Built on the same journal lines as the admin's Balance Sheet (StatementService 'balance-sheet'),
 * so the figures always agree. Each line is described from its cheque / payment, never from the
 * journal text, so the department never sees which of the admin's companies was used or the
 * supplier, agent or profit behind it. It does see the cheque details, the bank or cash the money
 * went into / came out of, the reference and the notes.
 */
class DepartmentPortal
{
    public function __construct(private StatementService $statements) {}

    /**
     * @return array{department: Department, from: ?Carbon, to: Carbon, opening: string, rows: list<array<string, mixed>>,
     *               totals: array{cheques: string, payments: string}, closing: string, generatedAt: Carbon}
     */
    public function ledger(Department $department, ?string $from = null, ?string $to = null): array
    {
        $s = $this->statements->build('balance-sheet', $department->id, null, $from, $to);

        $transactions = Transaction::query()->whereIn('id', array_column($s['rows'], 'id'))->get()->keyBy('id');
        $transactions->loadMorph('source', [
            Cheque::class => ['depositAccount'],
            Payment::class => ['account', 'goodsHead', 'goodsItem.unit'],
            TaxPayment::class => ['account', 'cheque', 'tax'],
        ]);

        $hidden = self::hiddenNames();
        $rows = [];
        $cheques = '0.00';
        $payments = '0.00';
        $taxes = '0.00';
        foreach ($s['rows'] as $r) {
            $t = $transactions->get($r['id']);
            $row = self::scrub($this->describe($t, $t?->source), $hidden) + [
                'id' => $r['id'],
                'date' => $r['date'],
                // From the department's side: cheques add to what remains, payments take from it.
                'cheque' => $r['credit'],
                'payment' => $r['debit'],
                'remaining' => $r['balance'],
            ];
            if ($row['kind'] === 'cheque') {
                $cheques = Money::add($cheques, Money::sub($r['credit'] ?? '0', $r['debit'] ?? '0'));
            } elseif ($row['kind'] === 'payment') {
                $payments = Money::add($payments, Money::sub($r['debit'] ?? '0', $r['credit'] ?? '0'));
            } elseif ($row['kind'] === 'tax') {
                $taxes = Money::add($taxes, Money::sub($r['debit'] ?? '0', $r['credit'] ?? '0'));
            }
            $rows[] = $row;
        }

        return [
            'department' => $department,
            'from' => $s['from'],
            'to' => $s['to'],
            'opening' => $s['opening'],
            'rows' => $rows,
            'totals' => ['cheques' => $cheques, 'payments' => $payments, 'taxes' => $taxes, 'cheque' => $s['totals']['credit'], 'payment' => $s['totals']['debit']],
            'counts' => [
                'cheques' => count(array_filter($rows, fn ($r) => $r['kind'] === 'cheque')),
                'payments' => count(array_filter($rows, fn ($r) => $r['kind'] === 'payment')),
                'taxes' => count(array_filter($rows, fn ($r) => $r['kind'] === 'tax')),
            ],
            'closing' => $s['closing'],
            'generatedAt' => now(),
        ];
    }

    /** The department's home screen: all-time totals, this month, and the latest entries. */
    public function dashboard(Department $department, int $latest = 10): array
    {
        $all = $this->ledger($department);
        $month = $this->ledger($department, now()->startOfMonth()->toDateString());

        return [
            'department' => $department,
            'remaining' => $all['closing'],
            'cheques' => $all['totals']['cheques'],
            'payments' => $all['totals']['payments'],
            'taxes' => $all['totals']['taxes'],
            'counts' => $all['counts'],
            'month' => ['cheques' => $month['totals']['cheques'], 'payments' => $month['totals']['payments'], 'taxes' => $month['totals']['taxes'], 'counts' => $month['counts']],
            'latest' => array_slice(array_reverse($all['rows']), 0, $latest),
            'lastEntry' => $all['rows'] ? end($all['rows'])['date'] : null,
        ];
    }

    /** Type, particulars, cheque details, bank / cash, reference and notes for one ledger line. */
    private function describe(?Transaction $t, mixed $source): array
    {
        $row = [
            'kind' => 'other', 'type' => 'Entry', 'particulars' => '',
            'cheque_number' => null, 'issuing_branch' => null, 'cheque_date' => null,
            'account' => null, 'reference' => $t?->reference, 'notes' => $t?->notes,
        ];

        return match (true) {
            // A govt tax paid for the department (Pay Tax), maybe against one of its cheques.
            $source instanceof TaxPayment => array_merge($row, [
                'kind' => 'tax',
                'type' => 'Tax paid',
                'particulars' => ($source->tax?->name ?? 'Tax').' — invoice #'.$source->invoice_number
                    .($source->cheque ? ' (govt cheque #'.$source->cheque->cheque_number.')' : ''),
                'cheque_number' => $source->cheque?->cheque_number,
                'account' => self::accountName($source->account),
                'reference' => $source->invoice_number,
                'notes' => $source->notes,
            ]),
            $source instanceof Cheque => array_merge($row, [
                'kind' => 'cheque',
                'type' => 'Cheque received',
                'particulars' => 'Govt cheque #'.$source->cheque_number,
                'cheque_number' => $source->cheque_number,
                'issuing_branch' => $source->issuing_branch,
                'cheque_date' => $source->cheque_date,
                'account' => self::accountName($source->depositAccount),
                'reference' => $source->deposit_reference ?: $t->reference,
                'notes' => $source->notes,
            ]),
            $source instanceof Payment => array_merge($row, [
                'kind' => 'payment',
                'type' => match ($source->method) {
                    PaymentMethod::Cash => 'Cash given',
                    PaymentMethod::BankTransfer => 'Bank transfer',
                    PaymentMethod::Goods => 'Goods supplied',
                },
                'particulars' => match ($source->method) {
                    PaymentMethod::Cash => 'Cash given'.($source->received_by ? ' — received by '.$source->received_by : ''),
                    PaymentMethod::BankTransfer => 'Bank transfer',
                    PaymentMethod::Goods => collect([
                        $source->goodsLabel(),
                        $source->item_description ? Str::limit($source->item_description, 120) : null,
                        Payment::quantityLine($source->quantity, $source->unit_price, $source->unitName()),
                    ])->filter()->implode(' — ') ?: 'Goods',
                },
                // Goods bought on credit have not been paid from a bank or cash yet.
                'account' => $source->method === PaymentMethod::Goods && $source->on_credit ? null : self::accountName($source->account),
                'reference' => $source->reference,
                'notes' => $source->notes,
            ]),
            $source instanceof OpeningBalance => array_merge($row, ['kind' => 'opening', 'type' => 'Opening balance', 'particulars' => 'Opening balance', 'notes' => $source->notes]),
            $source instanceof DealClosing => array_merge($row, ['kind' => 'settled', 'type' => 'Balance settled', 'particulars' => 'Balance settled', 'notes' => null]),
            default => $row,
        };
    }

    /**
     * "HBL ··1234" (the bank and the last 4 digits of the account number) or "Cash". Never the
     * account's own name: admins often name accounts after the company ("Al-Noor HBL").
     */
    public static function accountName(?Account $account): ?string
    {
        if (! $account) {
            return null;
        }
        if ($account->isCash()) {
            return 'Cash';
        }
        $digits = preg_replace('/\D/', '', (string) $account->account_number);

        return trim(($account->bank_name ?: 'Bank').($digits !== '' ? ' ··'.substr($digits, -4) : ''));
    }

    /** The admin's company and agent names, longest first: removed from anything a department sees. */
    public static function hiddenNames(): array
    {
        return \App\Models\Company::withTrashed()->pluck('name')
            ->merge(\App\Models\User::where('role', \App\Enums\UserRole::Agent)->pluck('name'))
            ->map(fn ($n) => trim((string) $n))->filter(fn ($n) => mb_strlen($n) >= 3)
            ->unique()->sortByDesc(fn ($n) => mb_strlen($n))->values()->all();
    }

    /** Take company / agent names out of the free text of one line (they can turn up in notes or references). */
    public static function scrub(array $row, array $names): array
    {
        if (! $names) {
            return $row;
        }
        foreach (['particulars', 'account', 'reference', 'notes', 'issuing_branch'] as $key) {
            if (! is_string($row[$key] ?? null) || $row[$key] === '') {
                continue;
            }
            $clean = str_ireplace($names, '', $row[$key]);
            if ($clean !== $row[$key]) {
                $clean = trim(preg_replace(['/\(\s*\)/', '/\s{2,}/'], ['', ' '], $clean), " \t-—–·,:;|/");
                $row[$key] = $clean === '' ? null : $clean;
            }
        }

        return $row;
    }
}
