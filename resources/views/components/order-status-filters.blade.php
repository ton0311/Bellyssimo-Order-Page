@props(['dashboard'])
@php($labels = ['all' => 'All', 'Pending confirmation' => 'Pending'])
@foreach (['all' => $dashboard['total_orders'], ...$dashboard['status_counts'], 'Completed with balance' => $dashboard['completed_with_balance']] as $status => $count)
    <button type="button" data-order-filter="{{ $status }}" aria-pressed="{{ $status === 'all' ? 'true' : 'false' }}">
        {{ $labels[$status] ?? $status }} <span>{{ $count }}</span>
    </button>
@endforeach
