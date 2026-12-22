<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <x-favicon />
    <meta name="robots" content="noindex, nofollow">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Roasting Schedule | Toño's Bellyssimo Admin</title>
    <x-admin-fonts />
    <link rel="stylesheet" href="{{ asset('css/admin-orders.css') }}?v={{ filemtime(public_path('css/admin-orders.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/admin-schedule.css') }}?v={{ filemtime(public_path('css/admin-schedule.css')) }}">
</head>
<body>
    <aside class="sidebar" id="sidebar" aria-label="Admin navigation">
        <div>
            <a class="brand" href="{{ route('admin.dashboard') }}" aria-label="Toño's Bellyssimo admin home">
                <span class="brand-mark" aria-hidden="true">
                    <img alt="" src="{{ asset('images/bellyssimo-logo.png') }}" width="96" height="96" decoding="async">
                </span>
                <span><strong>Toño's</strong><small>Bellyssimo</small></span>
            </a>

            <nav class="nav-list">
                <p>Workspace</p>
                <a href="{{ route('admin.dashboard') }}#overview"><span class="material-symbols-rounded">space_dashboard</span>Overview</a>
                <a href="{{ route('admin.dashboard') }}#orders"><span class="material-symbols-rounded">receipt_long</span>Orders <b>{{ $allOrdersCount }}</b></a>
                <x-schedule-navigation :month="$month->format('Y-m')" :selected-status="$scheduleStatus" />
                <a href="{{ route('admin.dashboard') }}#customers"><span class="material-symbols-rounded">group</span>Customers</a>
                <p>Manage</p>
                <a href="{{ route('admin.dashboard') }}#reports"><span class="material-symbols-rounded">monitoring</span>Reports</a>
                <x-expense-navigation />
                <a href="{{ route('admin.notifications.edit') }}"><span class="material-symbols-rounded">notifications_active</span>Email alerts</a>
                <a href="{{ route('admin.password.edit') }}"><span class="material-symbols-rounded">lock</span>Change password</a>
            </nav>
        </div>

        <div class="sidebar-foot">
            <div class="demo-note">
                <span class="material-symbols-rounded">sync</span>
                <div><strong>Live roasting plan</strong><small>Updates with every booking.</small></div>
            </div>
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
            <button class="icon-button menu-button" id="menu-button" aria-label="Open navigation" aria-expanded="false">
                <span class="material-symbols-rounded">menu</span>
            </button>
            <div class="topbar-copy">
                <strong>{{ $today->format('l, F j') }}</strong>
                <span><i></i> Calendar synced with customer orders</span>
            </div>
            <div class="topbar-actions">
                <a class="store-link" href="{{ route('admin.dashboard') }}#orders"><span class="material-symbols-rounded">receipt_long</span>View orders</a>
                <a class="store-link" href="{{ route('home') }}"><span class="material-symbols-rounded">storefront</span>Storefront</a>
            </div>
        </header>

        @php
            $statusQuery = $scheduleStatus === 'all' ? [] : ['status' => $scheduleStatus];
            $monthQuery = ['month' => $month->format('Y-m')];
            $calendarQuery = $scheduleView === 'orders' ? $statusQuery : [...$statusQuery, 'view' => $scheduleView];
        @endphp
        <div class="page-wrap schedule-page">
            <section class="page-heading schedule-heading">
                <div>
                    <p class="eyebrow">Kitchen production calendar</p>
                    <h1>Roasting schedule</h1>
                    @if ($scheduleStatus === 'all')
                        <p>See every scheduled belly by date, time, fulfillment method, and preparation status.</p>
                    @else
                        <p>Showing {{ $scheduleStatus }} orders for {{ $month->format('F Y') }}.</p>
                    @endif
                </div>
                <div class="heading-actions">
                    <a class="secondary-button" href="{{ route('admin.schedule', ['month' => $today->format('Y-m'), ...$calendarQuery]) }}"><span class="material-symbols-rounded">today</span>Today</a>
                    <a class="primary-button" href="{{ route('order') }}"><span class="material-symbols-rounded">add</span>New booking</a>
                </div>
            </section>

            <p class="toast" id="schedule-notice" role="status"></p>
            <nav class="metrics schedule-metrics" aria-label="Monthly schedule categories">
                <a class="schedule-metric-link" aria-label="Scheduled orders ({{ $totalOrders }})" href="{{ route('admin.schedule', [...$monthQuery, ...$statusQuery]) }}#schedule-agenda">
                    <article class="metric-card metric-accent">
                        <div><span class="material-symbols-rounded" aria-hidden="true">event_available</span><small>{{ $month->format('F') }}</small></div>
                        <strong>{{ $totalOrders }}</strong>
                        <p>Scheduled orders</p>
                    </article>
                </a>
                <a class="schedule-metric-link" aria-label="Kitchen load, total bellies to roast ({{ $totalBellies }})" href="{{ route('admin.schedule', [...$monthQuery, ...$statusQuery, 'view' => 'kitchen']) }}#schedule-agenda">
                    <article class="metric-card">
                        <div><span class="material-symbols-rounded" aria-hidden="true">outdoor_grill</span><small>Kitchen load</small></div>
                        <strong>{{ $totalBellies }}</strong>
                        <p>Total bellies to roast</p>
                    </article>
                </a>
                <a class="schedule-metric-link" aria-label="Pending confirmation ({{ $pendingCount }})" href="{{ route('admin.schedule', [...$monthQuery, 'status' => 'pending']) }}#schedule-agenda">
                    <article class="metric-card">
                        <div><span class="material-symbols-rounded" aria-hidden="true">pending_actions</span><small>Needs action</small></div>
                        <strong>{{ $pendingCount }}</strong>
                        <p>Pending confirmation</p>
                    </article>
                </a>
                <a class="schedule-metric-link" aria-label="Pickup / delivery ({{ $pickupCount }} pickup, {{ $deliveryCount }} delivery)" href="{{ route('admin.schedule', [...$monthQuery, ...$statusQuery, 'view' => 'handoffs']) }}#schedule-agenda">
                    <article class="metric-card">
                        <div><span class="material-symbols-rounded" aria-hidden="true">local_shipping</span><small>Hand-off plan</small></div>
                        <strong>{{ $pickupCount }} / {{ $deliveryCount }}</strong>
                        <p>Pickup / delivery</p>
                    </article>
                </a>
            </nav>

            <section class="calendar-card" aria-labelledby="calendar-title">
                <div class="calendar-toolbar">
                    <div>
                        <p class="eyebrow">Monthly production plan</p>
                        <h2 id="calendar-title">{{ $month->format('F Y') }}</h2>
                    </div>
                    <nav class="month-nav" aria-label="Calendar month navigation">
                        <a href="{{ route('admin.schedule', ['month' => $month->subMonth()->format('Y-m'), ...$calendarQuery]) }}" aria-label="Previous month"><span class="material-symbols-rounded">chevron_left</span></a>
                        <a href="{{ route('admin.schedule', ['month' => $month->addMonth()->format('Y-m'), ...$calendarQuery]) }}" aria-label="Next month"><span class="material-symbols-rounded">chevron_right</span></a>
                    </nav>
                </div>

                <p class="calendar-mobile-hint"><span class="material-symbols-rounded">swipe</span>Swipe sideways to view every day of the month.</p>

                <div class="calendar-scroll">
                    <div class="calendar-weekdays" aria-hidden="true">
                        @foreach (['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'] as $weekday)
                            <span>{{ $weekday }}</span>
                        @endforeach
                    </div>
                    <div class="calendar-grid">
                        @foreach ($days as $day)
                            <article @class([
                                'calendar-day',
                                'outside-month' => ! $day['is_current_month'],
                                'today' => $day['is_today'],
                            ])>
                                <header>
                                    <time datetime="{{ $day['date']->toDateString() }}">{{ $day['date']->day }}</time>
                                    @if ($day['orders']->isNotEmpty())
                                        <span>{{ $day['orders']->count() }}</span>
                                    @endif
                                </header>
                                <div class="day-orders">
                                    @foreach ($day['orders'] as $order)
                                        <button class="calendar-order" type="button" data-order-id="{{ $order['id'] }}" data-status="{{ $order['status'] }}">
                                            <span class="event-time">{{ \Carbon\CarbonImmutable::parse($order['schedule'])->format('g:i A') }}</span>
                                            <strong>{{ $order['customer'] }}</strong>
                                            <small>{{ $order['package'] }}</small>
                                        </button>
                                    @endforeach
                                </div>
                            </article>
                        @endforeach
                    </div>
                </div>

                <div class="calendar-legend" aria-label="Order status legend">
                    @foreach (['Pending confirmation', 'Confirmed', 'Completed'] as $status)
                        <span data-status="{{ $status }}"><i></i>{{ $status }}</span>
                    @endforeach
                </div>
            </section>

            @php
                $agendaLabel = match ($scheduleView) {
                    'kitchen' => 'bellies to roast',
                    'handoffs' => 'pickups and deliveries',
                    default => 'orders',
                };
                $agendaGroups = $scheduleView === 'handoffs'
                    ? ['Pickups' => $orders->where('fulfillment_method', 'Pickup'), 'Deliveries' => $orders->where('fulfillment_method', 'Delivery')]
                    : ['' => $orders];
            @endphp
            <section class="agenda-card" id="schedule-agenda" aria-labelledby="agenda-title" tabindex="-1">
                <div class="agenda-heading">
                    <h2 id="agenda-title">{{ ucfirst($scheduleStatus) }} {{ $agendaLabel }} in {{ $month->format('F') }}</h2>
                    @if ($scheduleView === 'kitchen')
                        <span>{{ $totalBellies }} {{ $totalBellies === 1 ? 'belly' : 'bellies' }}</span>
                    @else
                        <span>{{ $totalOrders }} {{ $totalOrders === 1 ? 'order' : 'orders' }}</span>
                    @endif
                </div>
                @foreach ($agendaGroups as $group => $groupOrders)
                    @if ($group)
                        <h3 class="agenda-group-heading">{{ $group }}</h3>
                    @endif
                    <div class="agenda-list">
                        @forelse ($groupOrders as $order)
                            @if ($scheduleView === 'kitchen')
                                @foreach ($order['items'] as $item)
                                    <x-schedule-agenda-order :order="$order" :item="$item" />
                                @endforeach
                            @else
                                <x-schedule-agenda-order :order="$order" />
                            @endif
                        @empty
                            <div class="agenda-empty">
                                <span class="material-symbols-rounded" aria-hidden="true">event_busy</span>
                                <p>No {{ $scheduleStatus === 'all' ? 'scheduled' : $scheduleStatus }} {{ $group ? strtolower($group) : $agendaLabel }} this month</p>
                                @if (! $group && $scheduleStatus !== 'all')
                                    <p><a href="{{ route('admin.schedule', $monthQuery) }}#schedule-agenda">View all scheduled orders</a></p>
                                @endif
                            </div>
                        @endforelse
                    </div>
                @endforeach
            </section>
        </div>
    </main>

    <dialog class="schedule-dialog" id="schedule-dialog" aria-labelledby="schedule-dialog-title" aria-describedby="schedule-start">
        <header class="schedule-dialog-header">
            <h2 id="schedule-dialog-title">Scheduled order <strong id="schedule-order-id"></strong></h2>
            <button class="icon-button" type="button" id="close-schedule-dialog" aria-label="Close scheduled order" autofocus><span class="material-symbols-rounded" aria-hidden="true">close</span></button>
            <time id="schedule-start"><span id="schedule-date"></span> <strong id="schedule-time"></strong></time>
        </header>
        <div class="schedule-dialog-scroll">
            <div class="schedule-dialog-body">
                <section aria-labelledby="schedule-items-title">
                    <h3 id="schedule-items-title">Order items <span id="schedule-item-count"></span></h3>
                    <ul class="schedule-items" id="schedule-items"></ul>
                    <details id="schedule-more-items" hidden>
                        <summary id="schedule-more-label">More order items</summary>
                        <ul class="schedule-items" id="schedule-extra-items"></ul>
                    </details>
                </section>
                <x-order-status-actions />
                <p id="schedule-status-message" role="status"></p>
                <div class="schedule-customer"><span id="schedule-avatar"></span><div><strong id="schedule-customer"></strong><a id="schedule-phone"></a></div></div>
                <div class="schedule-detail-grid">
                    <div><span class="material-symbols-rounded">local_shipping</span><small>Fulfillment</small><strong id="schedule-fulfillment"></strong></div>
                    <div><span class="material-symbols-rounded">payments</span><small>Payment summary</small><strong id="schedule-payment"></strong></div>
                    <div><span class="material-symbols-rounded">pending_actions</span><small>Current status</small><strong id="schedule-status"></strong></div>
                </div>
                <div class="schedule-note"><small>Customer note</small><p id="schedule-note"></p></div>
            </div>
            <div class="dialog-actions"><a class="secondary-button" id="schedule-call" href=""><span class="material-symbols-rounded">call</span>Call customer</a><a class="primary-button" id="schedule-open-order" href="{{ route('admin.dashboard') }}#orders"><span class="material-symbols-rounded">receipt_long</span><span id="schedule-open-label">Open orders</span></a></div>
        </div>
    </dialog>
    <template id="schedule-item-template">
        <li class="schedule-item">
            <img alt="" width="56" height="56">
            <div><strong class="schedule-item-name"></strong><span class="schedule-item-options"></span></div>
            <span class="schedule-item-price"></span>
        </li>
    </template>

    <script>
        window.bellyssimoSchedule = {
            orders: @json($orders),
            statusUrlTemplate: @json(route('admin.orders.status', ['order' => '__ORDER__'])),
        };
    </script>
    <script src="{{ asset('js/admin-order-status.js') }}?v={{ filemtime(public_path('js/admin-order-status.js')) }}"></script>
    <script src="{{ asset('js/admin-schedule.js') }}?v={{ filemtime(public_path('js/admin-schedule.js')) }}"></script>
</body>
</html>
