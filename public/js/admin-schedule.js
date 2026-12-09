document.addEventListener('DOMContentLoaded', () => {
    const config = window.bellyssimoSchedule;
    const orderById = new Map(config.orders.map((order) => [order.id, order]));
    const dialog = document.querySelector('#schedule-dialog');
    const pageNotice = document.querySelector('#schedule-notice');
    const dialogNotice = document.querySelector('#schedule-status-message');
    let selectedOrder = null;
    let noticeTimeout;

    function showPageNotice(message) {
        pageNotice.textContent = message;
        pageNotice.classList.add('show');
        window.clearTimeout(noticeTimeout);
        noticeTimeout = window.setTimeout(() => pageNotice.classList.remove('show'), 5000);
    }

    const { scheduleNotice, ...previousState } = window.history.state ?? {};
    if (scheduleNotice) {
        showPageNotice(scheduleNotice);
        window.history.replaceState(previousState, '');
    }

    function refreshSchedule(message) {
        selectedOrder = null;
        window.history.replaceState({ ...window.history.state, scheduleNotice: message }, '');
        window.location.reload();
    }

    const renderStatusActions = window.bindOrderStatusActions({
        statusUrlTemplate: config.statusUrlTemplate,
        getOrder: () => selectedOrder,
        onSaved({ order }) {
            const due = order.remaining_balance > 0 ? ` · ${money.format(order.remaining_balance)} due` : '';
            const status = order.status === 'Completed' ? `Completed · ${money.format(order.amount_paid)} received${due}` : order.status;
            refreshSchedule(`Order #${order.id} · ${status}`);
        },
        onError(error, order) {
            if (error.status === 409 || error.status === 404) {
                const message = error.status === 404 ? 'This order is no longer on the schedule.' : error.message;
                refreshSchedule(`#${order.id} · ${message}`);
                return;
            }
            const message = `#${order.id} · ${error.message}`;
            if (dialog.open) dialogNotice.textContent = message;
            else showPageNotice(message);
        },
    });

    const money = new Intl.NumberFormat('en-PH', { style: 'currency', currency: 'PHP', maximumFractionDigits: 0 });
    const dateFormat = new Intl.DateTimeFormat('en-PH', {
        timeZone: 'Asia/Manila',
        weekday: 'short',
        month: 'long',
        day: 'numeric',
        year: 'numeric',
    });
    const timeFormat = new Intl.DateTimeFormat('en-PH', {
        timeZone: 'Asia/Manila',
        hour: 'numeric',
        minute: '2-digit',
        hour12: true,
    });

    const itemTemplate = document.querySelector('#schedule-item-template');
    function renderItem(item) {
        const row = itemTemplate.content.firstElementChild.cloneNode(true);
        row.querySelector('img').src = item.image;
        row.querySelector('.schedule-item-name').textContent = item.name;
        row.querySelector('.schedule-item-options').textContent = `${item.weight} · ${item.flavor}`;
        row.querySelector('.schedule-item-price').textContent = money.format(item.line_total);
        return row;
    }

    function openOrder(orderId) {
        const order = orderById.get(orderId);
        if (!order) return;
        selectedOrder = order;
        dialogNotice.textContent = '';
        renderStatusActions(order.status);

        const initials = order.customer.split(' ').map((part) => part[0]).slice(0, 2).join('').toUpperCase();
        document.querySelector('#schedule-order-id').textContent = `#${order.id}`;
        document.querySelector('#schedule-avatar').textContent = initials;
        document.querySelector('#schedule-customer').textContent = order.customer;
        document.querySelector('#schedule-phone').textContent = order.phone;
        document.querySelector('#schedule-phone').href = `tel:${order.phone.replace(/\s/g, '')}`;
        document.querySelector('#schedule-call').href = `tel:${order.phone.replace(/\s/g, '')}`;
        const scheduledAt = `${order.schedule}+08:00`;
        const scheduledDate = new Date(scheduledAt);
        document.querySelector('#schedule-start').dateTime = scheduledAt;
        document.querySelector('#schedule-date').textContent = dateFormat.format(scheduledDate);
        document.querySelector('#schedule-time').textContent = timeFormat.format(scheduledDate);
        document.querySelector('#schedule-fulfillment').textContent = order.fulfillment;
        const balance = order.remaining_balance > 0 ? ` · ${money.format(order.remaining_balance)} due` : '';
        const discount = order.discount_amount > 0 ? ` · ${money.format(order.discount_amount)} discount` : '';
        const paymentDetails = `${window.orderPaymentLabel(order)} · ${money.format(order.amount_paid)} received${balance}${discount}`;
        document.querySelector('#schedule-payment').textContent = `${money.format(order.total)} · ${paymentDetails} · Preferred method: ${order.payment_method}`;
        document.querySelector('#schedule-open-order').hash = `orders/payment/${encodeURIComponent(order.id)}`;
        document.querySelector('#schedule-open-label').textContent = 'Update payment';
        document.querySelector('#schedule-status').textContent = order.status;
        document.querySelector('#schedule-note').textContent = order.note;
        document.querySelector('#schedule-item-count').textContent = `(${order.items.length})`;
        const extraItems = order.items.slice(2);
        document.querySelector('#schedule-items').replaceChildren(...order.items.slice(0, 2).map(renderItem));
        const moreItems = document.querySelector('#schedule-more-items');
        moreItems.open = false;
        moreItems.hidden = extraItems.length === 0;
        document.querySelector('#schedule-more-label').textContent = `${extraItems.length} more ${extraItems.length === 1 ? 'belly' : 'bellies'}`;
        document.querySelector('#schedule-extra-items').replaceChildren(...extraItems.map(renderItem));

        dialog.showModal();
        dialog.querySelector('.schedule-dialog-scroll').scrollTop = 0;
    }

    document.addEventListener('click', (event) => {
        const orderButton = event.target.closest('[data-order-id]');
        if (orderButton) openOrder(orderButton.dataset.orderId);
    });

    document.querySelector('#close-schedule-dialog').addEventListener('click', () => dialog.close());
    dialog.addEventListener('click', (event) => {
        if (event.target === dialog) dialog.close();
    });

    const sidebar = document.querySelector('#sidebar');
    const backdrop = document.querySelector('#sidebar-backdrop');
    const menuButton = document.querySelector('#menu-button');

    function closeSidebar() {
        sidebar.classList.remove('open');
        backdrop.classList.remove('show');
        menuButton.setAttribute('aria-expanded', 'false');
    }

    menuButton.addEventListener('click', () => {
        const willOpen = !sidebar.classList.contains('open');
        sidebar.classList.toggle('open', willOpen);
        backdrop.classList.toggle('show', willOpen);
        menuButton.setAttribute('aria-expanded', String(willOpen));
    });
    backdrop.addEventListener('click', closeSidebar);
    sidebar.querySelectorAll('a').forEach((link) => link.addEventListener('click', closeSidebar));
});
