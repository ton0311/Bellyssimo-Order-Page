@php
    $money = static fn (int $cents): string => ($cents < 0 ? '−' : '').'₱'.number_format(abs($cents) / 100, $cents % 100 ? 2 : 0);
    $rangeLabel = match ($period) {
        'daily' => $start->format('D, M j, Y'),
        'monthly' => $start->format('F Y'),
        'yearly' => $start->format('Y'),
        default => $start->format($start->year === $end->year ? 'M j' : 'M j, Y').' – '.$end->format('M j, Y'),
    };
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <x-favicon />
    <meta name="robots" content="noindex, nofollow">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Expenses &amp; profit | Toño's Bellyssimo Admin</title>
    <x-admin-fonts />
    <link rel="stylesheet" href="{{ asset('css/admin-orders.css') }}?v={{ filemtime(public_path('css/admin-orders.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/admin-expenses.css') }}?v={{ filemtime(public_path('css/admin-expenses.css')) }}">
    <script src="{{ asset('js/admin-expenses.js') }}?v={{ filemtime(public_path('js/admin-expenses.js')) }}" defer></script>
    <script src="{{ asset('js/admin-expense-import.js') }}?v={{ filemtime(public_path('js/admin-expense-import.js')) }}" defer></script>
</head>
<body>
    <aside class="sidebar" id="sidebar" aria-label="Admin navigation">
        <div>
            <a class="brand" href="{{ route('admin.dashboard') }}" aria-label="Toño's Bellyssimo admin home">
                <span class="brand-mark"><img alt="" src="{{ asset('images/bellyssimo-logo.png') }}" width="96" height="96" decoding="async"></span>
                <span><strong>Toño's</strong><small>Bellyssimo</small></span>
            </a>
            <nav class="nav-list">
                <p>Workspace</p>
                <a href="{{ route('admin.dashboard') }}#overview"><span class="material-symbols-rounded">space_dashboard</span>Overview</a>
                <a href="{{ route('admin.dashboard') }}#orders"><span class="material-symbols-rounded">receipt_long</span>Orders <b>{{ $allOrdersCount }}</b></a>
                <x-schedule-navigation />
                <a href="{{ route('admin.dashboard') }}#customers"><span class="material-symbols-rounded">group</span>Customers</a>
                <p>Manage</p>
                <a href="{{ route('admin.dashboard') }}#reports"><span class="material-symbols-rounded">monitoring</span>Reports</a>
                <x-expense-navigation />
                <a href="{{ route('admin.notifications.edit') }}"><span class="material-symbols-rounded">notifications_active</span>Email alerts</a>
                <a href="{{ route('admin.password.edit') }}"><span class="material-symbols-rounded">lock</span>Change password</a>
            </nav>
        </div>
        <div class="sidebar-foot">
            <div class="admin-profile">
                <span class="avatar">T</span>
                <div><strong>{{ session('admin.name', config('admin.name')) }}</strong><small>Administrator</small></div>
                <form method="POST" action="{{ route('admin.logout') }}">
                    @csrf
                    <button class="logout-button" type="submit" aria-label="Sign out"><span class="material-symbols-rounded">logout</span></button>
                </form>
            </div>
        </div>
    </aside>
    <button class="sidebar-backdrop" id="sidebar-backdrop" aria-label="Close navigation"></button>
    <main class="main-shell">
        <header class="topbar">
            <button class="icon-button menu-button" id="menu-button" aria-label="Open navigation" aria-expanded="false" aria-controls="sidebar"><span class="material-symbols-rounded">menu</span></button>
            <div class="topbar-copy"><strong>{{ $today->format('l, F j') }}</strong><span><i></i> Philippine time</span></div>
            <div class="topbar-actions">
                <a class="store-link" href="{{ route('admin.dashboard') }}#reports" aria-label="View reports"><span class="material-symbols-rounded" aria-hidden="true">monitoring</span>View reports</a>
            </div>
        </header>

        <div class="page-wrap expenses-page">
            <div class="page-heading">
                <div>
                    <p class="eyebrow">Business finances</p>
                    <h1>Expenses &amp; profit</h1>
                </div>
                <div class="expense-actions">
                    <button type="button" class="secondary-button" id="import-expenses" aria-haspopup="dialog">
                        <svg width="19" height="19" viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round">
                            <rect x="3" y="3" width="18" height="18" rx="3"/><path d="M3 9h18M3 15h18M10 9v12"/><path fill="currentColor" d="M5 5h14v3H5z"/>
                        </svg>
                        Import from Google Sheets
                    </button>
                    <button type="button" class="primary-button" id="new-expense"><span class="material-symbols-rounded" aria-hidden="true">add</span>Add expense</button>
                </div>
            </div>

            <div class="period-toolbar">
                <nav class="period-options" aria-label="Report period">
                    @foreach (['daily', 'weekly', 'monthly', 'yearly'] as $unit)
                        <a href="{{ route('admin.expenses.index', ['period' => $unit, 'date' => $date->toDateString()]) }}" @if ($unit === $period) aria-current="page" @endif>{{ ucfirst($unit) }}</a>
                    @endforeach
                    <button type="button" data-picker="custom" aria-haspopup="dialog" @if ($period === 'custom') aria-current="page" @endif>Custom</button>
                    <a href="{{ route('admin.expenses.index', ['period' => 'tracker']) }}" @if ($period === 'tracker') aria-current="page" @endif>Tracker</a>
                </nav>
                <div class="range-stepper">
                    @if ($previous)
                        <a href="{{ route('admin.expenses.index', ['period' => $period, 'date' => $previous]) }}" aria-label="Previous period"><span class="material-symbols-rounded" aria-hidden="true">chevron_left</span></a>
                    @endif
                    @if ($period === 'tracker')
                        <span class="tracker-dates"><span class="material-symbols-rounded" aria-hidden="true">calendar_month</span>{{ $rangeLabel }}</span>
                    @else
                        <button type="button" data-picker="{{ $period }}" aria-haspopup="dialog"><span class="material-symbols-rounded" aria-hidden="true">calendar_month</span>{{ $rangeLabel }}</button>
                    @endif
                    @if ($next)
                        <a href="{{ route('admin.expenses.index', ['period' => $period, 'date' => $next]) }}" aria-label="Next period"><span class="material-symbols-rounded" aria-hidden="true">chevron_right</span></a>
                    @endif
                </div>
            </div>
            @if ($errors->any())
                <p role="alert" class="expense-error">{{ $errors->first() }}</p>
            @endif
            @if (session('historical_import'))
                <p role="status" class="profit-basis">{{ session('historical_import') }}</p>
            @endif

            <section class="finance-metrics" aria-label="Financial summary for {{ $rangeLabel }}">
                <article>
                    <h2>{{ $tracker ? 'Tracker sales' : 'Revenue' }}</h2>
                    <strong>{{ $money($summary['sales_cents']) }}</strong>
                    @if ($tracker)
                        <p>{{ $tracker['sales_count'] }} {{ Str::plural('sale', $tracker['sales_count']) }} included</p>
                    @else
                        <p>
                            {{ $summary['completed_count'] }} completed {{ Str::plural('order', $summary['completed_count']) }}
                            @if ($summary['historical_count'])
                                · {{ $summary['historical_count'] }} imported {{ Str::plural('sale', $summary['historical_count']) }}
                            @endif
                        </p>
                    @endif
                </article>
                <article>
                    <h2>Total expenses</h2>
                    <strong>{{ $money($summary['expenses_cents']) }}</strong>
                    <p>{{ $expenses->total() }} {{ Str::plural('entry', $expenses->total()) }}</p>
                </article>
                <article @class(['profit-card', 'is-loss' => $summary['profit_cents'] < 0])>
                    <h2>{{ $period === 'tracker' ? 'Tracker profit' : 'Estimated net profit' }}</h2>
                    <strong>{{ $money($summary['profit_cents']) }}</strong>
                    <p>
                        @if ($summary['margin_percent'] === null)
                            Margin unavailable
                        @elseif (!$summary['expenses_cents'])
                            No expenses logged yet
                        @else
                            {{ number_format($summary['margin_percent'], $period === 'tracker' ? 2 : 1) }}% margin
                        @endif
                    </p>
                </article>
                <article>
                    @if ($tracker)
                        <h2>Last recorded sale</h2>
                        <strong>{{ \Carbon\CarbonImmutable::parse($tracker['last_sale'])->format('M j, Y') }}</strong>
                        <p>In Google Sheets</p>
                    @else
                        <h2>Balance due</h2>
                        <strong>{{ $money($summary['balance_cents']) }}</strong>
                        <p>Included in revenue</p>
                    @endif
                </article>
            </section>

            @if ($tracker)
                <p class="profit-basis">
                    @if ($tracker['unpriced_count'])
                        <strong>{{ $tracker['unpriced_count'] }} {{ Str::plural('sale', $tracker['unpriced_count']) }} excluded for missing amounts.</strong>
                    @endif
                    This local preview uses a snapshot of Bellyssimo Tracker sales minus the expenses below. It excludes local orders and does not sync automatically.
                </p>
            @else
                <p class="profit-basis">
                    @if ($summary['historical_count'])
                        Revenue includes <strong>{{ $money($summary['sales_cents'] - $summary['historical_cents']) }}</strong> from completed orders after discounts and <strong>{{ $money($summary['historical_cents']) }}</strong> from imported sales on their original sale dates.
                        Profit is revenue minus logged expenses.
                    @else
                        Profit is sales after discounts minus logged expenses. Sales count on the completion date. Deposits on unfinished orders are excluded.
                    @endif
                    @if ($period === 'tracker')
                        <a href="{{ route('admin.historical-sales.index') }}">Import past sales</a>
                    @else
                        <a href="{{ route('admin.expenses.index', ['period' => 'tracker']) }}">View monthly breakdown</a>
                    @endif
                </p>
            @endif

            @if ($monthlyBreakdown)
                <section class="tracker-months" aria-labelledby="tracker-months-title">
                    <div class="panel-heading">
                        <h2 id="tracker-months-title">Monthly breakdown</h2>
                        <span>{{ $rangeLabel }}</span>
                    </div>
                    <div class="monthly-table">
                        <table aria-labelledby="tracker-months-title">
                            <thead>
                                <tr>
                                    <th scope="col">Month</th>
                                    <th scope="col">Sales</th>
                                    <th scope="col">Expenses</th>
                                    <th scope="col">Profit</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($monthlyBreakdown as $key => $month)
                                    <tr>
                                        <th scope="row">
                                            <time datetime="{{ $key }}">
                                                <span class="full-month">{{ $month['start']->format('F') }}</span>
                                                <span class="short-month">{{ $month['start']->format('M') }}</span>
                                                @if ($start->year !== $end->year)
                                                    {{ $month['start']->year }}
                                                @endif
                                            </time>
                                            @if ($month['start']->day !== 1 || $month['end']->day !== $month['end']->daysInMonth)
                                                <small>{{ $month['start']->day }}@if ($month['start']->day !== $month['end']->day)–{{ $month['end']->day }}@endif</small>
                                            @endif
                                        </th>
                                        <td>{{ $money($month['sales_cents']) }}</td>
                                        <td>{{ $money($month['expenses_cents']) }}</td>
                                        <td @class(['gain' => $month['profit_cents'] > 0, 'loss' => $month['profit_cents'] < 0])>{{ $money($month['profit_cents']) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                            <tfoot>
                                <tr>
                                    <th scope="row">Total</th>
                                    <td>{{ $money($summary['sales_cents']) }}</td>
                                    <td>{{ $money($summary['expenses_cents']) }}</td>
                                    <td @class(['gain' => $summary['profit_cents'] > 0, 'loss' => $summary['profit_cents'] < 0])>{{ $money($summary['profit_cents']) }}</td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                </section>
            @endif

            <div class="expense-layout">
                <section class="expense-log" aria-labelledby="expense-list-title">
                    <div class="panel-heading">
                        <h2 id="expense-list-title">Expense history</h2>
                        @if ($expenses->total())
                            <span>{{ $expenses->firstItem() }}–{{ $expenses->lastItem() }} of {{ $expenses->total() }}</span>
                        @endif
                    </div>
                    @if ($expenses->isNotEmpty())
                        <table aria-labelledby="expense-list-title">
                            <thead><tr><th scope="col">Date</th><th scope="col">Description</th><th scope="col">Category</th><th scope="col">Amount</th><th scope="col"><span class="sr-only">Actions</span></th></tr></thead>
                            <tbody>
                                @foreach ($expenses as $expense)
                                    <tr>
                                        <td class="entry-date"><time datetime="{{ $expense->spent_on->toDateString() }}">{{ $expense->spent_on->format($start->year === $end->year ? 'M j' : 'M j, Y') }}</time></td>
                                        <td class="entry-label">
                                            <strong>{{ $expense->description }}</strong>
                                            @if ($expense->source_category !== null && $expense->source_category !== $expense->category)
                                                <small>Sheet category · {{ $expense->source_category }}</small>
                                            @endif
                                            @if ($expense->quantity !== null)
                                                <small>{{ rtrim(rtrim($expense->quantity, '0'), '.') }} × {{ $money($expense->unit_price_cents) }}</small>
                                            @endif
                                            @if ($expense->notes !== null)
                                                <small>{{ $expense->notes }}</small>
                                            @endif
                                        </td>
                                        <td class="entry-category"><span>{{ $expense->category }}</span></td>
                                        <td class="entry-amount">{{ $money($expense->amount_cents) }}</td>
                                        <td class="entry-actions">
                                            <button type="button" class="icon-button" data-edit="{{ route('admin.expenses.update', $expense) }}" data-entry="{{ $expense->toJson() }}" aria-label="Edit {{ $expense->description }}">
                                                <span class="material-symbols-rounded" aria-hidden="true">edit</span>
                                            </button>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    @else
                        <div class="empty-expenses">
                            <span class="material-symbols-rounded" aria-hidden="true">receipt_long</span>
                            <h3>No expenses for this period</h3>
                            <p>Use Add expense to record pork belly, packaging, utilities or other costs.</p>
                        </div>
                    @endif
                    @if ($expenses->hasPages())
                        <nav class="expense-pager" aria-label="Expense history pages">
                            @if ($expenses->previousPageUrl())
                                <a href="{{ $expenses->previousPageUrl() }}" class="secondary-button">Previous</a>
                            @endif
                            <span>Page {{ $expenses->currentPage() }} of {{ $expenses->lastPage() }}</span>
                            @if ($expenses->nextPageUrl())
                                <a href="{{ $expenses->nextPageUrl() }}" class="secondary-button">Next</a>
                            @endif
                        </nav>
                    @endif
                </section>

                <aside class="category-breakdown" aria-label="Spending by category">
                    <h2>Spending by category</h2>
                    @forelse ($breakdown as $category => $cents)
                        <div class="spend-row">
                            <div><span>{{ $category }}</span><strong>{{ $money($cents) }}</strong></div>
                            <div class="spend-bar" aria-hidden="true"><i style="width: {{ round($cents / $summary['expenses_cents'] * 100, 2) }}%"></i></div>
                        </div>
                    @empty
                        <p>Category totals will appear here as you record expenses.</p>
                    @endforelse
                    <div class="category-total"><span>Total</span><strong>{{ $money($summary['expenses_cents']) }}</strong></div>
                </aside>
            </div>
        </div>
    </main>
    @include('admin.expense-dialogs')
    @include('admin.expense-import')
    <div class="toast" id="expense-notice" role="status"></div>
</body>
</html>
