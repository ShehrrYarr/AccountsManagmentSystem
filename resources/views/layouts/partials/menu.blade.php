@php
    // Herozi's sidebar.js marks the active item by matching the URL path, so use paths, not absolute URLs.
    $path = fn (string $route) => '/'.ltrim(parse_url(route($route), PHP_URL_PATH) ?? '', '/');
    $item = function (string $route, string $icon, string $label, ?string $pattern = null, ?string $badge = null) use ($path) {
        $active = request()->routeIs($pattern ?? $route) ? ' active' : '';

        return '<li class="slide"><a href="'.e($path($route)).'" class="side-menu__item'.$active.'" role="menuitem">'
            .'<span class="side_menu_icon"><i class="'.e($icon).'"></i></span>'
            .'<span class="side-menu__label">'.e($label).'</span>'
            .($badge ? '<span class="badge bg-danger rounded-pill ms-auto">'.e($badge).'</span>' : '')
            .'</a></li>';
    };
    $sub = function (string $route, string $label, ?string $pattern = null) use ($path) {
        $active = request()->routeIs($pattern ?? $route) ? ' active' : '';

        return '<li class="slide"><a href="'.e($path($route)).'" class="side-menu__item'.$active.'" role="menuitem">'.e($label).'</a></li>';
    };
    $isAdmin = auth()->user()?->isAdmin();
    $pending = $isAdmin ? \App\Models\ChequeChangeRequest::pending()->count() + \App\Models\PaymentChangeRequest::pending()->count() + \App\Models\TaxPaymentChangeRequest::pending()->count() + \App\Models\Transfer::pending()->count() : 0;
