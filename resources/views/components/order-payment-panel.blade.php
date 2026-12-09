<section class="payment-panel" id="order-payment-received" aria-labelledby="payment-received-heading" hidden>
    <h3 id="payment-received-heading" tabindex="-1">Payment summary</h3>
    <dl class="payment-summary">
        <div><dt>Order total</dt><dd id="payment-summary-total"></dd></div>
        <div><dt>Discount</dt><dd id="payment-discount"></dd></div>
        <div><dt>Total received</dt><dd id="payment-amount-paid"></dd></div>
        <div class="balance"><dt>Balance due</dt><dd id="payment-balance"></dd></div>
    </dl>
    <div class="payment-actions" id="payment-actions">
        <button class="primary-button" type="button" id="record-payment" aria-controls="payment-form" aria-expanded="false">Record payment</button>
        <button class="secondary-button" type="button" id="edit-payment" aria-controls="payment-form" aria-expanded="false">Edit payment</button>
    </div>
    <form id="payment-form" aria-labelledby="payment-entry-title" hidden>
        <h4 id="payment-entry-title"></h4>
        <label id="payment-edit-choice" for="payment-edit-target" hidden>What to edit
            <select id="payment-edit-target"></select>
        </label>
        <label for="payment-entry-amount" id="payment-entry-label">Amount received now</label>
        <div class="payment-amount-entry">
            <span class="currency-input"><b aria-hidden="true">₱</b><input id="payment-entry-amount" type="number" min="1" step="1" inputmode="numeric" aria-describedby="payment-entry-help" required></span>
            <button class="secondary-button" type="button" id="use-full-balance">Use full balance</button>
        </div>
        <div id="payment-entry-details" class="payment-entry-details">
            <label>Payment method<select id="payment-entry-method"><option>Cash</option><option>GCash</option></select></label>
            <label>Date received<input id="payment-entry-date" type="date" required></label>
        </div>
        <small id="payment-entry-help"></small>
        <strong id="payment-preview" class="payment-preview" aria-live="polite"></strong>
        <div class="payment-actions">
            <button class="primary-button" type="submit" id="save-payment-entry">Save payment</button>
            <button class="secondary-button" type="button" id="payment-entry-cancel">Cancel</button>
        </div>
    </form>
    <p id="payment-entry-feedback" role="status"></p>
    <details class="payment-history" id="payment-history">
        <summary>Payment history</summary>
        <ol id="payment-history-list"></ol>
    </details>
</section>
