window.orderPaymentLabel = function (order) {
    return order.payment === 'Deposit received' && order.amount_paid > 0 && order.remaining_balance > 0
        ? 'Partially paid' : order.payment;
};

window.bindOrderStatusActions = function ({ statusUrlTemplate, getOrder, onSaved, onError }) {
    const group = document.querySelector('#order-status-actions');
    const buttons = group.querySelectorAll('button[data-order-status]');
    const csrfToken = document.querySelector('meta[name="csrf-token"]').content;
    let saving = false;

    function render(status) {
        let hasActions = false;
        for (const button of buttons) {
            button.hidden = button.dataset.fromStatus !== status;
            button.disabled = saving;
            if (!button.hidden) hasActions = true;
        }
        group.hidden = !hasActions;
    }

    async function changeStatus(target, fromStatus) {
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
                body: JSON.stringify({ status: target, expected_status: order.status }),
            });
            const payload = await response.json().catch(() => ({}));
            if (!response.ok || !payload.order) {
                const firstError = Object.values(payload.errors ?? {})[0]?.[0];
                const error = new Error(firstError ?? payload.message ?? 'Unable to update this order right now.');
                error.status = response.status;
                throw error;
            }
            await onSaved(payload);
        } catch (error) {
            await onError(error, order);
        } finally {
            saving = false;
            render(getOrder()?.status);
        }
    }

    buttons.forEach((button) => button.addEventListener('click', () => changeStatus(button.dataset.orderStatus, button.dataset.fromStatus)));
    return render;
};
