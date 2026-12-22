(() => {
    const dialog = document.querySelector('#sheet-import');
    const form = dialog.querySelector('form');
    const source = document.querySelector('#sheet-source');
    const input = document.querySelector('#sheet-input');
    const file = document.querySelector('#sheet-file');
    const dateOrder = document.querySelector('#sheet-date');
    const review = document.querySelector('#sheet-review');
    const list = document.querySelector('#sheet-rows');
    const template = document.querySelector('#sheet-row');
    const submit = document.querySelector('#sheet-submit');
    const back = document.querySelector('#sheet-back');
    const cancel = document.querySelector('#sheet-cancel');
    const error = document.querySelector('#sheet-error');
    const selectAll = document.querySelector('#sheet-all');
    const filter = document.querySelector('#sheet-filter');
    const money = new Intl.NumberFormat('en-PH', { style: 'currency', currency: 'PHP' });
    const dates = new Intl.DateTimeFormat('en-PH', { month: 'short', day: 'numeric', year: 'numeric', timeZone: 'UTC' });
    let entries = [];
    let snapshot = null;
    let busy = false;

    function updateSelection() {
        let eligible = 0, duplicates = 0, invalid = 0, unassigned = 0, selected = 0, cents = 0;
        for (const { row, checkbox, element, missing } of entries) {
            const actionable = !row.error && !row.duplicate && !missing();
            if (row.error) invalid++;
            else if (row.duplicate) duplicates++;
            else if (!actionable) unassigned++;
            else eligible++;
            if (checkbox.disabled && actionable) checkbox.checked = true;
            checkbox.disabled = !actionable;
            if (!actionable) checkbox.checked = false;
            if (checkbox.checked) {
                selected++;
                cents += row.amount_cents;
            }
            const flagged = row.error || row.duplicate || !row.category || !row.description;
            element.hidden = (filter.value === 'selected' && !checkbox.checked) || (filter.value === 'review' && !flagged);
        }
        selectAll.disabled = eligible === 0 || filter.value !== 'all';
        selectAll.checked = selected > 0 && selected === eligible;
        selectAll.indeterminate = selected > 0 && selected < eligible;
        document.querySelector('#sheet-count').textContent = selected + ' of ' + entries.length + ' selected · ' + money.format(cents / 100);
        const issues = [];
        if (duplicates) issues.push(duplicates + (duplicates === 1 ? ' possible duplicate' : ' possible duplicates'));
        if (invalid) issues.push(invalid + ' invalid');
        if (unassigned) issues.push(unassigned + ' incomplete');
        document.querySelector('#sheet-issues').textContent = issues.length
            ? 'Skipped · ' + issues.join(' · ')
            : 'Review the amounts and categories before importing.';
        list.classList.toggle('no-matches', !entries.some(entry => !entry.element.hidden));
        submit.textContent = 'Import ' + selected + (selected === 1 ? ' expense' : ' expenses');
        submit.disabled = busy || !selected;
    }

    function createEntry(row) {
        const element = template.content.firstElementChild.cloneNode(true);
        const checkbox = element.querySelector('[type=checkbox]');
        const description = element.querySelector('[type=text]');
        const category = element.querySelector('select');
        const date = row.error ? row.spent_on : dates.format(new Date(row.spent_on + 'T00:00:00Z'));
        element.querySelector('.sheet-date').textContent = 'Row ' + row.row + ' · ' + date;
        element.querySelector('strong').textContent = row.description;
        description.hidden = Boolean(row.description || row.error);
        description.setAttribute('aria-label', 'Description for row ' + row.row);
        element.querySelector('.sheet-notes').textContent = [
            row.quantity && row.unit_price_cents ? Number(row.quantity) + ' × ' + money.format(row.unit_price_cents / 100) : '',
            row.notes,
        ].filter(Boolean).join(' · ');
        element.querySelector('.sheet-amount').textContent = row.amount_cents === null ? '—' : money.format(row.amount_cents / 100);
        element.querySelector('label span').textContent = row.source_category || 'No category';
        checkbox.setAttribute('aria-label', 'Include row ' + row.row + ' ' + row.description);
        category.setAttribute('aria-label', 'Category for row ' + row.row);
        category.value = row.category;
        category.disabled = Boolean(row.error || row.duplicate);
        const warning = element.querySelector('.sheet-warning');
        const missing = () => !category.value || (!row.description && !description.value.trim());
        function showWarning() {
            warning.textContent = row.error || (row.duplicate ? 'Possible duplicate · same date, description and amount' : '')
                || (missing() ? 'Complete the missing details to include this row.' : '');
        }
        checkbox.checked = true;
        showWarning();
        category.addEventListener('change', showWarning);
        description.addEventListener('input', () => {
            showWarning();
            updateSelection();
        });
        return { row, element, checkbox, category, description, missing };
    }

    function showReview(data) {
        snapshot = data;
        error.textContent = '';
        source.hidden = cancel.hidden = input.disabled = Boolean(data);
        review.hidden = back.hidden = !data;
        dialog.classList.toggle('reviewing', Boolean(data));
        document.querySelector('#sheet-title').textContent = data ? 'Review expenses' : 'Import from Google Sheets';
        entries = data ? data.rows.map(createEntry) : [];
        list.replaceChildren(...entries.map(entry => entry.element));
        filter.value = 'all';
        if (data) {
            updateSelection();
            list.scrollTop = 0;
            filter.focus();
        } else {
            submit.textContent = 'Preview expenses';
            submit.disabled = false;
            if (dialog.open) input.focus();
        }
    }

    document.querySelector('#import-expenses').addEventListener('click', () => {
        dialog.showModal();
        input.focus();
    });
    dialog.addEventListener('cancel', event => { if (busy) event.preventDefault(); });
    dialog.addEventListener('close', () => {
        form.reset();
        showReview(null);
    });
    back.addEventListener('click', () => showReview(null));
    list.addEventListener('change', updateSelection);
    filter.addEventListener('change', updateSelection);
    selectAll.addEventListener('change', () => {
        for (const { checkbox } of entries) {
            if (!checkbox.disabled) checkbox.checked = selectAll.checked;
        }
        updateSelection();
    });

    input.addEventListener('input', () => {
        file.value = '';
        error.textContent = '';
    });
    file.addEventListener('change', async () => {
        const selected = file.files[0];
        if (!selected) return;
        error.textContent = '';
        input.value = '';
        submit.disabled = true;
        try {
            if (selected.size > 1048576) throw new Error('Choose a CSV file of 1 MB or less.');
            const text = new TextDecoder('utf-8', { fatal: true }).decode(await selected.arrayBuffer());
            if (file.files[0] === selected) input.value = text;
        } catch (failure) {
            if (file.files[0] === selected) {
                file.value = '';
                error.textContent = failure instanceof TypeError ? 'Choose a UTF-8 CSV file from Google Sheets.' : failure.message;
            }
        } finally {
            submit.disabled = false;
        }
    });

    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (busy) return;
        const saving = Boolean(snapshot);
        const data = { sheet: saving ? snapshot.sheet : input.value, date_order: dateOrder.value };
        if (saving) {
            const selected = entries.filter(entry => entry.checkbox.checked);
            if (!selected.length) return;
            data.selected = Object.fromEntries(selected.map(({ row, category }) => [row.row, category.value]));
            data.descriptions = Object.fromEntries(selected.filter(entry => !entry.row.description)
                .map(({ row, description }) => [row.row, description.value.trim()]));
        }
        busy = true;
        error.textContent = '';
        form.setAttribute('aria-busy', 'true');
        source.inert = review.inert = true;
        form.querySelectorAll('button').forEach(button => { button.disabled = true; });
        submit.textContent = saving ? 'Importing…' : 'Checking…';
        let result;
        try {
            const response = await fetch(saving ? form.action : form.dataset.preview, {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': form.elements._token.value,
                },
                body: JSON.stringify(data),
            });
            if (response.status === 401 || response.status === 419 || response.redirected) {
                throw new Error('Your session expired. Refresh the page and sign in again.');
            }
            if (response.status === 429) throw new Error('Please wait a minute before previewing more rows.');
            if (response.status === 413) throw new Error('Choose a smaller range of rows.');
            const payload = await response.json();
            if (!response.ok) throw new Error(Object.values(payload.errors ?? {})[0]?.[0] || 'Unable to read this sheet.');
            result = payload;
        } catch (failure) {
            error.textContent = failure instanceof TypeError || failure instanceof SyntaxError
                ? 'Could not verify the response. Check your expense history before retrying.' : failure.message;
        } finally {
            busy = false;
            form.removeAttribute('aria-busy');
            source.inert = review.inert = false;
            form.querySelectorAll('button').forEach(button => { button.disabled = false; });
            if (saving) updateSelection();
            else submit.textContent = 'Preview expenses';
        }
        if (!result) return;
        if (!saving) {
            showReview(result);
            return;
        }
        const url = new URL(location.href);
        url.search = new URLSearchParams({ period: 'monthly', date: result.spent_on });
        const expenseNotice = result.imported + (result.imported === 1 ? ' expense imported.' : ' expenses imported.');
        history.replaceState({ ...history.state, expenseNotice }, '', url);
        location.reload();
    });
})();
