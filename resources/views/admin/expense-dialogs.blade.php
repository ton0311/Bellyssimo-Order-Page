<dialog id="period-dialog" aria-labelledby="period-title">
    <form method="GET" action="{{ route('admin.expenses.index') }}">
        <div class="dialog-head">
            <h2 id="period-title">Choose dates</h2>
            <button type="button" data-close class="icon-button" aria-label="Close"><span class="material-symbols-rounded" aria-hidden="true">close</span></button>
        </div>
        <input type="hidden" name="period">
        <div class="form-grid" id="anchor-fields">
            <label class="full"><span id="anchor-label">Date</span>
                <input type="date" name="date" value="{{ $date->toDateString() }}" min="1000-01-01" max="9999-12-31" required>
            </label>
        </div>
        <div class="form-grid" id="range-fields">
            <label>From<input type="date" name="from" value="{{ $start->toDateString() }}" min="1000-01-01" max="9999-12-31" required></label>
            <label>To<input type="date" name="to" value="{{ $end->toDateString() }}" min="1000-01-01" max="9999-12-31" required></label>
        </div>
        <div class="dialog-actions">
            <a href="{{ route('admin.expenses.index') }}" class="secondary-button">This month</a>
            <button class="primary-button" type="submit">Apply</button>
        </div>
    </form>
</dialog>

<dialog id="expense-dialog" aria-labelledby="expense-title">
    <form id="expense-form" method="POST" action="{{ route('admin.expenses.store') }}"
          data-from="{{ $start->toDateString() }}" data-to="{{ $end->toDateString() }}">
        @csrf
        <div class="dialog-head">
            <h2 id="expense-title">Add expense</h2>
            <button type="button" class="icon-button" data-close aria-label="Close"><span class="material-symbols-rounded" aria-hidden="true">close</span></button>
        </div>

        <div class="form-grid">
            <label class="full">Description
                <input name="description" placeholder="e.g. Pork belly" maxlength="255" required autofocus>
            </label>
            <label>Category
                <select name="category" required>
                    <option value="">Choose category</option>
                    @foreach ($categories as $category)
                        <option>{{ $category }}</option>
                    @endforeach
                </select>
            </label>
            <label>Expense date
                <input type="date" name="spent_on" min="1000-01-01" max="9999-12-31" required value="{{ $today->betweenIncluded($start, $end) ? $today->toDateString() : $start->toDateString() }}">
            </label>
            <fieldset class="entry-modes full">
                <legend class="sr-only">How to enter the amount</legend>
                <label><input type="radio" name="mode" value="total" checked> Total amount</label>
                <label><input type="radio" name="mode" value="itemized"> Quantity × price</label>
            </fieldset>
            <label class="full" id="expense-total-input">Amount (₱)
                <input type="number" min="0.01" max="9999999.99" step="0.01" inputmode="decimal" name="amount" placeholder="0.00" required>
            </label>
            <label data-itemized hidden>Quantity
                <input type="number" min="0.001" max="999999.999" step="0.001" inputmode="decimal" name="quantity" placeholder="e.g. 3.5" required disabled>
            </label>
            <label data-itemized hidden>Unit price (₱)
                <input type="number" min="0.01" max="9999999.99" step="0.01" inputmode="decimal" name="unit_price" placeholder="0.00" required disabled>
            </label>
            <div id="calculated-total" class="full" hidden>Total amount <output id="expense-preview" aria-live="polite"></output></div>
            <label class="full">Notes (optional)
                <textarea name="notes" rows="2" maxlength="1000" placeholder="Supplier, receipt number or other details"></textarea>
            </label>
        </div>
        <p role="alert" class="expense-error"></p>
        <div class="dialog-actions">
            <button type="button" class="danger-button" id="remove-expense" hidden>Delete</button>
            <button type="button" class="secondary-button" data-close>Cancel</button>
            <button type="submit" class="primary-button">Save expense</button>
        </div>
    </form>
</dialog>

<dialog id="delete-expense-dialog" class="confirm-dialog" aria-labelledby="delete-expense-title">
    <form>
        <div class="dialog-head"><h2 id="delete-expense-title">Delete expense?</h2></div>
        <div class="delete-dialog-copy">
            <span class="material-symbols-rounded" aria-hidden="true">delete</span>
            <div><strong id="delete-description"></strong><p>This will remove the expense from your records and recalculate profit.</p></div>
        </div>
        <p role="alert" class="expense-error"></p>
        <div class="dialog-actions">
            <button type="button" data-close class="secondary-button" autofocus>Cancel</button>
            <button type="submit" class="danger-button confirm-delete">Delete expense</button>
        </div>
    </form>
</dialog>
