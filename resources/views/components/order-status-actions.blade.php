<div id="order-status-actions" role="group" aria-label="Order status actions" hidden>
    <button type="button" class="primary-button" data-from-status="Pending confirmation" data-order-status="Confirmed" hidden>Accept order</button>
    <button type="button" class="secondary-button" data-from-status="Pending confirmation" data-order-status="Declined" hidden>Decline order</button>
    <button type="button" class="primary-button" data-from-status="Confirmed" data-order-status="Completed" aria-controls="completion-payment-form" hidden>Complete order</button>
    <button type="button" class="secondary-button" data-from-status="Confirmed" data-order-status="Cancelled" hidden>Cancelled</button>
    <form id="completion-payment-form" aria-label="Complete order" hidden>
        <label for="completion-amount-paid">Final payment received (₱)</label>
        <small id="completion-total"></small>
        <input id="completion-amount-paid" name="amount_paid" class="completion-amount" type="number" min="0" step="1" inputmode="numeric" aria-describedby="completion-total completion-payment-help" required>
        <small id="completion-payment-help">Include any deposit. A lower total records a discount and settles the order.</small>
        <div class="completion-buttons">
            <button type="button" class="secondary-button" id="cancel-completion">Back</button>
            <button type="submit" class="primary-button">Save and complete</button>
        </div>
    </form>
</div>
