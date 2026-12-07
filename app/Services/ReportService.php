<?php

namespace App\Services;

use App\Enums\LedgerAccount;
use App\Enums\PaymentMethod;
use App\Enums\TransactionType;
use App\Models\Account;
use App\Models\Cheque;
use App\Models\Company;
use App\Models\Department;
use App\Models\GoodsHead;
use App\Models\JournalLedgerEntry;
use App\Models\Payment;
use App\Models\Supplier;
use App\Models\SupplierPayment;
use App\Models\TaxPayment;
use App\Models\User;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The Reports (sidebar REPORTS): each report is a title, a few headline figures and one or more
 * tables, built the same way for the screen, print, PDF and CSV.
 *
 *   balance-sheet        per department: remaining at the start, cheques, payments, remaining
 *   cheques              Govt cheques: totals by department and company, then every cheque
 *   department-payments  totals by department, type and goods head, then every payment
 *   supplier-payments    per supplier: owed at the start, bought, paid, owed; then every payment
 *   bank-statements      per company bank (and the admin's cash): opening, in, out, closing
 *   tax-payments         govt taxes paid for departments (Pay Tax): by department and tax, then
 *                        every entry; its rows carry '_actions' (edit / delete on screen only)
 *
 * Filters: $companyId null = all, a company id, or Balances::NONE (0) = no company (what the
 * admin's cash paid for); $from / $to 'Y-m-d' (no $from = from the beginning, no $to = today).
 * Agents see the cheques, department payments and tax payments reports, limited to what they entered.
 *
 * A table: ['title', 'columns' => [['key', 'label', 'type' => text|money|int|qty|date]], 'rows' =>
 * [[key => value, '_link' => url|null]], 'totals' => [key => value]|null, 'empty' => text].
 */
class ReportService
{
    public const REPORTS = [
        'balance-sheet' => ['title' => 'Balance Sheet', 'icon' => 'ri-scales-3-line', 'agents' => false, 'noCompany' => true],
        'cheques' => ['title' => 'Govt Cheques Report', 'icon' => 'ri-bank-card-line', 'agents' => true, 'noCompany' => false],
        'department-payments' => ['title' => 'Department Payments Report', 'icon' => 'ri-hand-coin-line', 'agents' => true, 'noCompany' => true],
        'supplier-payments' => ['title' => 'Supplier Payments Report', 'icon' => 'ri-store-2-line', 'agents' => false, 'noCompany' => true],
        'bank-statements' => ['title' => 'Bank Statements', 'icon' => 'ri-file-list-3-line', 'agents' => false, 'noCompany' => false],
        'tax-payments' => ['title' => 'Tax Payments', 'icon' => 'ri-percent-line', 'agents' => true, 'noCompany' => false],
    ];

    /** The filters as the user set them, for links to a detail page. */
    private array $linkQuery = [];

    public static function canView(?User $user, string $report): bool
    {
        return isset(self::REPORTS[$report]) && $user && ($user->isAdmin() || self::REPORTS[$report]['agents']);
    }

    public function build(string $report, User $user, ?int $companyId = null, ?string $from = null, ?string $to = null): array
    {
        abort_unless(self::canView($user, $report), 403);

        $from = $from ? Carbon::parse($from)->toDateString() : null;
        $this->linkQuery = self::query($companyId, $from, $to ? Carbon::parse($to)->toDateString() : null);
        $to = Carbon::parse($to ?: now())->toDateString();

        $data = match ($report) {
            'balance-sheet' => $this->balanceSheet($companyId, $from, $to),
            'cheques' => $this->cheques($user, $companyId, $from, $to),
            'department-payments' => $this->departmentPayments($user, $companyId, $from, $to),
            'supplier-payments' => $this->supplierPayments($companyId, $from, $to),
            'bank-statements' => $this->bankStatements($companyId, $from, $to),
            'tax-payments' => $this->taxPayments($user, $companyId, $from, $to),
        };

        return $data + [
            'report' => $report,
            'title' => self::REPORTS[$report]['title'],
            'company' => $companyId === Balances::NONE ? 'No company (cash)' : ($companyId ? Company::withTrashed()->find($companyId)?->name : null),
            'from' => $from ? Carbon::parse($from) : null,
            'to' => Carbon::parse($to),
            'mine' => ! $user->isAdmin(),
            'note' => $data['note'] ?? null,
            'stats' => $data['stats'] ?? [],
            'generatedAt' => now(),
        ];
    }

    /** The query string a detail page or export carries along. */
    public static function query(?int $companyId, ?string $from, ?string $to): array
    {
        return array_filter(['company' => $companyId, 'from' => $from, 'to' => $to], fn ($v) => $v !== null && $v !== '');
    }

    // ── Balance sheet ──────────────────────────────────────────────────────────────────

    private function balanceSheet(?int $companyId, ?string $from, string $to): array
    {
        $start = $from ?? '0001-01-01';
        $cheque = TransactionType::ChequeDeposit->value;
        [$pay, $goods] = [TransactionType::DepartmentPayment->value, TransactionType::GoodsPurchase->value];
        $tax = TransactionType::Tax->value; // govt taxes paid for the department (Pay Tax)

        $sums = Balances::forCompany(JournalLedgerEntry::posted()
            ->where('journal_ledger_entries.ledger_account', LedgerAccount::Department->value), $companyId)
            ->where('transactions.date', '<=', $to)
            ->groupBy('journal_ledger_entries.department_id')
            ->selectRaw('journal_ledger_entries.department_id as id,
                SUM(CASE WHEN transactions.date < ? THEN credit - debit ELSE 0 END) as opening,
                SUM(CASE WHEN transactions.date >= ? AND transactions.type = ? THEN credit - debit ELSE 0 END) as cheques,
                SUM(CASE WHEN transactions.date >= ? AND transactions.type IN (?, ?) THEN debit - credit ELSE 0 END) as payments,
                SUM(CASE WHEN transactions.date >= ? AND transactions.type = ? THEN debit - credit ELSE 0 END) as taxes,
                SUM(CASE WHEN transactions.date >= ? AND transactions.type NOT IN (?, ?, ?, ?) THEN credit - debit ELSE 0 END) as other,
                SUM(CASE WHEN transactions.date >= ? THEN 1 ELSE 0 END) as entries',
                [$start, $start, $cheque, $start, $pay, $goods, $start, $tax, $start, $cheque, $pay, $goods, $tax, $start])
            ->get()->keyBy('id');

        $names = Department::whereIn('id', $sums->keys())->pluck('name', 'id');
        $query = $this->linkQuery;
        $rows = $sums->map(fn ($s) => [
            'name' => $names[$s->id] ?? '?',
            'opening' => Money::of($s->opening),
            'cheques' => Money::of($s->cheques),
            'payments' => Money::of($s->payments),
            'taxes' => Money::of($s->taxes),
            'other' => Money::of($s->other),
            'remaining' => Money::add($s->opening, $s->cheques, Money::sub(0, Money::add($s->payments, $s->taxes)), $s->other),
            'entries' => (int) $s->entries,
            '_link' => route('reports.balance-sheet.department', ['department' => $s->id] + $query),
        ])->reject(fn ($r) => $r['entries'] === 0 && Money::isZero($r['opening']))->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->values();

        $total = fn (string $key) => Money::add('0', ...$rows->pluck($key)->all());
        $hasOther = $rows->contains(fn ($r) => ! Money::isZero($r['other']));
        $hasTaxes = $rows->contains(fn ($r) => ! Money::isZero($r['taxes']));

        $columns = array_values(array_filter([
            ['key' => 'name', 'label' => 'Department'],
            $from ? ['key' => 'opening', 'label' => 'Remaining at start', 'type' => 'money'] : null,
            ['key' => 'cheques', 'label' => 'Cheques', 'type' => 'money'],
            ['key' => 'payments', 'label' => 'Payments', 'type' => 'money'],
            $hasTaxes ? ['key' => 'taxes', 'label' => 'Taxes', 'type' => 'money'] : null,
            $hasOther ? ['key' => 'other', 'label' => 'Closed deals / other', 'type' => 'money'] : null,
            ['key' => 'remaining', 'label' => 'Remaining balance', 'type' => 'money', 'signed' => true],
        ]));

        return [
            'stats' => [
                ['label' => 'Cheques', 'value' => $total('cheques'), 'icon' => 'ri-bank-card-line', 'color' => 'success'],
                ['label' => 'Payments', 'value' => $total('payments'), 'icon' => 'ri-hand-coin-line', 'color' => 'danger'],
                ['label' => 'Remaining balance', 'value' => $total('remaining'), 'icon' => 'ri-scales-3-line', 'color' => 'primary', 'hint' => $rows->count().' departments'],
            ],
            'sections' => [[
                'title' => 'Departments',
                'columns' => $columns,
                'rows' => $rows->all(),
                'totals' => ['name' => 'Total', 'opening' => $total('opening'), 'cheques' => $total('cheques'), 'payments' => $total('payments'), 'taxes' => $total('taxes'), 'other' => $total('other'), 'remaining' => $total('remaining')],
                'empty' => 'No department has entries in this period.',
            ]],
            'note' => 'Remaining balance = cheques received − payments made for the department − taxes paid for it. Below zero: more was paid than their cheques (the department owes you). Click a department to see all its entries.',
        ];
    }

    // ── Govt cheques ───────────────────────────────────────────────────────────────────

    private function cheques(User $user, ?int $companyId, ?string $from, string $to): array
    {
        $cheques = Cheque::query()->visibleTo($user)
            ->with(['department', 'company', 'depositAccount', 'receiver'])
            ->tap(fn ($q) => $this->forCompany($q, $companyId))
            ->tap(fn ($q) => $this->period($q, 'date', $from, $to))
            ->orderBy('date')->orderBy('id')->get();

        $group = fn (Collection $by, string $label) => $by->map(fn (Collection $c, $name) => [
            'name' => $name ?: '—',
            'count' => $c->count(),
            'amount' => Money::add('0', ...$c->pluck('amount')->all()),
            'charges' => Money::add('0', ...$c->pluck('bank_charges')->all()),
            'net' => Money::add('0', ...$c->map->netDeposit()->all()),
        ])->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->values()->all();

        $totals = [
            'count' => $cheques->count(),
            'amount' => Money::add('0', ...$cheques->pluck('amount')->all()),
            'charges' => Money::add('0', ...$cheques->pluck('bank_charges')->all()),
            'net' => Money::add('0', ...$cheques->map->netDeposit()->all()),
        ];
        $sumColumns = fn (string $label) => [
            ['key' => 'name', 'label' => $label],
            ['key' => 'count', 'label' => 'Cheques', 'type' => 'int'],
            ['key' => 'amount', 'label' => 'Amount', 'type' => 'money'],
            ['key' => 'charges', 'label' => 'Bank charges', 'type' => 'money'],
            ['key' => 'net', 'label' => 'Net deposited', 'type' => 'money'],
        ];

        return [
            'stats' => [
                ['label' => 'Cheques', 'value' => $totals['amount'], 'icon' => 'ri-bank-card-line', 'color' => 'success', 'hint' => $totals['count'].' '.str('cheque')->plural($totals['count'])],
                ['label' => 'Bank charges', 'value' => $totals['charges'], 'icon' => 'ri-scissors-cut-line', 'color' => 'warning'],
                ['label' => 'Net deposited', 'value' => $totals['net'], 'icon' => 'ri-safe-2-line', 'color' => 'primary'],
            ],
            'sections' => [
                ['title' => 'By department', 'columns' => $sumColumns('Department'), 'rows' => $group($cheques->groupBy(fn ($c) => $c->department?->name), 'Department'),
                    'totals' => ['name' => 'Total'] + $totals, 'empty' => 'No cheques in this period.'],
                ['title' => 'By company', 'columns' => $sumColumns('Company'), 'rows' => $group($cheques->groupBy(fn ($c) => $c->company?->name), 'Company'),
                    'totals' => ['name' => 'Total'] + $totals, 'empty' => 'No cheques in this period.'],
                ['title' => 'All cheques', 'columns' => [
                    ['key' => 'date', 'label' => 'Deposited', 'type' => 'date'],
                    ['key' => 'number', 'label' => 'Cheque no.'],
                    ['key' => 'cheque_date', 'label' => 'Cheque date', 'type' => 'date'],
                    ['key' => 'department', 'label' => 'Department'],
                    ['key' => 'company', 'label' => 'Company'],
                    ['key' => 'bank', 'label' => 'Deposited in'],
                    ['key' => 'by', 'label' => 'Received by'],
                    ['key' => 'amount', 'label' => 'Amount', 'type' => 'money'],
                    ['key' => 'charges', 'label' => 'Charges', 'type' => 'money'],
                    ['key' => 'net', 'label' => 'Net', 'type' => 'money'],
                ], 'rows' => $cheques->map(fn (Cheque $c) => [
                    'date' => $c->date,
                    'number' => $c->cheque_number,
                    'cheque_date' => $c->cheque_date,
                    'department' => $c->department?->name,
                    'company' => $c->company?->name,
                    'bank' => $c->depositAccount?->shortLabel(),
                    'by' => $c->receiver?->name,
                    'amount' => $c->amount,
                    'charges' => $c->bank_charges,
                    'net' => $c->netDeposit(),
                ])->all(), 'totals' => ['date' => 'Total', 'amount' => $totals['amount'], 'charges' => $totals['charges'], 'net' => $totals['net']],
                    'empty' => 'No cheques in this period.'],
            ],
        ];
    }

    // ── Department payments ───────────────────────────────────────────────────────────

    private function departmentPayments(User $user, ?int $companyId, ?string $from, string $to): array
    {
        $payments = Payment::query()->visibleTo($user)
            ->with(['department', 'company', 'account.agent', 'supplier', 'goodsHead', 'goodsItem.unit', 'taxes'])
            ->tap(fn ($q) => $this->forCompany($q, $companyId))
            ->tap(fn ($q) => $this->period($q, 'date', $from, $to))
            ->orderBy('date')->orderBy('id')->get();

        $sum = fn (Collection $c, string $key = 'amount') => Money::add('0', ...$c->pluck($key)->all());
        $taxes = fn (Collection $c) => Money::add('0', ...$c->map->taxTotal()->all());
        $group = fn (Collection $by) => $by->map(fn (Collection $c, $name) => [
            'name' => $name ?: '—', 'count' => $c->count(), 'amount' => $sum($c), 'taxes' => $taxes($c),
        ])->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->values()->all();

        $hasTaxes = $payments->contains(fn ($p) => ! Money::isZero($p->taxTotal()));
        $sumColumns = fn (string $label) => array_values(array_filter([
            ['key' => 'name', 'label' => $label],
            ['key' => 'count', 'label' => 'Payments', 'type' => 'int'],
            ['key' => 'amount', 'label' => 'Amount', 'type' => 'money'],
            $hasTaxes ? ['key' => 'taxes', 'label' => 'Taxes', 'type' => 'money'] : null,
        ]));
        $totals = ['name' => 'Total', 'count' => $payments->count(), 'amount' => $sum($payments), 'taxes' => $taxes($payments)];

        $type = fn (Payment $p) => $p->method === PaymentMethod::Goods ? ($p->on_credit ? 'Goods on credit' : 'Goods (paid)') : $p->method->label();
        $goods = $payments->where('method', PaymentMethod::Goods);

        $sections = [
            ['title' => 'By department', 'columns' => $sumColumns('Department'), 'rows' => $group($payments->groupBy(fn ($p) => $p->department?->name)), 'totals' => $totals, 'empty' => 'No payments in this period.'],
            ['title' => 'By type', 'columns' => $sumColumns('Type'), 'rows' => $group($payments->groupBy($type)), 'totals' => $totals, 'empty' => 'No payments in this period.'],
        ];
        if ($goods->isNotEmpty()) {
            $sections[] = ['title' => 'Goods by head', 'columns' => [
                ['key' => 'name', 'label' => 'Head'], ['key' => 'count', 'label' => 'Payments', 'type' => 'int'], ['key' => 'amount', 'label' => 'Amount', 'type' => 'money'],
            ], 'rows' => $group($goods->groupBy(fn ($p) => $p->goodsHead?->name ?? 'No head')),
                'totals' => ['name' => 'Total', 'count' => $goods->count(), 'amount' => $sum($goods)], 'empty' => ''];
        }
        $sections[] = ['title' => 'All payments', 'columns' => array_values(array_filter([
            ['key' => 'date', 'label' => 'Date', 'type' => 'date'],
            ['key' => 'department', 'label' => 'Department'],
            ['key' => 'company', 'label' => 'Company'],
            ['key' => 'type', 'label' => 'Type'],
            ['key' => 'from', 'label' => 'Paid from / supplier'],
            ['key' => 'what', 'label' => 'Details'],
            ['key' => 'reference', 'label' => 'Reference'],
            ['key' => 'amount', 'label' => 'Amount', 'type' => 'money'],
            $hasTaxes ? ['key' => 'taxes', 'label' => 'Taxes', 'type' => 'money'] : null,
        ])), 'rows' => $payments->map(fn (Payment $p) => [
            'date' => $p->date,
            'department' => $p->department?->name,
            'company' => $p->company?->name ?? 'No company (cash)',
            'type' => $type($p),
            'from' => $p->method === PaymentMethod::Goods ? $p->supplier?->name : ($p->account?->isAgentAccount() ? $p->account->label() : $p->account?->shortLabel()),
            'what' => $p->method === PaymentMethod::Goods
                ? trim(($p->goodsLabel() ?? $p->item_description).($p->quantity !== null ? ' · '.$p->quantityLine($p->quantity, $p->unit_price, $p->unitName()) : ''))
                : ($p->received_by ? 'Received by '.$p->received_by : null),
            'reference' => $p->reference,
            'amount' => $p->amount,
            'taxes' => $p->taxTotal(),
        ])->all(), 'totals' => ['date' => 'Total', 'amount' => $totals['amount'], 'taxes' => $totals['taxes']], 'empty' => 'No payments in this period.'];

        return [
            'stats' => array_values(array_filter([
                ['label' => 'Paid for departments', 'value' => $totals['amount'], 'icon' => 'ri-hand-coin-line', 'color' => 'danger', 'hint' => $totals['count'].' '.str('payment')->plural($totals['count'])],
                ['label' => 'Goods', 'value' => $sum($goods), 'icon' => 'ri-shopping-basket-line', 'color' => 'warning', 'hint' => $goods->count().' '.str('payment')->plural($goods->count())],
                $hasTaxes ? ['label' => 'Taxes', 'value' => $totals['taxes'], 'icon' => 'ri-percent-line', 'color' => 'info'] : null,
            ])),
            'sections' => $sections,
        ];
    }

    // ── Suppliers ──────────────────────────────────────────────────────────────────────

    private function supplierPayments(?int $companyId, ?string $from, string $to): array
    {
        $start = $from ?? '0001-01-01';
        $sums = Balances::forCompany(JournalLedgerEntry::posted()
            ->where('journal_ledger_entries.ledger_account', LedgerAccount::Supplier->value), $companyId)
            ->where('transactions.date', '<=', $to)
            ->groupBy('journal_ledger_entries.supplier_id')
            ->selectRaw('journal_ledger_entries.supplier_id as id,
                SUM(CASE WHEN transactions.date < ? THEN credit - debit ELSE 0 END) as opening,
                SUM(CASE WHEN transactions.date >= ? THEN credit ELSE 0 END) as bought,
                SUM(CASE WHEN transactions.date >= ? THEN debit ELSE 0 END) as paid', [$start, $start, $start])
            ->get();

        $names = Supplier::whereIn('id', $sums->pluck('id'))->pluck('name', 'id');
        $query = $this->linkQuery;
        $rows = $sums->map(fn ($s) => [
            'name' => $names[$s->id] ?? '?',
            'opening' => Money::of($s->opening),
            'bought' => Money::of($s->bought),
            'paid' => Money::of($s->paid),
            'owed' => Money::add($s->opening, Money::sub($s->bought, $s->paid)),
            '_link' => route('reports.supplier-payments.supplier', ['supplier' => $s->id] + $query),
        ])->reject(fn ($r) => Money::isZero($r['opening']) && Money::isZero($r['bought']) && Money::isZero($r['paid']))
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->values();
        $total = fn (string $key) => Money::add('0', ...$rows->pluck($key)->all());

        $payments = SupplierPayment::query()->with(['supplier', 'company', 'account', 'taxes'])
            ->tap(fn ($q) => $this->forCompany($q, $companyId))
            ->tap(fn ($q) => $this->period($q, 'date', $from, $to))
            ->orderBy('date')->orderBy('id')->get();
        $taxTotal = Money::add('0', ...$payments->map->taxTotal()->all());
        $hasTaxes = ! Money::isZero($taxTotal);

        return [
            'stats' => [
                ['label' => 'Goods bought', 'value' => $total('bought'), 'icon' => 'ri-shopping-cart-2-line', 'color' => 'warning'],
                ['label' => 'Paid to suppliers', 'value' => $total('paid'), 'icon' => 'ri-store-2-line', 'color' => 'success'],
                ['label' => 'Still owed', 'value' => $total('owed'), 'icon' => 'ri-scales-3-line', 'color' => 'danger', 'hint' => $rows->count().' suppliers'],
            ],
            'sections' => [
                ['title' => 'Suppliers', 'columns' => array_values(array_filter([
                    ['key' => 'name', 'label' => 'Supplier'],
                    $from ? ['key' => 'opening', 'label' => 'Owed at start', 'type' => 'money'] : null,
                    ['key' => 'bought', 'label' => 'Goods bought', 'type' => 'money'],
                    ['key' => 'paid', 'label' => 'Paid', 'type' => 'money'],
                    ['key' => 'owed', 'label' => 'Still owed', 'type' => 'money', 'signed' => true],
                ])), 'rows' => $rows->all(),
                    'totals' => ['name' => 'Total', 'opening' => $total('opening'), 'bought' => $total('bought'), 'paid' => $total('paid'), 'owed' => $total('owed')],
                    'empty' => 'No supplier has entries in this period.'],
                ['title' => 'Supplier payments', 'columns' => array_values(array_filter([
                    ['key' => 'date', 'label' => 'Date', 'type' => 'date'],
                    ['key' => 'supplier', 'label' => 'Supplier'],
                    ['key' => 'company', 'label' => 'Company'],
                    ['key' => 'from', 'label' => 'Paid from'],
                    ['key' => 'reference', 'label' => 'Reference'],
                    ['key' => 'amount', 'label' => 'Amount', 'type' => 'money'],
                    $hasTaxes ? ['key' => 'taxes', 'label' => 'Taxes', 'type' => 'money'] : null,
                ])), 'rows' => $payments->map(fn (SupplierPayment $p) => [
                    'date' => $p->date,
                    'supplier' => $p->supplier?->name,
                    'company' => $p->company?->name ?? 'No company (cash)',
                    'from' => $p->account?->shortLabel(),
                    'reference' => $p->reference,
                    'amount' => $p->amount,
                    'taxes' => $p->taxTotal(),
                ])->all(), 'totals' => ['date' => 'Total', 'amount' => Money::add('0', ...$payments->pluck('amount')->all()), 'taxes' => $taxTotal],
                    'empty' => 'No supplier payments in this period.'],
            ],
            'note' => 'Goods bought = goods taken on credit (department payments of goods). Click a supplier to see all its purchases and payments.',
        ];
    }

    // ── Bank statements ────────────────────────────────────────────────────────────────

    private function bankStatements(?int $companyId, ?string $from, string $to): array
    {
        $accounts = Account::withTrashed()->with('company')
            ->where(fn ($q) => $q->where(fn ($q) => $q->banks()->whereNotNull('company_id')->whereNull('agent_id'))
                ->when(! $companyId, fn ($q) => $q->orWhere(fn ($q) => $q->adminCashOnly())))
            ->when($companyId, fn ($q) => $q->where('company_id', $companyId))
            ->get()->keyBy('id');

        $start = $from ?? '0001-01-01';
        $sums = JournalLedgerEntry::posted()
            ->where('journal_ledger_entries.ledger_account', LedgerAccount::Money->value)
            ->whereIn('journal_ledger_entries.account_id', $accounts->keys())
            ->where('transactions.date', '<=', $to)
            ->groupBy('journal_ledger_entries.account_id')
            ->selectRaw('journal_ledger_entries.account_id as id,
                SUM(CASE WHEN transactions.date < ? THEN debit - credit ELSE 0 END) as opening,
                SUM(CASE WHEN transactions.date >= ? THEN debit ELSE 0 END) as money_in,
                SUM(CASE WHEN transactions.date >= ? THEN credit ELSE 0 END) as money_out', [$start, $start, $start])
            ->get()->keyBy('id');

        $query = array_diff_key($this->linkQuery, ['company' => 1]);
        $rows = $accounts->map(function (Account $a) use ($sums, $query) {
            $s = $sums->get($a->id);
            $opening = Money::of($s->opening ?? 0);

            return [
                'name' => $a->isAdminCash() ? 'Admin cash in hand' : $a->shortLabel(),
                'company' => $a->company?->name ?? 'No company',
                'number' => $a->account_number,
                'opening' => $opening,
                'in' => Money::of($s->money_in ?? 0),
                'out' => Money::of($s->money_out ?? 0),
                'closing' => Money::add($opening, Money::sub($s->money_in ?? 0, $s->money_out ?? 0)),
                '_link' => route('reports.bank-statements.account', ['account' => $a->id] + $query),
                '_gone' => $a->trashed() || ! $a->is_active,
                '_cash' => $a->isAdminCash(),
            ];
        })->reject(fn ($r) => $r['_gone'] && Money::isZero($r['opening']) && Money::isZero($r['in']) && Money::isZero($r['out']))
            ->sortBy([['_cash', 'desc'], ['company', 'asc'], ['name', 'asc']])->values();
        $total = fn (string $key) => Money::add('0', ...$rows->pluck($key)->all());

        return [
            'stats' => [
                ['label' => 'Money in', 'value' => $total('in'), 'icon' => 'ri-arrow-down-circle-line', 'color' => 'success'],
                ['label' => 'Money out', 'value' => $total('out'), 'icon' => 'ri-arrow-up-circle-line', 'color' => 'danger'],
                ['label' => 'Closing balance', 'value' => $total('closing'), 'icon' => 'ri-safe-2-line', 'color' => 'primary', 'hint' => $rows->count().' accounts'],
            ],
            'sections' => [[
                'title' => 'Accounts',
                'columns' => [
                    ['key' => 'name', 'label' => 'Account'],
                    ['key' => 'company', 'label' => 'Company'],
                    ['key' => 'number', 'label' => 'A/c no.'],
                    ['key' => 'opening', 'label' => 'Opening', 'type' => 'money'],
                    ['key' => 'in', 'label' => 'Money in', 'type' => 'money'],
                    ['key' => 'out', 'label' => 'Money out', 'type' => 'money'],
                    ['key' => 'closing', 'label' => 'Closing', 'type' => 'money', 'signed' => true],
                ],
                'rows' => $rows->all(),
                'totals' => ['name' => 'Total', 'opening' => $total('opening'), 'in' => $total('in'), 'out' => $total('out'), 'closing' => $total('closing')],
                'empty' => 'No bank accounts.',
            ]],
            'note' => 'Company banks and the admin cash in hand (which belongs to no company). Click an account for its statement.',
        ];
    }

    // ── Tax payments ───────────────────────────────────────────────────────────────────

    private function taxPayments(User $user, ?int $companyId, ?string $from, string $to): array
    {
        $payments = TaxPayment::query()->visibleTo($user)
            ->with(['department', 'company', 'account.agent', 'tax', 'cheque', 'pendingRequest'])
            ->tap(fn ($q) => $this->forCompany($q, $companyId))
            ->tap(fn ($q) => $this->period($q, 'date', $from, $to))
            ->orderBy('date')->orderBy('id')->get();

        $sum = fn (Collection $c) => Money::add('0', ...$c->pluck('amount')->all());
        $group = fn (Collection $by) => $by->map(fn (Collection $c, $name) => [
            'name' => $name ?: '—', 'count' => $c->count(), 'amount' => $sum($c),
        ])->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->values()->all();
        $sumColumns = fn (string $label) => [
            ['key' => 'name', 'label' => $label],
            ['key' => 'count', 'label' => 'Taxes', 'type' => 'int'],
            ['key' => 'amount', 'label' => 'Amount', 'type' => 'money'],
        ];
        $totals = ['name' => 'Total', 'count' => $payments->count(), 'amount' => $sum($payments)];
        $byAgent = $payments->filter->isByAgent();

        return [
            'stats' => array_values(array_filter([
                ['label' => 'Taxes paid', 'value' => $totals['amount'], 'icon' => 'ri-percent-line', 'color' => 'danger', 'hint' => $totals['count'].' '.str('entry')->plural($totals['count'])],
                $user->isAdmin() && $byAgent->isNotEmpty() ? ['label' => "From agents' banks", 'value' => $sum($byAgent), 'icon' => 'ri-user-star-line', 'color' => 'warning', 'hint' => $byAgent->count().' '.str('entry')->plural($byAgent->count())] : null,
            ])),
            'sections' => [
                ['title' => 'By department', 'columns' => $sumColumns('Department'), 'rows' => $group($payments->groupBy(fn ($p) => $p->department?->name)), 'totals' => $totals, 'empty' => 'No taxes in this period.'],
                ['title' => 'By tax', 'columns' => $sumColumns('Tax'), 'rows' => $group($payments->groupBy(fn ($p) => $p->tax?->name)), 'totals' => $totals, 'empty' => 'No taxes in this period.'],
                ['title' => 'All tax payments', 'columns' => [
                    ['key' => 'date', 'label' => 'Date', 'type' => 'date'],
                    ['key' => 'department', 'label' => 'Department'],
                    ['key' => 'company', 'label' => 'Company'],
                    ['key' => 'from', 'label' => 'Paid from'],
                    ['key' => 'tax', 'label' => 'Tax'],
                    ['key' => 'invoice', 'label' => 'Invoice no.'],
                    ['key' => 'cheque', 'label' => 'Cheque'],
                    ['key' => 'notes', 'label' => 'Notes'],
                    ['key' => 'amount', 'label' => 'Amount', 'type' => 'money'],
                ], 'rows' => $payments->map(fn (TaxPayment $p) => [
                    'date' => $p->date,
                    'department' => $p->department?->name,
                    'company' => $p->company?->name,
                    'from' => $p->isByAgent() && $user->isAdmin() ? $p->account->label() : $p->account?->shortLabel(),
                    'tax' => $p->tax?->name,
                    'invoice' => $p->invoice_number,
                    'cheque' => $p->cheque ? '#'.$p->cheque->cheque_number : null,
                    'notes' => $p->notes,
                    'amount' => $p->amount,
                    '_actions' => ['id' => $p->id, 'pending' => $p->pendingRequest?->action],
                ])->all(), 'totals' => ['date' => 'Total', 'amount' => $totals['amount']], 'empty' => 'No taxes in this period.'],
            ],
            'note' => 'Each tax left the bank it was paid from and was charged to the department (it shows on the bank statement and the department ledger).',
        ];
    }

    // ── Helpers ────────────────────────────────────────────────────────────────────────

    private function forCompany(Builder $q, ?int $companyId): Builder
    {
        return match (true) {
            $companyId === null => $q,
            $companyId === Balances::NONE => $q->whereNull('company_id'),
            default => $q->where('company_id', $companyId),
        };
    }

    private function period(Builder $q, string $column, ?string $from, string $to): Builder
    {
        return $q->when($from, fn ($q) => $q->whereDate($column, '>=', $from))->whereDate($column, '<=', $to);
    }

    /** A cell as plain text (CSV, print): money without "Rs.", dates as d M Y (CSV: Y-m-d). */
    public static function cell(mixed $value, ?string $type, bool $csv = false): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        return match ($type) {
            'money' => $csv ? Money::of($value) : money($value, false),
            'date' => $value instanceof \DateTimeInterface ? ($csv ? $value->format('Y-m-d') : $value->format('d M Y')) : (string) $value,
            'int' => (string) (int) $value,
            default => (string) $value,
        };
    }
}
