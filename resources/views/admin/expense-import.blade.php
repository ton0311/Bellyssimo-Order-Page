<dialog id="sheet-import" aria-labelledby="sheet-title">
    <form id="sheet-form" method="POST" action="{{ route('admin.expenses.import.store') }}"
          data-preview="{{ route('admin.expenses.import.preview') }}">
        @csrf
        <div class="dialog-head">
            <div><p class="eyebrow">Expenses</p><h2 id="sheet-title">Import from Google Sheets</h2></div>
            <button type="button" class="icon-button" data-close aria-label="Close import"><span class="material-symbols-rounded" aria-hidden="true">close</span></button>
        </div>

        <div id="sheet-source" class="sheet-body">
            <p>Copy your expense rows in Google Sheets, including the header, and paste them below. Private sheets can stay private.</p>
            <div class="sheet-example">
                <strong>Date · Category · Description · Amount · Notes</strong>
                <small>Notes are optional. You can also use Quantity and Unit price in place of Amount.</small>
            </div>
            <label>Paste cells or a Google Sheets tab link
                <textarea id="sheet-input" rows="5" spellcheck="false" placeholder="Paste your rows here" aria-describedby="sheet-hint" required></textarea>
            </label>
            <small id="sheet-hint">Links work for tabs readable without signing in. You can also choose a CSV file exported from Google Sheets.</small>
            <div class="sheet-options">
                <label>CSV file (optional)<input type="file" id="sheet-file" accept=".csv,text/csv"></label>
                <label>Date format
                    <select id="sheet-date">
                        <option value="mdy">Month / Day / Year</option>
                        <option value="dmy">Day / Month / Year</option>
                    </select>
                </label>
            </div>
            <small>Up to 1,000 entries or 1 MB per import. Previewing saves nothing.</small>
        </div>

        <div id="sheet-review" hidden>
            <div class="sheet-summary">
                <div>
                    <strong id="sheet-count" aria-live="polite"></strong>
                    <p id="sheet-issues"></p>
                </div>
                <select id="sheet-filter" aria-label="Filter imported rows">
                    <option value="all">All rows</option>
                    <option value="review">Flagged rows</option>
                    <option value="selected">Selected</option>
                </select>
            </div>
            <label class="sheet-all"><input id="sheet-all" type="checkbox">Select all eligible rows</label>
            <div id="sheet-rows" tabindex="0" role="region" aria-label="Expenses to import"></div>
        </div>

        <p role="alert" class="expense-error" id="sheet-error"></p>
        <div class="dialog-actions">
            <button type="button" data-close id="sheet-cancel" class="secondary-button">Cancel</button>
            <button type="button" id="sheet-back" class="secondary-button" hidden>Back</button>
            <button type="submit" id="sheet-submit" class="primary-button">Preview expenses</button>
        </div>
    </form>
</dialog>

<template id="sheet-row">
    <div class="sheet-row">
        <input type="checkbox">
        <div class="sheet-description">
            <small class="sheet-date"></small>
            <strong></strong>
            <input type="text" maxlength="255" placeholder="Enter description" hidden>
            <small class="sheet-notes"></small>
            <small class="sheet-warning"></small>
        </div>
        <b class="sheet-amount"></b>
        <label><span></span>
            <select>
                <option value="">Choose category</option>
                @foreach ($categories as $category)
                    <option>{{ $category }}</option>
                @endforeach
            </select>
        </label>
    </div>
</template>