@endphp
<ul class="main-menu" id="all-menu-items" role="menu">
    @if (auth()->user()?->isDepartment())
        {{-- A department's own login: its dashboard and ledger only. --}}
        <li class="menu-title" role="presentation">{{ \Illuminate\Support\Str::limit(auth()->user()->department?->name ?? 'Department', 28) }}</li>
        {!! $item('department.dashboard', 'ri-dashboard-3-line', 'Dashboard') !!}
        {!! $item('department.ledger', 'ri-book-open-line', 'Ledger') !!}
        <li class="menu-title" role="presentation">Account</li>
        {!! $item('profile', 'ri-user-settings-line', 'My Profile') !!}
    @else
    @if ($isAdmin)
        <li class="menu-title" role="presentation">Overview</li>
        {!! $item('dashboard', 'ri-dashboard-3-line', 'Dashboard') !!}
        {!! $item('approvals.index', 'ri-checkbox-multiple-line', 'Approvals', 'approvals.*', $pending ? (string) $pending : null) !!}
    @endif

    <li class="menu-title" role="presentation">Forms</li>
    <li class="slide">
        <a href="#!" class="side-menu__item" role="menuitem">
            <span class="side_menu_icon"><i class="ri-file-edit-line"></i></span>
            <span class="side-menu__label">Cheque &amp; Expense</span>
            <i class="ri-arrow-down-s-line side-menu__angle"></i>
        </a>
        <ul class="slide-menu" role="menu">
            {!! $sub('cheques.create', 'Deposit Cheque') !!}
            {!! $sub('payments.create', 'Department Expense') !!}
            @if ($isAdmin)
                {!! $sub('supplier-payments.create', 'Pay Supplier') !!}
            @endif
            {!! $sub('tax-payments.create', 'Pay Tax') !!}
        </ul>
    </li>

    @if ($isAdmin)
        <li class="menu-title" role="presentation">Transfer Forms</li>
        <li class="slide">
            <a href="#!" class="side-menu__item" role="menuitem">
                <span class="side_menu_icon"><i class="ri-arrow-left-right-line"></i></span>
                <span class="side-menu__label">Transfer</span>
                <i class="ri-arrow-down-s-line side-menu__angle"></i>
            </a>
            <ul class="slide-menu" role="menu">
                {!! $sub('transfers.own', 'Cash & Bank') !!}
                {!! $sub('transfers.intercompany', 'Between Companies') !!}
                {!! $sub('transfers.advance', 'Advance to Agent') !!}
                {!! $sub('transfers.return', 'Return from Agent') !!}
            </ul>
        </li>
    @endif

    <li class="menu-title" role="presentation">Reports</li>
    @if ($isAdmin)
        {!! $item('reports.balance-sheet', 'ri-scales-3-line', 'Balance Sheet', 'reports.balance-sheet*') !!}
    @endif
    {!! $item('reports.cheques', 'ri-bank-card-line', 'Govt Cheques Report') !!}
    {!! $item('reports.department-payments', 'ri-hand-coin-line', 'Department Payments Report') !!}
    @if ($isAdmin)
        {!! $item('reports.supplier-payments', 'ri-store-2-line', 'Supplier Payments Report', 'reports.supplier-payments*') !!}
        {!! $item('reports.bank-statements', 'ri-file-list-3-line', 'Bank Statements', 'reports.bank-statements*') !!}
    @endif
    {!! $item('reports.tax-payments', 'ri-percent-line', 'Tax Payments') !!}

    <li class="menu-title" role="presentation">Money In</li>
    {!! $item('cheques.index', 'ri-bank-card-line', $isAdmin ? 'Govt Cheques' : 'My Govt Cheques') !!}

    @unless ($isAdmin)
        <li class="menu-title" role="presentation">Money Out</li>
        {!! $item('payments.index', 'ri-hand-coin-line', 'My Department Payments') !!}

        <li class="menu-title" role="presentation">My Money</li>
        {!! $item('my-accounts', 'ri-wallet-3-line', 'My Accounts', 'my-accounts*') !!}
        {!! $item('my-ledger', 'ri-book-open-line', 'My Ledger') !!}
    @endunless

    @if ($isAdmin)
        <li class="menu-title" role="presentation">Money Out</li>
        {!! $item('payments.index', 'ri-hand-coin-line', 'Department Payments') !!}
        {!! $item('supplier-payments.index', 'ri-store-2-line', 'Supplier Payments') !!}
        {!! $item('expenses.index', 'ri-receipt-line', 'Expenses', 'expenses.*') !!}
        {!! $item('transfers.index', 'ri-arrow-left-right-line', 'Transfers') !!}

        <li class="menu-title" role="presentation">Ledgers</li>
        {!! $item('companies.index', 'ri-building-2-line', 'Companies', 'companies.*') !!}
        {!! $item('accounts.index', 'ri-safe-2-line', 'Cash & Bank', 'accounts.*') !!}
        {!! $item('agents.index', 'ri-user-star-line', 'Agents', 'agents.*') !!}
        {!! $item('departments.index', 'ri-government-line', 'Departments', 'departments.*') !!}
        {!! $item('suppliers.index', 'ri-truck-line', 'Suppliers', 'suppliers.*') !!}
        {!! $item('taxes.index', 'ri-percent-line', 'Taxes', 'taxes.*') !!}
        {!! $item('transactions.index', 'ri-book-2-line', 'Transaction Journal', 'transactions.*') !!}

        <li class="menu-title" role="presentation">Setup</li>
        {!! $item('opening-balances.index', 'ri-flag-line', 'Opening Balances', 'opening-balances.*') !!}
        {!! $item('expense-categories.index', 'ri-price-tag-3-line', 'Expense Categories', 'expense-categories.*') !!}
        {!! $item('goods-heads.index', 'ri-shopping-basket-line', 'Goods Heads', 'goods-heads.*') !!}

        <li class="menu-title" role="presentation">Administration</li>
        {!! $item('users.index', 'ri-team-line', 'Users & Agents', 'users.*') !!}
        {!! $item('audit.index', 'ri-history-line', 'Audit Log', 'audit.*') !!}
    @endif
    @endif
</ul>
