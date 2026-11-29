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

    async function changeStatus(button) {
        const order = getOrder();
        if (!order || saving || order.status !== button.dataset.fromStatus) return;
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
                body: JSON.stringify({ status: button.dataset.orderStatus, expected_status: order.status }),
            });
            const payload = await response.json().catch(() => ({}));
            if (!response.ok || !payload.order) {
                const error = new Error(payload.message ?? 'Unable to update this order right now.');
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

    buttons.forEach((button) => button.addEventListener('click', () => changeStatus(button)));
    return render;
};
