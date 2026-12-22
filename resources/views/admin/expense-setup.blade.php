<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Set up expenses | Toño's Bellyssimo Admin</title>
    <x-favicon />
    <x-admin-fonts />
    <link rel="stylesheet" href="{{ asset('css/admin-orders.css') }}">
</head>
<body>
    <main class="page-wrap">
        <p class="eyebrow">Toño's Bellyssimo</p>
        <h1>Set up expenses</h1>
        <p>Create the expense table and connect your tracker to completed orders. Existing orders stay unchanged.</p>
        <form method="POST" action="{{ route('admin.expenses.setup') }}">
            @csrf
            <button type="submit" class="primary-button">Enable expense tracker</button>
            <a class="secondary-button" href="{{ route('admin.dashboard') }}">Back to dashboard</a>
        </form>
    </main>
</body>
</html>
