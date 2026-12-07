<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\FileController;
use App\Http\Controllers\StatementController;
use App\Models\Account;
use App\Models\Company;
use App\Models\Department;
use App\Models\Supplier;
use App\Models\User;
use App\Services\StatementService;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Guest
|--------------------------------------------------------------------------
*/
Route::middleware('guest')->group(function () {
    Route::view('/login', 'ams.auth.login')->name('login');
    Route::view('/forgot-password', 'ams.auth.forgot-password')->name('password.request');
    Route::get('/reset-password/{token}', fn (string $token) => view('ams.auth.reset-password', ['token' => $token]))->name('password.reset');
});

/*
|--------------------------------------------------------------------------
| Application: signed-in, active administrators, agents and department logins
|--------------------------------------------------------------------------
| Agents get only their govt cheques, their department payments, their own accounts and
| their profile; everything else is for administrators. A department login gets only its
| own area below (RestrictDepartmentLogins answers 403 everywhere else).
*/
Route::middleware(['auth', 'active', 'department.scope'])->group(function () {
    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');

    // Named-route redirect keeps the sub-path (/ams) — Route::redirect('/', '/dashboard')
    // emits a bare "/dashboard" and would leave the app.
    Route::get('/', fn () => redirect()->route(match (true) {
        auth()->user()->isAdmin() => 'dashboard',
        auth()->user()->isDepartment() => 'department.dashboard',
        default => 'cheques.index',
    }))->name('home');
    Route::view('/profile', 'ams.profile')->name('profile');

    // A department's own login: its dashboard and ledger (read only), with print / PDF / Excel.
    Route::middleware('can:department')->prefix('department')->name('department.')->group(function () {
        Route::view('/', 'ams.department.dashboard')->name('dashboard');
        Route::view('/ledger', 'ams.department.ledger')->name('ledger');
        Route::get('/ledger/{format}', [\App\Http\Controllers\DepartmentPortalController::class, 'export'])->whereIn('format', ['print', 'pdf', 'csv'])->name('ledger.export');
    });

    // Govt cheques (an agent sees only the cheques they received)
    Route::view('/cheques', 'ams.cheques.index')->name('cheques.index');
    Route::view('/cheques/deposit', 'ams.cheques.create')->name('cheques.create');

    // Department payments (an agent sees only the payments they made)
    Route::view('/payments', 'ams.payments.index')->name('payments.index');
    Route::view('/payments/pay', 'ams.payments.create')->name('payments.create');

    // Govt taxes paid for departments (agents too, from their own banks)
    Route::view('/tax-payments/pay', 'ams.tax-payments.create')->name('tax-payments.create');
    Route::view('/my-accounts', 'ams.my-accounts')->name('my-accounts');
    Route::get('/my-accounts/{account}', function (Account $account) {
        abort_unless($account->agent_id === auth()->id(), 403);

        return view('ams.accounts.show', compact('account'));
    })->withTrashed()->name('my-accounts.show');
    Route::get('/my-ledger', fn () => auth()->user()->isAgent()
        ? view('ams.agents.show', ['agent' => auth()->user()])
        : redirect()->route('agents.index'))->name('my-ledger');

    // Printable / PDF statements: admins see all, an agent only their own ledger and accounts.
    Route::get('/statements/{kind}/{id}/print', [StatementController::class, 'print'])
        ->whereIn('kind', StatementService::KINDS)->whereNumber('id')->name('statements.print');
    Route::get('/statements/{kind}/{id}/pdf', [StatementController::class, 'pdf'])
        ->whereIn('kind', StatementService::KINDS)->whereNumber('id')->name('statements.pdf');
    Route::get('/statements/{kind}/{id}/csv', [StatementController::class, 'csv'])
        ->whereIn('kind', StatementService::KINDS)->whereNumber('id')->name('statements.csv');

    // Reports: the admin sees them all; an agent the cheques, department payments and tax payments they entered.
    foreach (array_keys(\App\Services\ReportService::REPORTS) as $report) {
        Route::view('/reports/'.$report, 'ams.reports.show', ['report' => $report])->name('reports.'.$report);
    }
    Route::get('/reports/{report}/{format}', [\App\Http\Controllers\ReportController::class, 'export'])
        ->whereIn('report', array_keys(\App\Services\ReportService::REPORTS))->whereIn('format', ['print', 'pdf', 'csv'])->name('reports.export');

    // Private uploads (cheque scans, receipts); access is checked per file
    Route::get('/files/{type}/{id}', [FileController::class, 'show'])
        ->whereIn('type', ['cheque', 'payment', 'expense', 'supplier-payment', 'cheque-request', 'payment-request'])->whereNumber('id')->name('files.show');

    Route::middleware('can:admin')->group(function () {
        Route::view('/dashboard', 'ams.dashboard')->name('dashboard');
        Route::view('/approvals', 'ams.approvals.index')->name('approvals.index');

        // Money out
        Route::view('/supplier-payments', 'ams.supplier-payments.index')->name('supplier-payments.index');
        Route::view('/supplier-payments/pay', 'ams.supplier-payments.create')->name('supplier-payments.create');
        Route::view('/expenses', 'ams.expenses.index')->name('expenses.index');
        Route::view('/transfers', 'ams.transfers.index')->name('transfers.index');
        // Transfer Forms: one batch page per kind of transfer (route name = transfers.<mode>)
        Route::view('/transfers/cash-bank', 'ams.transfers.batch', ['mode' => 'own'])->name('transfers.own');
        Route::view('/transfers/between-companies', 'ams.transfers.batch', ['mode' => 'intercompany'])->name('transfers.intercompany');
        Route::view('/transfers/advance-to-agent', 'ams.transfers.batch', ['mode' => 'advance'])->name('transfers.advance');
        Route::view('/transfers/return-from-agent', 'ams.transfers.batch', ['mode' => 'return'])->name('transfers.return');

        // Ledgers & statements
        Route::view('/companies', 'ams.companies.index')->name('companies.index');
        Route::get('/companies/{company}', fn (Company $company) => view('ams.companies.show', compact('company')))->withTrashed()->name('companies.show');
        Route::view('/accounts', 'ams.accounts.index')->name('accounts.index');
        Route::get('/accounts/{account}', fn (Account $account) => view('ams.accounts.show', compact('account')))->withTrashed()->name('accounts.show');
        Route::view('/agents', 'ams.agents.index')->name('agents.index');
        Route::get('/agents/{agent}', function (User $agent) {
            abort_unless($agent->isAgent(), 404);

            return view('ams.agents.show', compact('agent'));
        })->name('agents.show');
        Route::view('/departments', 'ams.departments.index')->name('departments.index');
        Route::get('/departments/{department}', fn (Department $department) => view('ams.departments.show', compact('department')))->name('departments.show');
        Route::view('/suppliers', 'ams.suppliers.index')->name('suppliers.index');
        Route::get('/suppliers/{supplier}', fn (Supplier $supplier) => view('ams.suppliers.show', compact('supplier')))->name('suppliers.show');
        Route::view('/taxes', 'ams.taxes.index')->name('taxes.index');
        Route::get('/taxes/{tax}', fn (\App\Models\Tax $tax) => view('ams.taxes.show', compact('tax')))->name('taxes.show');
        Route::view('/transactions', 'ams.transactions.index')->name('transactions.index');

        // Reports: one department / supplier / account in detail
        Route::get('/reports/balance-sheet/{department}', fn (Department $department) => view('ams.reports.statement', ['report' => 'balance-sheet', 'kind' => 'balance-sheet', 'subject' => $department]))
            ->whereNumber('department')->name('reports.balance-sheet.department');
        Route::get('/reports/supplier-payments/{supplier}', fn (Supplier $supplier) => view('ams.reports.statement', ['report' => 'supplier-payments', 'kind' => 'supplier', 'subject' => $supplier]))
            ->whereNumber('supplier')->name('reports.supplier-payments.supplier');
        Route::get('/reports/bank-statements/{account}', function (Account $account) {
            abort_if($account->isAgentAccount(), 404);

            return view('ams.reports.statement', ['report' => 'bank-statements', 'kind' => 'account', 'subject' => $account]);
        })->withTrashed()->whereNumber('account')->name('reports.bank-statements.account');


        // Setup
        Route::view('/opening-balances', 'ams.opening-balances.index')->name('opening-balances.index');
        Route::view('/expense-categories', 'ams.expense-categories.index')->name('expense-categories.index');
        Route::view('/goods-heads', 'ams.goods-heads.index')->name('goods-heads.index');
        Route::get('/goods-heads/{goodsHead}', fn (\App\Models\GoodsHead $goodsHead) => view('ams.goods-heads.show', ['head' => $goodsHead]))->name('goods-heads.show');
        Route::view('/users', 'ams.users.index')->name('users.index');
        Route::view('/audit-log', 'ams.audit.index')->name('audit.index');

        // Original Herozi demo pages, kept as a UI reference (hidden from the menu).
        Route::get('/herozi/{page}', [DashboardController::class, 'index'])->where('page', '[A-Za-z0-9\-]+')->name('herozi.demo');
    });
});
