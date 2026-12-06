<?php

namespace App\Services;

use App\Enums\LedgerAccount;
use App\Enums\TransactionStatus;
use App\Enums\TransactionType;
use App\Models\Account;
use App\Models\Company;
use App\Models\Department;
use App\Models\JournalLedgerEntry;
use App\Models\Supplier;
use App\Enums\UserRole;
use App\Models\Transaction;
use App\Models\User;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * Running-balance statements built from the posted journal:
 *
 *   account     a bank account or cash in hand (cash statement): money in / out
 *   department  customer ledger: spent for them / cheques received, optionally for one company
 *   balance-sheet  the same lines as the Balance Sheet report shows them: cheques − payments = remaining
 *   supplier    supplier ledger: purchased / paid, optionally for one company
 *   company     everything one company did, with its total cash + bank balance
 *   agent       agent ledger: advances (and opening amounts) / returns across all the agent's
 *               accounts; the balance is what the agent owes, optionally for one company
 *
 * $companyId: null = all, a company id, or Balances::NONE (0) = no company (what the admin's
 * cash pot paid for: department and supplier ledgers).
 */
class StatementService
{
    public const KINDS = ['account', 'department', 'balance-sheet', 'supplier', 'company', 'agent'];

    public function subject(string $kind, int $id): Account|Department|Supplier|Company|User
    {
        return match ($kind) {
            'account' => Account::withTrashed()->with(['company', 'agent'])->findOrFail($id),
            'department', 'balance-sheet' => Department::findOrFail($id),
            'supplier' => Supplier::findOrFail($id),
            'company' => Company::withTrashed()->findOrFail($id),
            'agent' => User::where('role', UserRole::Agent)->findOrFail($id),
        };
    }

    /** May this user see this statement? Admins see all; an agent only their own ledger and accounts. */
    public static function canView(User $user, string $kind, int $id): bool
    {
        if ($user->isAdmin()) {
            return true;
        }

        return match ($kind) {
            'agent' => $id === $user->id,
            'account' => Account::withTrashed()->whereKey($id)->where('agent_id', $user->id)->exists(),
            default => false,
        };
    }

