window.bindOrderStatusActions = function ({ statusUrlTemplate, getOrder, onSaved, onError }) {
    const group = document.querySelector('#order-status-actions');
    const buttons = group.querySelectorAll('button[data-order-status]');
    const completionForm = document.querySelector('#completion-payment-form');
    const completionAmount = document.querySelector('#completion-amount-paid');
    const backButton = document.querySelector('#cancel-completion');
    const money = new Intl.NumberFormat('en-PH', { style: 'currency', currency: 'PHP', maximumFractionDigits: 0 });
    const csrfToken = document.querySelector('meta[name="csrf-token"]').content;
    let saving = false;
    let completingOrder = null;

    function render(status) {
        const order = getOrder();
        if (status !== 'Confirmed' || order?.database_id !== completingOrder?.database_id
            || order?.total !== completingOrder?.total || order?.amount_paid !== completingOrder?.amount_paid) {
            completingOrder = null;
        }
        completionForm.hidden = !completingOrder;
        completionAmount.disabled = saving;
        backButton.disabled = saving;
        completionForm.querySelector('[type="submit"]').disabled = saving;
        let hasActions = false;
        for (const button of buttons) {
            button.hidden = Boolean(completingOrder) || button.dataset.fromStatus !== status;
            button.disabled = saving;
            if (!button.hidden) hasActions = true;
        }
        group.hidden = !hasActions && !completingOrder;
    }

    async function changeStatus(target, fromStatus, payment = {}) {
        const order = getOrder();
        if (!order || saving || order.status !== fromStatus) return;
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
                body: JSON.stringify({ status: target, expected_status: order.status, ...payment }),
            });
            const payload = await response.json().catch(() => ({}));
            if (!response.ok || !payload.order) {
                const firstError = Object.values(payload.errors ?? {})[0]?.[0];
                const error = new Error(firstError ?? payload.message ?? 'Unable to update this order right now.');
                error.status = response.status;
                throw error;
            }
            completingOrder = null;
            await onSaved(payload);
        } catch (error) {
            if (error.status === 409) completingOrder = null;
            await onError(error, order);
        } finally {
            saving = false;
            render(getOrder()?.status);
        }
    }

    buttons.forEach((button) => button.addEventListener('click', () => {
        if (button.dataset.orderStatus !== 'Completed') {
            return changeStatus(button.dataset.orderStatus, button.dataset.fromStatus);
        }
        const order = getOrder();
        if (saving || order?.status !== 'Confirmed') return;
        completingOrder = order;
        completionAmount.max = order.total;
        completionAmount.value = order.total;
        document.querySelector('#completion-total').textContent = `Order total ${money.format(order.total)} · Already received ${money.format(order.amount_paid)}`;
        render(order.status);
        completionAmount.focus();
    }));
    backButton.addEventListener('click', () => {
        completingOrder = null;
        render(getOrder()?.status);
        group.querySelector('[data-order-status="Completed"]').focus();
    });
    completionForm.addEventListener('submit', (event) => {
        event.preventDefault();
        if (!completingOrder || completingOrder.database_id !== getOrder()?.database_id) return;
        return changeStatus('Completed', 'Confirmed', {
            amount_paid: Number(completionAmount.value),
            expected_amount_paid: completingOrder.amount_paid,
            expected_order_total: completingOrder.total,
        });
    });
    return render;
};
