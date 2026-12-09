@props(['order', 'item' => null])
@php($scheduledAt = \Carbon\CarbonImmutable::parse($order['schedule']))
<button class="agenda-order" type="button" data-order-id="{{ $order['id'] }}">
    <time datetime="{{ $order['schedule'] }}"><strong>{{ $scheduledAt->format('M j') }}</strong><span>{{ $scheduledAt->format('g:i A') }}</span></time>
    <span class="agenda-customer">
        @if ($item)
            <strong>{{ $item['name'] }} ({{ $item['weight'] }}) · {{ $item['flavor'] }}</strong>
            <small>{{ $order['customer'] }} · {{ $order['fulfillment'] }}</small>
        @else
            <strong>{{ $order['customer'] }}</strong>
            <small>{{ $order['package'] }} · {{ $order['fulfillment'] }}</small>
        @endif
    </span>
    <span class="status-badge" data-status="{{ $order['status'] }}">{{ $order['status'] }}</span>
    <span class="agenda-total">
        ₱{{ number_format($item ? $item['line_total'] : $order['total']) }}
        @if (! $item && $order['status'] === 'Completed' && $order['remaining_balance'] > 0)
            <small>₱{{ number_format($order['remaining_balance']) }} due</small>
        @endif
    </span>
    <span class="material-symbols-rounded" aria-hidden="true">chevron_right</span>
</button>
