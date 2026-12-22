const sidebar = document.querySelector('#sidebar');
const backdrop = document.querySelector('#sidebar-backdrop');
const menu = document.querySelector('#menu-button');
function setMenu(open) {
    sidebar.classList.toggle('open', open);
    backdrop.classList.toggle('show', open);
    menu.setAttribute('aria-expanded', String(open));
    if (open) sidebar.querySelector('a').focus();
    else menu.focus();
}
menu.addEventListener('click', () => setMenu(!sidebar.classList.contains('open')));
backdrop.addEventListener('click', () => setMenu(false));
document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape' && sidebar.classList.contains('open')) setMenu(false);
});
document.querySelectorAll('[data-close]').forEach((button) => {
    button.addEventListener('click', () => button.closest('dialog').close());
});

function toggleInputs(group, visible) {
    group.hidden = !visible;
    group.querySelectorAll('input').forEach((input) => { input.disabled = !visible; });
}

const picker = document.querySelector('#period-dialog');
const dates = picker.querySelector('form').elements;
document.querySelectorAll('[data-picker]').forEach((button) => {
    button.addEventListener('click', () => {
        const period = button.dataset.picker;
        dates.period.value = period;
        toggleInputs(document.querySelector('#range-fields'), period === 'custom');
        toggleInputs(document.querySelector('#anchor-fields'), period !== 'custom');
        document.querySelector('#anchor-label').textContent = {
            daily: 'Date', weekly: 'Week containing', monthly: 'Month containing', yearly: 'Year containing',
        }[period] ?? 'Date';
        dates.to.min = dates.from.value;
        picker.showModal();
        (period === 'custom' ? dates.from : dates.date).focus();
    });
});
dates.from.addEventListener('input', () => { dates.to.min = dates.from.value; });

const currency = new Intl.NumberFormat('en-PH', { style: 'currency', currency: 'PHP' });
const editor = document.querySelector('#expense-dialog');
const form = document.querySelector('#expense-form');
const fields = form.elements;
const removeButton = document.querySelector('#remove-expense');
const deleteDialog = document.querySelector('#delete-expense-dialog');
const preview = document.querySelector('#expense-preview');
let editing = null;

function calculateTotal() {
    const quantity = fields.quantity;
    const price = fields.unit_price;
    if (!quantity.validity.valid || !price.validity.valid) {
        preview.value = '—';
        return;
    }
    const thousandths = Math.round(quantity.valueAsNumber * 1000);
    const unitCents = Math.round(price.valueAsNumber * 100);
    const cents = Math.round(thousandths * unitCents / 1000);
    preview.value = currency.format(cents / 100);
}

function showMode() {
    const itemized = fields.mode.value === 'itemized';
    toggleInputs(document.querySelector('#expense-total-input'), !itemized);
    form.querySelectorAll('[data-itemized]').forEach((label) => toggleInputs(label, itemized));
    document.querySelector('#calculated-total').hidden = !itemized;
    if (itemized) calculateTotal();
}

form.querySelectorAll('[name=mode]').forEach((radio) => radio.addEventListener('change', showMode));
fields.quantity.addEventListener('input', calculateTotal);
fields.unit_price.addEventListener('input', calculateTotal);

function openEditor(button) {
    form.reset();
    form.querySelector('[role=alert]').textContent = '';
    editing = button;
    removeButton.hidden = !editing;
    document.querySelector('#expense-title').textContent = editing ? 'Edit expense' : 'Add expense';
    if (editing) {
        const entry = JSON.parse(button.dataset.entry);
        fields.description.value = entry.description;
        fields.category.value = entry.category;
        fields.spent_on.value = entry.spent_on;
        fields.notes.value = entry.notes ?? '';
        fields.amount.value = (entry.amount_cents / 100).toFixed(2);
        if (entry.quantity !== null) {
            fields.mode.value = 'itemized';
            fields.quantity.value = Number(entry.quantity);
            fields.unit_price.value = (entry.unit_price_cents / 100).toFixed(2);
        }
    }
    showMode();
    editor.showModal();
}

document.querySelector('#new-expense').addEventListener('click', () => openEditor(null));
document.querySelectorAll('[data-edit]').forEach((button) => {
    button.addEventListener('click', () => openEditor(button));
});
removeButton.addEventListener('click', () => {
    const entry = JSON.parse(editing.dataset.entry);
    document.querySelector('#delete-description').textContent = entry.description + ' · ' + currency.format(entry.amount_cents / 100);
    deleteDialog.querySelector('[role=alert]').textContent = '';
    deleteDialog.showModal();
});

const { expenseNotice, ...previousState } = history.state ?? {};
if (expenseNotice) {
    const toast = document.querySelector('#expense-notice');
    toast.textContent = expenseNotice;
    toast.classList.add('show');
    history.replaceState(previousState, '');
    window.setTimeout(() => toast.classList.remove('show'), 4000);
}

function refreshReport(payload) {
    const url = new URL(location.href);
    const spentOn = payload.expense?.spent_on;
    if (spentOn && (spentOn < form.dataset.from || spentOn > form.dataset.to)) {
        url.search = new URLSearchParams({ period: 'monthly', date: spentOn });
    } else if (spentOn && !editing) {
        url.searchParams.delete('page');
    }
    history.replaceState({ ...history.state, expenseNotice: payload.message }, '', url);
    location.reload();
}

async function saveExpense(event) {
    event.preventDefault();
    const active = event.currentTarget;
    const errorBox = active.querySelector('[role=alert]');
    const dialog = active.closest('dialog');
    const deleting = dialog === deleteDialog;
    const data = new FormData(form);
    if (editing) data.set('_method', deleting ? 'DELETE' : 'PATCH');
    errorBox.textContent = '';
    const preventClose = (e) => e.preventDefault();
    dialog.addEventListener('cancel', preventClose);
    active.querySelectorAll('button').forEach((button) => { button.disabled = true; });
    try {
        const response = await fetch(editing ? editing.dataset.edit : form.action, {
            method: 'POST',
            headers: { Accept: 'application/json' },
            body: data,
        });
        if (response.status === 401 || response.status === 419 || response.redirected) {
            throw new Error('Your session expired. Refresh the page and sign in again.');
        }
        const payload = await response.json();
        if (!response.ok) {
            const [name, messages] = Object.entries(payload.errors ?? {})[0] ?? [];
            if (!deleting && name) fields.namedItem(name)?.focus();
            throw new Error(messages?.[0] ?? payload.message ?? 'Could not save this change.');
        }
        refreshReport(payload);
    } catch (error) {
        errorBox.textContent = error.message;
        dialog.removeEventListener('cancel', preventClose);
        active.querySelectorAll('button').forEach((button) => { button.disabled = false; });
    }
}

form.addEventListener('submit', saveExpense);
deleteDialog.querySelector('form').addEventListener('submit', saveExpense);
window.addEventListener('pageshow', (event) => {
    if (event.persisted) location.reload();
});