    public function build(string $kind, int $id, ?int $companyId = null, ?string $from = null, ?string $to = null): array
    {
        abort_unless(in_array($kind, self::KINDS, true), 404);

        $subject = $this->subject($kind, $id);
        $from = $from ? Carbon::parse($from)->startOfDay() : null;
        $to = $to ? Carbon::parse($to)->endOfDay() : now()->endOfDay();
        $company = $kind === 'company' ? $subject : (($kind === 'account' ? $subject->company : null) ?? ($companyId ? Company::withTrashed()->find($companyId) : null));
        // Agents' accounts hold several companies' money: their statements can be narrowed to one.
        // (The admin's cash belongs to no company.)
        $sharedCash = $kind === 'account' && $subject->isAgentAccount();
        $agentAccountIds = $kind === 'agent' ? Account::withTrashed()->where('agent_id', $id)->pluck('id') : collect();

        $meta = match ($kind) {
            'account' => [
                'title' => $subject->isCash() ? 'Cash Statement' : 'Bank Statement',
                'name' => $subject->isAgentAccount() ? $subject->label() : $subject->shortLabel(),
                'debit' => 'Money in', 'credit' => 'Money out', 'balance' => 'Balance', 'sign' => 1,
                'note' => null,
                'filter' => fn (Builder $q) => $q->whereIn('journal_ledger_entries.ledger_account', [LedgerAccount::Money->value, LedgerAccount::Agent->value])
                    ->where('journal_ledger_entries.account_id', $id)
                    ->when($sharedCash && $companyId, fn ($q) => Balances::forCompany($q, $companyId)),
            ],
            'department' => [
                'title' => 'Department Ledger',
                'name' => $subject->name,
                'debit' => 'Spent for them', 'credit' => 'Cheques received', 'balance' => 'Balance', 'sign' => 1,
                'note' => 'Positive balance = the department owes you. Negative = cheques received ahead of spending (you hold their money).',
                'filter' => fn (Builder $q) => $q->where('journal_ledger_entries.ledger_account', LedgerAccount::Department->value)
                    ->where('journal_ledger_entries.department_id', $id)
                    ->tap(fn ($q) => Balances::forCompany($q, $companyId)),
            ],
            'balance-sheet' => [
                'title' => 'Department Balance Sheet',
                'name' => $subject->name,
                'debit' => 'Payments', 'credit' => 'Cheques', 'balance' => 'Remaining', 'sign' => -1,
                'note' => 'Remaining = cheques received − payments made for the department. Below zero: more was paid than their cheques (the department owes you).',
                'filter' => fn (Builder $q) => $q->where('journal_ledger_entries.ledger_account', LedgerAccount::Department->value)
                    ->where('journal_ledger_entries.department_id', $id)
                    ->tap(fn ($q) => Balances::forCompany($q, $companyId)),
            ],
            'supplier' => [
                'title' => 'Supplier Ledger',
                'name' => $subject->name,
                'debit' => 'Paid', 'credit' => 'Purchased', 'balance' => 'You owe', 'sign' => -1,
                'note' => null,
                'filter' => fn (Builder $q) => $q->where('journal_ledger_entries.ledger_account', LedgerAccount::Supplier->value)
                    ->where('journal_ledger_entries.supplier_id', $id)
                    ->tap(fn ($q) => Balances::forCompany($q, $companyId)),
            ],
            'agent' => [
                'title' => 'Agent Ledger',
                'name' => $subject->name,
                'debit' => 'Given to agent', 'credit' => 'Returned / spent', 'balance' => 'Agent owes', 'sign' => 1,
                'note' => 'Advances and opening amounts the agent holds, less what they returned or paid to departments, across all their accounts. Below zero: the company owes the agent.',
                'filter' => fn (Builder $q) => $q->where('journal_ledger_entries.ledger_account', LedgerAccount::Agent->value)
                    ->whereIn('journal_ledger_entries.account_id', $agentAccountIds)
                    ->tap(fn ($q) => Balances::forCompany($q, $companyId)),
            ],
            'company' => [
                'title' => 'Company Ledger',
                'name' => $subject->name,
                'debit' => 'Money in', 'credit' => 'Money out', 'balance' => 'Cash + bank', 'sign' => 1,
                'note' => 'Every transaction of the company. Rows without money in or out (goods on credit, deal closings) change other balances, not cash or bank.',
                'filter' => fn (Builder $q) => $q->where('journal_ledger_entries.ledger_account', LedgerAccount::Money->value)
                    ->where('journal_ledger_entries.company_id', $id),
            ],
        };

        $lines = fn () => $meta['filter'](JournalLedgerEntry::posted());

        $opening = '0.00';
        if ($from) {
            $before = $lines()->where('transactions.date', '<', $from->toDateString())
                ->selectRaw('COALESCE(SUM(debit), 0) as dr, COALESCE(SUM(credit), 0) as cr')->first();
            $opening = $this->signed(Money::sub($before->dr, $before->cr), $meta['sign']);
        }

        $period = $lines()
            ->when($from, fn ($q) => $q->where('transactions.date', '>=', $from->toDateString()))
            ->where('transactions.date', '<=', $to->toDateString())
            ->get(['journal_ledger_entries.transaction_id', 'journal_ledger_entries.company_id as line_company_id', 'debit', 'credit'])
            ->groupBy('transaction_id');

        // The company ledger also lists transactions that moved no money.
        $txIds = $kind === 'company'
            ? Transaction::query()->posted()
                ->whereHas('entries', fn ($q) => $q->where('company_id', $id))
                ->when($from, fn ($q) => $q->whereDate('date', '>=', $from->toDateString()))
                ->whereDate('date', '<=', $to->toDateString())
                ->pluck('id')
            : $period->keys();

        $transactions = Transaction::query()
            ->whereIn('id', $txIds)
            ->with(['company', 'counterpartyCompany', 'department', 'supplier'])
            ->orderBy('date')->orderBy('id')
            ->get();

        $balance = $opening;
        $totals = ['debit' => '0.00', 'credit' => '0.00'];
        $rows = [];
        $companyNames = Company::withTrashed()->pluck('name', 'id');

        foreach ($transactions as $t) {
            $txLines = $period->get($t->id, collect());
            $debit = Money::add(...$txLines->pluck('debit')->all());
            $credit = Money::add(...$txLines->pluck('credit')->all());
            $balance = Money::add($balance, $this->signed(Money::sub($debit, $credit), $meta['sign']));
            $totals['debit'] = Money::add($totals['debit'], $debit);
            $totals['credit'] = Money::add($totals['credit'], $credit);

            $lineCompany = $txLines->isNotEmpty() ? $txLines->first()->line_company_id : $t->company_id;

            $rows[] = [
                'id' => $t->id,
                'date' => $t->date,
                'type' => $t->type,
                'description' => $t->description,
                'reference' => $t->reference,
                'notes' => $t->notes,
                'company' => $lineCompany ? ($companyNames[$lineCompany] ?? null) : 'No company (cash)',
                'amount' => $t->amount,
                'debit' => Money::isZero($debit) ? null : $debit,
                'credit' => Money::isZero($credit) ? null : $credit,
                'balance' => $balance,
            ];
        }

        return [
            'kind' => $kind,
            'subject' => $subject,
            'company' => $company,
            'noCompany' => $companyId === Balances::NONE,
            'title' => $meta['title'],
            'name' => $meta['name'],
            'labels' => ['debit' => $meta['debit'], 'credit' => $meta['credit'], 'balance' => $meta['balance']],
            'note' => $meta['note'],
            'showCompany' => (in_array($kind, ['department', 'balance-sheet', 'supplier', 'agent'], true) || $sharedCash) && $companyId === null,
            'companyFilter' => in_array($kind, ['department', 'balance-sheet', 'supplier', 'agent'], true) || $sharedCash,
            'showAmount' => $kind === 'company',
            'from' => $from,
            'to' => $to,
            'opening' => $opening,
            'rows' => $rows,
            'totals' => $totals,
            'closing' => $balance,
            'generatedAt' => now(),
        ];
    }

    private function signed(string $value, int $sign): string
    {
        return $sign < 0 ? Money::sub(0, $value) : $value;
    }
}
