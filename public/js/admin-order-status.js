window.orderPaymentLabel = function (order) {
    return order.payment === 'Deposit received' && order.amount_paid > 0 && order.remaining_balance > 0
        ? 'Partially paid' : order.payment;
};

window.bindOrderStatusActions = function ({ statusUrlTemplate, getOrder, onSaved, onError }) {
    const group = document.querySelector('#order-status-actions');
    const buttons = group.querySelectorAll('button[data-order-status]');
    const editButton = document.querySelector('#edit-status');
    const dialog = document.querySelector('#edit-status-dialog');
    const form = document.querySelector('#edit-status-form');
    const choices = document.querySelector('#status-choices');
    const saveButton = document.querySelector('#save-status');
    const cancelButton = document.querySelector('#cancel-status');
    const errorMessage = document.querySelector('#edit-status-error');
    const csrfToken = document.querySelector('meta[name="csrf-token"]').content;
    let saving = false;
    let editingOrder = null;

    function render(status) {
        let hasActions = false;
        for (const button of buttons) {
            button.hidden = button.dataset.fromStatus !== status;
            button.disabled = saving;
            if (!button.hidden) hasActions = true;
        }
        group.hidden = !hasActions;
        if (!editButton) return;
        editButton.disabled = saving || !status;
        choices.disabled = saving;
        cancelButton.disabled = saving;
        if (!dialog.open) return;
        if (editingOrder.database_id !== getOrder()?.database_id || editingOrder.status !== status) {
            dialog.close();
            return;
        }
        saveButton.disabled = saving || form.elements.status.value === status;
        saveButton.textContent = saving ? 'Saving…' : 'Save status';
    }

    async function changeStatus(target, fromStatus, correction = false) {
        const order = getOrder();
        if (!order || saving || order.status !== fromStatus) return;
        const data = { status: target, expected_status: order.status };
        if (correction) data.correction = true;
        saving = true;
        render(order.status);

        try {
            const response = await fetch(statusUrlTemplate.replace('__ORDER__', order.database_id), {
                method: 'PATCH',
                headers: {
                    'Accept': 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrfToken,
                },
                body: JSON.stringify(data),
            });
            const payload = await response.json().catch(() => ({}));
            if (!response.ok || !payload.order) {
                const firstError = Object.values(payload.errors ?? {})[0]?.[0];
                const error = new Error(firstError ?? payload.message ?? 'Unable to update this order right now.');
                error.status = response.status;
                throw error;
            }
            if (correction) dialog.close();
            await onSaved(payload);
        } catch (error) {
            if (correction && dialog.open) {
                if (error.status !== 409 && error.status !== 404) {
                    errorMessage.textContent = error.message;
                    return;
                }
                dialog.close();
            }
            await onError(error, order);
        } finally {
            saving = false;
            render(getOrder()?.status);
        }
    }

    editButton?.addEventListener('click', () => {
        const order = getOrder();
        if (!order || saving) return;
        editingOrder = order;
        document.querySelector('#edit-status-reference').textContent = `${order.customer} · #${order.id}`;
        errorMessage.textContent = '';
        for (const option of form.elements.status) {
            option.checked = option.value === order.status;
            option.defaultChecked = option.checked;
            option.autofocus = option.checked;
        }
        dialog.showModal();
        render(order.status);
    });
    cancelButton?.addEventListener('click', () => dialog.close());
    dialog?.addEventListener('cancel', (event) => {
        if (saving) event.preventDefault();
    });
    form?.addEventListener('change', () => {
        errorMessage.textContent = '';
        render(getOrder()?.status);
    });
    form?.addEventListener('submit', (event) => {
        event.preventDefault();
        const target = form.elements.status.value;
        if (!dialog.open || target === editingOrder.status || editingOrder.database_id !== getOrder()?.database_id) return;
        return changeStatus(target, editingOrder.status, true);
    });

    buttons.forEach((button) => button.addEventListener('click', () => changeStatus(button.dataset.orderStatus, button.dataset.fromStatus)));
    return render;
};
