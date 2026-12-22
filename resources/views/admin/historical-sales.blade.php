<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Import past sales | Toño's Bellyssimo Admin</title>
    <x-favicon />
    <x-admin-fonts />
    <link rel="stylesheet" href="{{ asset('css/admin-orders.css') }}?v={{ filemtime(public_path('css/admin-orders.css')) }}">
    <style>
        html { scroll-padding-bottom: 9rem; }
        .page-wrap { max-width: {{ isset($rows) ? 980 : 700 }}px; line-height: 1.5; font-size: 14px; }
        nav, .selection { display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap; }
        nav a { display: inline-flex; align-items: center; min-height: 44px; color: var(--wine); font-weight: 700; text-underline-offset: 3px; }
        .page-heading { margin: 18px 0 24px; }
        .eyebrow { color: var(--wine); }
        :focus-visible { outline: 3px solid var(--blue); outline-offset: 3px; }
        [role=alert] { color: var(--red); font-weight: 700; overflow-wrap: anywhere; }
        .upload { display: grid; gap: 14px; padding: clamp(16px, 4vw, 28px); }
        .upload label { font-weight: 700; }
        input[type=file] { min-width: 0; width: 100%; padding: 10px; border: 1px solid var(--line); border-radius: 10px; }
        input::file-selector-button { font: inherit; cursor: pointer; border: 0; padding: 9px 12px; background: var(--surface-warm); color: var(--wine); border-radius: 7px; }
        .guide { margin: 0; color: var(--muted); font-size: 13px; }
        code { display: block; overflow-wrap: anywhere; color: var(--ink); margin: 5px 0; }
        #sales-review { overflow: clip; }
        .sale { display: grid; grid-template-columns: auto minmax(0, 1.3fr) minmax(0, 1fr) auto; align-items: center; gap: 14px; padding: 13px 18px; overflow-wrap: anywhere; cursor: pointer; }
        .sale + .sale, .selection { border-top: 1px solid var(--line); }
        .sale:has(:disabled) { background: var(--canvas); cursor: default; }
        .sale:focus-within, .sale:has(:enabled):hover { background: #fff4eb; }
        .sale input { width: 19px; height: 19px; margin: 0; accent-color: var(--wine); }
        .sale small { display: block; color: var(--muted); font-size: 12px; }
        .status { display: inline-block; padding: 2px 9px; border-radius: 8px; font-size: 12px; font-weight: 700; color: var(--wine); background: var(--orange-soft); }
        .ready { background: var(--green-soft); color: #175138; }
        .amount, output { font-variant-numeric: tabular-nums; color: var(--wine); font-weight: 800; }
        .selection { position: sticky; bottom: 0; background: var(--surface); padding: 14px 18px max(14px, env(safe-area-inset-bottom)); border-radius: 0 0 17px 17px; box-shadow: 0 -4px 16px #4e100c0a; }
        @media (max-width: 650px) {
            .sale { grid-template-columns: auto minmax(0, 1fr) auto; gap: 8px; padding: 12px; }
            .detail { grid-area: 2 / 2 / 3 / 4; }
            .amount { grid-area: 1 / 3; max-width: 110px; white-space: normal; }
            .selection { justify-content: center; padding-inline: 12px; }
            .primary-button { width: 100%; }
        }
    </style>
</head>
<body>
    <main class="page-wrap">
        <nav aria-label="Sales import">
            <a href="{{ route('admin.expenses.index', ['period' => 'tracker']) }}">← Back to Tracker</a>
            @isset($rows)
                <a href="{{ route('admin.historical-sales.index') }}">Choose another file</a>
            @endisset
        </nav>
        <header class="page-heading">
            <div>
                <p class="eyebrow">Toño's Bellyssimo · Tracker</p>
                <h1>{{ isset($rows) ? 'Review past sales' : 'Import past sales' }}</h1>
                @isset($rows)
                    <p>Ready rows are selected. Check flagged sales against your orders before including them. Invalid rows and duplicates are skipped. This preview expires in 15 minutes.</p>
                @else
                    <p>Upload past sales missing from your orders. You can review each sale before it counts toward revenue and profit.</p>
                @endisset
            </div>
        </header>
        @if ($errors->any())
            <p role="alert">{{ $errors->first() }}</p>
        @endif

        @if (isset($rows))
            @php
                $ready = collect($rows)->where('state', 'ready');
                $money = static fn (int $cents): string => '₱'.number_format($cents / 100, 2);
            @endphp
            <form class="data-panel" id="sales-review" method="POST" action="{{ route('admin.historical-sales.store') }}">
                @csrf
                <input type="hidden" name="token" value="{{ $token }}">
                @foreach ($rows as $row)
                    <label class="sale">
                        <input type="checkbox" name="selected[]" value="{{ $row['source_row'] }}" data-cents="{{ $row['amount_cents'] ?? 0 }}"
                               aria-label="Include row {{ $row['source_row'] }}"
                               aria-describedby="sale-{{ $row['source_row'] }} amount-{{ $row['source_row'] }} detail-{{ $row['source_row'] }}"
                               @checked($row['state'] === 'ready') @disabled(! in_array($row['state'], ['ready', 'review'], true))>
                        <span id="sale-{{ $row['source_row'] }}">
                            <small>Row {{ $row['source_row'] }} · {{ $row['sold_on'] ?: 'Missing date' }}</small>
                            <strong>{{ $row['customer'] ?: 'Unnamed customer' }}</strong>
                            <small>@if ($row['quantity']){{ $row['quantity'] }} × @endif{{ $row['product'] }}</small>
                        </span>
                        <span class="detail" id="detail-{{ $row['source_row'] }}">
                            <span class="status {{ $row['state'] }}">{{ ucfirst($row['state']) }}</span>
                            @if ($row['reason'])
                                <small>{{ $row['reason'] }}</small>
                            @endif
                        </span>
                        <span class="amount" id="amount-{{ $row['source_row'] }}">{{ $row['amount_cents'] === null ? '—' : $money($row['amount_cents']) }}</span>
                    </label>
                @endforeach
                <div class="selection">
                    <output aria-live="polite">{{ $ready->count() }} of {{ count($rows) }} selected · {{ $money($ready->sum('amount_cents')) }}</output>
                    <button type="submit" class="primary-button">Import selected sales</button>
                </div>
            </form>
            <script>
                const form = document.querySelector('#sales-review');
                const currency = new Intl.NumberFormat('en-PH', { style: 'currency', currency: 'PHP' });
                const choices = form.querySelectorAll('input[type=checkbox]');
                function updateSelection() {
                    let count = 0;
                    let cents = 0;
                    for (const choice of choices) {
                        if (choice.checked && !choice.disabled) {
                            count++;
                            cents += Number(choice.dataset.cents);
                        }
                    }
                    form.querySelector('output').value = count + ' of ' + choices.length + ' selected · ' + currency.format(cents / 100);
                    form.querySelector('button').disabled = count === 0;
                }
                form.addEventListener('change', updateSelection);
                form.addEventListener('submit', () => { form.querySelector('button').disabled = true; });
                window.addEventListener('pageshow', updateSelection);
                updateSelection();
            </script>
        @else
            <form class="data-panel upload" method="POST" enctype="multipart/form-data" action="{{ route('admin.historical-sales.preview') }}">
                @csrf
                <label for="sheet">Sales CSV file</label>
                <input id="sheet" type="file" name="sheet" accept=".csv,text/csv" aria-describedby="format privacy" required>
                <p class="guide" id="format">
                    Use these column names in the first row.
                    <code>Date,Customer,Product,Qty,Unit Price,Total Sales,Notes</code>
                    Use YYYY-MM-DD or MM/DD/YYYY for dates. Upload up to 500 sales per file (1 MB).
                </p>
                <p class="guide" id="privacy">Customer names appear only during review. Imported sales do not create customer or order records.</p>
                <button class="primary-button" type="submit">Preview sales</button>
            </form>
        @endif
    </main>
</body>
</html>
