window.bindOrderPayments = function ({ getOrder, canEditPayment, onSaved, onConflict, showToast, escapeHtml, money, paymentUrl, csrfToken }) {
    const panel = document.querySelector('#order-payment-received');
    const form = document.querySelector('#payment-form');
    const amount = document.querySelector('#payment-entry-amount');
    const method = document.querySelector('#payment-entry-method');
    const date = document.querySelector('#payment-entry-date');
    const fullBalance = document.querySelector('#use-full-balance');
    const preview = document.querySelector('#payment-preview');
    const feedback = document.querySelector('#payment-entry-feedback');
    const submit = document.querySelector('#save-payment-entry');
    const cancel = document.querySelector('#payment-entry-cancel');
    const history = document.querySelector('#payment-history');
    const recordButton = document.querySelector('#record-payment');
    const editButton = document.querySelector('#edit-payment');
    const target = document.querySelector('#payment-edit-target');
    const historyLabels = {
        payment: 'Payment received', adjustment: 'Receipt correction', discount: 'Discount set to',
        opening: 'Previously recorded payments', opening_discount: 'Previously recorded discount',
    };
    const displayDate = new Intl.DateTimeFormat('en-PH', { dateStyle: 'medium', timeZone: 'Asia/Manila' });
    const inputDate = new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Manila', year: 'numeric', month: '2-digit', day: '2-digit' });
    let mode = null;
    let displayedOrder = null;
    let selectedReceipt = null;
    let saving = false;
    let lastAttempt = null;

    function updatePreview() {
        preview.textContent = '';
        const order = getOrder();
        if (mode === 'edit_payment') {
            submit.textContent = 'Save payment changes';
            if (amount.value !== '' && Number(amount.value) === 0 && selectedReceipt.amount > 0) submit.textContent = 'Void payment';
            if (Number(amount.value) > 0 && selectedReceipt.amount === 0) submit.textContent = 'Restore payment';
        }
        if (!order || !mode || amount.value === '') return;
        const value = Number(amount.value);
        if (!Number.isInteger(value) || value < Number(amount.min) || value > Number(amount.max)) return;
        let balance = order.remaining_balance - value;
        if (mode === 'edit_payment') balance += selectedReceipt.amount;
        if (mode === 'set_discount') balance = order.total - order.amount_paid - value;
        if (mode === 'correct_received') balance = order.total - (order.discount_amount ?? 0) - value;
        preview.textContent = `Balance after saving: ${money.format(balance)}`;
    }

    function renderActions(order) {
        const editable = canEditPayment(order);
        document.querySelector('#payment-actions').hidden = !editable;
        recordButton.disabled = !editable || saving || !(order?.remaining_balance > 0);
        editButton.disabled = !editable || saving;
        recordButton.setAttribute('aria-expanded', String(mode === 'record_payment'));
        editButton.setAttribute('aria-expanded', String(Boolean(mode) && mode !== 'record_payment'));
        form.hidden = !mode || !editable;
        submit.disabled = saving;
        cancel.disabled = saving;
        amount.disabled = saving;
        fullBalance.disabled = saving;
        target.disabled = saving || mode === 'record_payment';
        const itemized = mode === 'record_payment' || mode === 'edit_payment';
        method.disabled = saving || !itemized;
        date.disabled = saving || !itemized;
    }

    function receiptDetails(receipt) {
        const recorded = receipt.paid_on ? displayDate.format(new Date(receipt.paid_on + 'T12:00:00+08:00')) : 'Date unavailable';
        return [recorded, receipt.payment_method].filter(Boolean).join(' · ');
    }

    function receiptLabel(receipt) {
        const type = receipt.is_down_payment ? 'Down payment' : 'Payment';
        return `${type} #${receipt.receipt_id}${receipt.amount === 0 ? ' (voided)' : ''}`;
    }

    function receiptChanges(entry) {
        if (!entry.edits?.length) return '';
        const changes = [...entry.edits].reverse().map(({ changed_on, before, after }) => {
            const describe = (receipt) => escapeHtml(`${money.format(receipt.amount)} · ${receiptDetails(receipt)}`);
            const changed = escapeHtml(receiptDetails({ paid_on: changed_on }));
            return `<p>${changed}<small>From ${describe(before)}</small><small>To ${describe(after)}</small></p>`;
        }).join('');
        return `<details class="receipt-changes"><summary>${entry.edits.length} ${entry.edits.length === 1 ? 'change' : 'changes'}</summary>${changes}</details>`;
    }

    function render(order) {
        const changed = displayedOrder?.id !== order?.id;
        const receiptChanged = mode === 'edit_payment' && order?.payment_history?.find((entry) => entry.receipt_id === selectedReceipt.receipt_id)?.revision !== selectedReceipt.revision;
        if (changed || receiptChanged || displayedOrder?.amount_paid !== order?.amount_paid || displayedOrder?.discount_amount !== order?.discount_amount
            || displayedOrder?.total !== order?.total || displayedOrder?.status !== order?.status) {
            mode = null;
            selectedReceipt = null;
            lastAttempt = null;
            feedback.textContent = '';
        }
        if (changed) history.open = false;
        displayedOrder = order;
        panel.hidden = !order;
        renderActions(order);
        if (!order) return;
        document.querySelector('#payment-summary-total').textContent = money.format(order.total);
        document.querySelector('#payment-discount').textContent = money.format(order.discount_amount ?? 0);
        document.querySelector('#payment-amount-paid').textContent = money.format(order.amount_paid);
        document.querySelector('#payment-balance').textContent = money.format(order.remaining_balance);
        const entries = order.payment_history ?? [];
        document.querySelector('#payment-history-list').innerHTML = entries.length ? [...entries].reverse().map((entry) => {
            const label = entry.kind === 'payment' && entry.receipt_id != null ? receiptLabel(entry) : historyLabels[entry.kind] ?? 'Adjustment';
            const signed = entry.kind === 'adjustment' && entry.amount > 0 ? '+' : '';
            return `<li><div><strong>${escapeHtml(label)}</strong><small>${escapeHtml(receiptDetails(entry))}</small>${receiptChanges(entry)}</div><b>${signed}${money.format(entry.amount)}</b></li>`;
        }).join('') : '<li class="empty-history">No payment or discount entries yet.</li>';
    }

    function openEntry(action, receipt = null) {
        const order = getOrder();
        if (!canEditPayment(order) || saving) return;
        mode = action;
        selectedReceipt = receipt;
        const recording = action === 'record_payment';
        const discount = order.discount_amount ?? 0;
        const field = {
            record_payment: {
                label: 'Amount received now (₱)', help: 'Enter only this payment.', submit: 'Save payment',
                value: '', max: order.remaining_balance,
            },
            edit_payment: {
                label: 'Receipt amount (₱)', help: 'Enter ₱0 to void this receipt.', submit: 'Save payment changes',
                value: receipt?.amount, max: order.remaining_balance + (receipt?.amount ?? 0),
            },
            set_discount: {
                label: 'Discount amount (₱)', help: 'Enter the discount for the whole order. Use ₱0 to remove it.', submit: 'Save discount',
                value: discount, max: order.total - order.amount_paid,
            },
            correct_received: {
                label: 'Correct total received (₱)', help: 'Enter the total actually received across all payments. This adds a correction to the history.', submit: 'Save correction',
                value: order.amount_paid, max: order.total - discount,
            },
        }[action];
        document.querySelector('#payment-entry-title').textContent = recording ? 'Record payment' : 'Edit payment';
        document.querySelector('#payment-edit-choice').hidden = recording;
        document.querySelector('#payment-entry-label').textContent = field.label;
        document.querySelector('#payment-entry-help').textContent = field.help;
        submit.textContent = field.submit;
        amount.min = recording ? 1 : 0;
        amount.max = field.max;
        amount.value = field.value;
        method.value = receipt?.payment_method ?? (order.payment_method === 'GCash' ? 'GCash' : 'Cash');
        date.max = inputDate.format(new Date());
        date.value = receipt?.paid_on ?? date.max;
        fullBalance.hidden = !recording;
        document.querySelector('#payment-entry-details').hidden = !recording && action !== 'edit_payment';
        feedback.textContent = '';
        renderActions(order);
        updatePreview();
        if (recording) amount.focus();
    }

    function openSelectedTarget() {
        if (target.value === 'discount') return openEntry('set_discount');
        if (target.value === 'legacy') return openEntry('correct_received');
        const receipt = getOrder()?.payment_history?.find((entry) => entry.kind === 'payment' && target.value === `receipt:${entry.receipt_id}`);
        if (receipt) openEntry('edit_payment', receipt);
    }

    recordButton.addEventListener('click', () => {
        if (!recordButton.disabled) openEntry('record_payment');
    });
    editButton.addEventListener('click', () => {
        const order = getOrder();
        if (!canEditPayment(order) || editButton.disabled) return;
        const entries = order.payment_history ?? [];
        const receipts = entries.filter((entry) => entry.kind === 'payment' && entry.receipt_id != null).reverse();
        const hasLegacy = entries.some((entry) => ['opening', 'adjustment'].includes(entry.kind)) || (!receipts.length && order.amount_paid > 0);
        const receiptOptions = receipts.map((entry) => {
            const label = `${receiptLabel(entry)} · ${money.format(entry.amount)} · ${receiptDetails(entry)}`;
            return `<option value="receipt:${escapeHtml(entry.receipt_id)}">${escapeHtml(label)}</option>`;
        }).join('');
        target.innerHTML = receiptOptions
            + (hasLegacy ? '<option value="legacy">Previously recorded total received</option>' : '')
            + `<option value="discount">Order discount · ${money.format(order.discount_amount ?? 0)}</option>`;
        const activeReceipt = receipts.find((entry) => entry.amount > 0);
        if (activeReceipt) target.value = `receipt:${activeReceipt.receipt_id}`;
        else if (hasLegacy) target.value = 'legacy';
        else if (receipts.length) target.value = `receipt:${receipts[0].receipt_id}`;
        else target.value = 'discount';
        openSelectedTarget();
        if (receipts.length > 1) target.focus();
        else amount.focus();
    });
    target.addEventListener('change', openSelectedTarget);
    fullBalance.addEventListener('click', () => {
        amount.value = getOrder().remaining_balance;
        updatePreview();
        amount.focus();
    });
    amount.addEventListener('input', updatePreview);
    cancel.addEventListener('click', () => {
        const trigger = mode === 'record_payment' ? recordButton : editButton;
        mode = null;
        renderActions(getOrder());
        trigger?.focus();
    });
    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        const order = getOrder();
        if (!mode || saving || !canEditPayment(order)) return;
        const entry = {
            operation: mode, expected_status: order.status, expected_amount_paid: order.amount_paid,
            expected_order_total: order.total, expected_discount_amount: order.discount_amount ?? 0,
        };
        if (mode === 'record_payment' || mode === 'edit_payment') {
            entry.amount = Number(amount.value);
            entry.payment_method = method.value;
            entry.paid_on = date.value;
            if (mode === 'edit_payment') {
                entry.receipt_id = selectedReceipt.receipt_id;
                entry.expected_revision = selectedReceipt.revision;
            }
            const key = JSON.stringify([order.database_id, entry]);
            if (lastAttempt?.key !== key) lastAttempt = { key, id: window.crypto.randomUUID() };
            entry.request_id = lastAttempt.id;
        } else if (mode === 'set_discount') {
            entry.discount_amount = Number(amount.value);
        } else {
            entry.amount_paid = Number(amount.value);
        }
        saving = true;
        feedback.textContent = '';
        renderActions(order);
        try {
            const response = await fetch(paymentUrl.replace('__ORDER__', order.database_id), {
                method: 'PATCH',
                headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrfToken },
                body: JSON.stringify(entry),
            });
            const payload = await response.json();
            if (!response.ok) {
                if (response.status === 409) await onConflict();
                throw new Error(Object.values(payload.errors ?? {})[0]?.[0] ?? payload.message ?? 'Unable to save this change.');
            }
            lastAttempt = null;
            mode = null;
            await onSaved(payload);
            if (getOrder()?.id === order.id) {
                feedback.textContent = payload.message;
                document.querySelector('#payment-received-heading').focus();
            }
        } catch (error) {
            if (getOrder()?.id === order.id) feedback.textContent = error.message;
            showToast(error.message);
        } finally {
            saving = false;
            renderActions(getOrder());
        }
    });
    return render;
};
