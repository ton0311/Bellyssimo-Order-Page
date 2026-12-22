const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');
const { webcrypto } = require('node:crypto');

// Exercise the real admin scripts with controlled DOM and network boundaries.
function adminPageHarness() {
    const nodes = new Map();
    function element() {
        const attributes = new Map();
        const children = new Map();
        const classes = new Set();
        return {
            value: '', textContent: '', innerHTML: '', hidden: false, disabled: false,
            dataset: {}, content: 'csrf', listeners: {},
            classList: {
                add(name) { classes.add(name); }, remove(name) { classes.delete(name); },
                contains(name) { return classes.has(name); },
                toggle(name, enabled) { if (enabled) classes.add(name); else classes.delete(name); },
            },
            addEventListener(event, handler) { this.listeners[event] = handler; },
            querySelector(selector) {
                if (!children.has(selector)) children.set(selector, element());
                return children.get(selector);
            },
            querySelectorAll() { return []; },
            getAttribute(name) { return attributes.get(name) ?? null; },
            setAttribute(name, value) { attributes.set(name, String(value)); },
            removeAttribute(name) { attributes.delete(name); },
            focus() { context.document.activeElement = this; }, scrollIntoView(options) { this.scrollOptions = options; },
            showModal() { this.open = true; }, close() { this.open = false; }, reset() {}, replaceChildren() {},
        };
    }
    const get = (selector) => {
        if (!nodes.has(selector)) nodes.set(selector, element());
        return nodes.get(selector);
    };
    get('#date-filter').value = 'upcoming';
    const panels = ['overview', 'orders', 'customers', 'inventory', 'reports'].map((section) => {
        const panel = get(`#${section}`);
        panel.dataset.adminSection = section;
        return panel;
    });
    const filters = ['#orders-nav-filters', '#status-tabs'].flatMap((group) => {
        const buttons = ['all', 'Pending confirmation', 'Confirmed', 'Completed', 'Declined', 'Cancelled', 'Completed with balance'].map((status) => {
            const button = element();
            button.dataset.orderFilter = status;
            return button;
        });
        get(group).querySelectorAll = () => buttons;
        get(group).contains = (node) => buttons.includes(node);
        return buttons;
    });
    const statusActions = {};
    for (const [fromStatus, targets] of Object.entries({
        'Pending confirmation': ['Confirmed', 'Declined'], Confirmed: ['Completed', 'Cancelled'],
    })) {
        for (const target of targets) {
            const button = element();
            button.dataset = { fromStatus, orderStatus: target };
            button.hidden = true;
            statusActions[target] = button;
        }
    }
    get('#order-status-actions').querySelectorAll = () => Object.values(statusActions);
    const config = {
        orders: [], inventoryItems: [], dashboard: { monthly: [], status_counts: {} },
        riderPickupLocation: 'Bellyssimo atbang OLT, Bañadero, Ozamiz City', pickupContact: '09762271228',
        ordersPagination: { current_page: 1, last_page: 1, total: 0 },
        ordersDataUrl: 'https://example.test/orders',
        customersDataUrl: 'https://example.test/customers',
        reportsDataUrl: 'https://example.test/reports',
        summaryUrl: 'https://example.test/summary', statusUrlTemplate: 'https://example.test/orders/__ORDER__/status',
        paymentUrlTemplate: 'https://example.test/orders/__ORDER__/payment',
        inventoryUpdateUrlTemplate: 'https://example.test/inventory/__ITEM__',
        deleteUrlTemplate: 'https://example.test/orders/__ORDER__',
        updateUrlTemplate: 'https://example.test/orders/__ORDER__',
    };
    const requests = [];
    const windowListeners = {};
    const context = {
        Intl, Date, URL, structuredClone, Number, String, Object,
        CSS: { escape: (id) => id },
        FormData: class extends FormData {
            constructor(form) {
                super();
                for (const [key, value] of Object.entries(form?.formValues ?? {})) this.set(key, value);
            }
        },
        window: {
            crypto: webcrypto,
            bellyssimoAdmin: config, location: new URL('https://example.test/admin/dashboard'),
            history: {
                state: null,
                pushState(state, title, hash) { context.window.location.hash = hash; },
                replaceState(state) { this.state = state; },
            },
            scrollTo() {},
            addEventListener(event, handler) { windowListeners[event] = handler; },
            clearTimeout() {}, setTimeout() {},
            matchMedia() { return { matches: false }; },
        },
        document: {
            listeners: {},
            addEventListener(event, callback) { this.listeners[event] = callback; },
            querySelector: get, querySelectorAll(selector) {
                if (selector === '[data-admin-section]') return panels;
                return selector === 'button[data-order-filter]' ? filters : [];
            },
            createElement() {
                return { textContent: '', get innerHTML() {
                    return String(this.textContent).replaceAll('&', '&amp;').replaceAll('<', '&lt;').replaceAll('>', '&gt;');
                }};
            },
        },
        fetch(url, options) {
            return new Promise((resolve) => requests.push({
                url: String(url), options,
                respond(payload, status = 200) { resolve({ ok: status < 400, status, json: async () => payload }); },
            }));
        },
    };
    vm.runInNewContext(fs.readFileSync(path.join(__dirname, '../../public/js/admin-order-status.js'), 'utf8'), context);
    return { context, get, requests, statusActions, windowListeners };
}

function dashboardHarness(initialHash = '') {
    const { context, get, requests, statusActions, windowListeners } = adminPageHarness();
    const choices = ['Pending confirmation', 'Confirmed', 'Completed', 'Declined', 'Cancelled'].map((value) => ({ value }));
    Object.defineProperty(choices, 'value', {
        get() { return choices.find((option) => option.checked)?.value; },
        set(value) { choices.forEach((option) => { option.checked = option.value === value; }); },
    });
    get('#edit-status-form').elements = { status: choices };
    context.window.location.hash = initialHash;
    vm.runInNewContext(fs.readFileSync(path.join(__dirname, '../../public/js/admin-payments.js'), 'utf8'), context);
    let source = fs.readFileSync(path.join(__dirname, '../../public/js/admin-orders.js'), 'utf8');
    const startup = /    updateSummaryDisplay\(\);\s+renderInventory\(\);\s+showSection\(\);\s+render\(\);/;
    assert.match(source, startup);
    const exposeApi = 'globalThis.api = { fetchOrders, fetchCustomers, setOrders: (items, status) => { orders = items; selectedOrderId = items[0]?.id; activeStatus = status; }, escapeHtml, renderCustomers, renderInventory, updateSummaryDisplay, setInventory: (items) => { inventoryItems = items; }, elements, state: () => ({ orders, ordersPagination, customersPagination }), setDashboard: (value) => { dashboard = value; } };';
    source = source.replace(startup, (calls) => initialHash ? exposeApi + '\n' + calls : exposeApi);
    vm.runInNewContext(source, context);
    context.document.listeners.DOMContentLoaded();
    function inspectOrder(status, filter = 'all') {
        const order = {
            id: 'TB-1', database_id: 1, status, customer: 'Anna', phone: '09170000001',
            schedule: '2030-01-15T15:45', fulfillment_method: 'Pickup', total: 2000, amount_paid: 0, items: [{ weight: '3 kg' }],
            discount_amount: 0, remaining_balance: 2000, payment_method: 'Cash', payment: 'Unpaid', payment_history: [],
        };
        context.api.setOrders([order], filter);
        get('#orders-body').listeners.click({ target: { closest: () => ({ dataset: { orderId: order.id } }) } });
        return order;
    }
    function navigate(hash) {
        context.window.location.hash = hash;
        windowListeners.hashchange();
    }
    return { api: context.api, requests, get, inspectOrder, statusActions, document: context.document, navigate, location: context.window.location, windowListeners };
}

function scheduleHarness(status) {
    const { context, get, requests, statusActions } = adminPageHarness();
    const order = {
        id: 'TB-SCHEDULE', database_id: 17, status, customer: 'Anna', phone: '09170000001',
        schedule: '2030-01-15T15:45', fulfillment: 'Pickup', total: 2000, amount_paid: 500,
        payment_method: 'Cash', payment: 'Deposit received', remaining_balance: 1500, discount_amount: 0, items: [],
    };
    const filter = status === 'Confirmed' ? 'confirmed' : 'pending';
    const url = `https://example.test/admin/schedule?month=2030-01&status=${filter}`;
    const reloads = [];
    context.window.bellyssimoSchedule = { orders: [order], statusUrlTemplate: context.window.bellyssimoAdmin.statusUrlTemplate };
    context.window.location = Object.assign(new URL(url), { reload() { reloads.push(this.href); } });
    vm.runInNewContext(fs.readFileSync(path.join(__dirname, '../../public/js/admin-schedule.js'), 'utf8'), context);
    context.document.listeners.DOMContentLoaded();
    context.document.listeners.click({ target: { closest: () => ({ dataset: { orderId: order.id } }) } });
    return { get, requests, statusActions, reloads, url, history: context.window.history };
}
const pagination = (page = 1, last = 1, total = 0) => ({
    current_page: page, last_page: last, total, per_page: 50,
});
const settle = () => new Promise((resolve) => setImmediate(resolve));

test('Orders navigation opens its categories on entry and can collapse and reopen them', () => {
    const { get, location, windowListeners } = dashboardHarness();
    const toggle = get('#orders-nav-toggle');
    const categories = get('#orders-nav-filters');
    location.hash = 'overview';
    windowListeners.hashchange();
    assert.equal(categories.hidden, true);

    toggle.listeners.click();
    assert.equal(location.hash, '#orders');
    assert.equal(categories.hidden, false);
    assert.equal(toggle.getAttribute('aria-expanded'), 'true');

    toggle.listeners.click();
    assert.equal(categories.hidden, true);
    assert.equal(toggle.getAttribute('aria-expanded'), 'false');
    toggle.listeners.click();
    assert.equal(categories.hidden, false);
});

test('Orders keeps a manual date filter until the next visit from another section', async () => {
    const { get, location, requests, windowListeners } = dashboardHarness();
    const dateFilter = get('#date-filter');
    location.hash = 'orders';
    windowListeners.hashchange();
    assert.equal(dateFilter.value, 'upcoming');
    assert.equal(requests.length, 0);

    dateFilter.value = 'all';
    const change = dateFilter.listeners.change();
    assert.equal(new URL(requests[0].url).searchParams.get('date') ?? 'all', 'all');
    requests[0].respond({ orders: [], pagination: pagination() });
    await change;
    get('#orders-nav-toggle').listeners.click();
    get('#orders-nav-toggle').listeners.click();
    assert.equal(dateFilter.value, 'all');
    assert.equal(requests.length, 1);

    location.hash = 'overview';
    windowListeners.hashchange();
    get('#orders-nav-toggle').listeners.click();
    assert.equal(dateFilter.value, 'upcoming');
    assert.equal(requests.length, 2);
    const params = new URL(requests[1].url).searchParams;
    assert.equal(params.get('date'), 'upcoming');
    assert.equal(params.get('page'), '1');
    requests[1].respond({ orders: [], pagination: pagination() });
    await settle();
});

test('Overview order links replace prior filters and ordinary Orders returns to Upcoming', async () => {
    const { get, navigate, requests, document } = dashboardHarness('overview');
    const visits = [
        ['orders/pending', 'Pending confirmation', 'all'],
        ['orders/confirmed', 'Confirmed', 'all'],
        ['orders/completed-with-balance', 'Completed with balance', 'all'],
        ['orders/pending', 'Pending confirmation', 'all'],
        ['orders', 'all', 'upcoming'],
    ];
    for (const [hash, status, date] of visits) {
        get('#order-search').value = 'previous search';
        const count = requests.length;
        navigate(hash);
        assert.equal(get('#orders').hidden, false);
        assert.equal(get('#overview').hidden, true);
        assert.equal(get('#date-filter').value, date);
        assert.equal(requests.length, count + 1);
        const params = new URL(requests[count].url).searchParams;
        assert.equal(params.get('status') ?? 'all', status);
        assert.equal(params.get('date') ?? 'all', date);
        assert.equal(params.get('page'), '1');
        if (hash !== 'orders') {
            assert.equal(get('#order-search').value, '');
            assert.equal(params.has('q'), false);
            assert.equal(document.activeElement, get('#orders-list-title'));
        }
        requests[count].respond({ orders: [], pagination: pagination() });
        await settle();
    }
});

for (const [hash, date] of [['orders/confirmed', 'all'], ['orders/confirmed-week', 'next7']]) {
    test(`opening #${hash} directly loads confirmed orders for ${date}`, async () => {
        const { get, requests } = dashboardHarness(hash);
        assert.equal(get('#orders').hidden, false);
        assert.equal(requests.length, 1);
        const params = new URL(requests[0].url).searchParams;
        assert.equal(params.get('status'), 'Confirmed');
        assert.equal(params.get('date') ?? 'all', date);
        assert.equal(get('#date-filter').value, date);
        const confirmed = get('#status-tabs').querySelectorAll('button').find((button) => button.dataset.orderFilter === 'Confirmed');
        assert.equal(confirmed.getAttribute('aria-pressed'), 'true');
        requests[0].respond({ orders: [], pagination: pagination() });
        await settle();
    });
}

test('every order tab shows the Manila date, order total and balance after payments and discounts', async (t) => {
    t.mock.timers.enable({ apis: ['Date'], now: Date.parse('2026-12-14T00:30:00+08:00') });
    const { get, requests } = dashboardHarness();
    const today = {
        id: 'TB-TODAY', customer: 'Ana', phone: '09170000001', status: 'Confirmed',
        schedule: '2026-12-14T11:00', fulfillment_method: 'Pickup', total: 2000,
        amount_paid: 500, discount_amount: 150, remaining_balance: 1350,
        items: [{ weight: '3 kg', flavor: 'Regular' }],
    };
    const later = { ...today, id: 'TB-LATER', schedule: '2026-12-19T18:00', fulfillment_method: 'Delivery' };
    for (const tab of get('#status-tabs').querySelectorAll('button')) {
        const filter = tab.dataset.orderFilter;
        const status = { all: 'Confirmed', 'Completed with balance': 'Completed' }[filter] ?? filter;
        const orders = [{ ...today, status }, { ...later, status }];
        tab.listeners.click();
        requests.at(-1).respond({ orders, pagination: pagination(1, 1, 2) });
        await settle();

        assert.match(get('#orders-body').innerHTML, /Today, Dec 14 · 11:00 AM/, filter);
        assert.match(get('#orders-body').innerHTML, /Dec 19 · 6:00 PM/, filter);
        assert.match(get('#orders-body').innerHTML, /data-label="Total">₱2,000<\/td><td [^>]*data-label="Balance due">₱1,350<\/td>/, filter);
    }
});

test('order rows, details and rider drafts keep the Philippine booking time across browser time zones', async (t) => {
    t.mock.timers.enable({ apis: ['Date'], now: Date.parse('2027-03-14T00:15:00+08:00') });
    const { get, requests, inspectOrder, api } = dashboardHarness();
    const delivery = {
        ...inspectOrder('Confirmed'), schedule: '2027-03-14T02:30',
        fulfillment_method: 'Delivery', delivery_location: '7 Garden Lane',
    };
    const refresh = api.fetchOrders();
    requests[0].respond({ orders: [delivery], pagination: pagination(1, 1, 1) });
    await refresh;

    assert.match(get('#orders-body').innerHTML, /Today, Mar 14 · 2:30 AM/);
    assert.equal(get('#order-schedule').dateTime, '2027-03-14T02:30+08:00');
    assert.equal(get('#order-schedule').textContent, 'Today, 2:30 AM');
    assert.match(get('#rider-draft').value, /Schedule: Today, 2:30 AM/);
});

test('low-stock link includes items at their threshold, explains zero matches, and returns to all inventory', () => {
    const { api, get, navigate } = dashboardHarness('overview');
    const items = [
        { id: 1, name: 'Foil trays', quantity: 2, low_stock_threshold: 3 },
        { id: 2, name: 'Charcoal', quantity: 3, low_stock_threshold: 3 },
        { id: 3, name: 'Twine', quantity: '12', low_stock_threshold: '3' },
    ];
    api.setInventory(items);
    navigate('inventory/low-stock');
    assert.equal(get('#inventory').hidden, false);
    assert.equal(get('#inventory-list-title').textContent, 'Low-stock items');
    assert.equal(get('#show-all-inventory').hidden, false);
    assert.match(get('#inventory-body').innerHTML, /Foil trays/);
    assert.match(get('#inventory-body').innerHTML, /Charcoal/);
    assert.doesNotMatch(get('#inventory-body').innerHTML, /Twine/);

    api.setInventory([items[2]]);
    api.renderInventory();
    assert.match(get('#inventory-body').innerHTML, /no low.stock items/i);
    navigate('inventory');
    assert.equal(get('#inventory-list-title').textContent, 'Current stock');
    assert.equal(get('#show-all-inventory').hidden, true);
    assert.match(get('#inventory-body').innerHTML, /Twine/);
});

test('monthly collections link shows Reports and focuses its monthly summary', async () => {
    const { document, get, requests, windowListeners } = dashboardHarness('reports/month-collections');
    const month = get('#monthly-collections');
    assert.equal(get('#reports').hidden, false);
    assert.equal(get('#overview').hidden, true);
    assert.equal(document.activeElement, month);
    assert.equal(month.scrollOptions.block, 'start');
    assert.equal(requests[0].url, 'https://example.test/reports');
    requests[0].respond({
        month_finances: { sales_cents: 250000, expenses_cents: 44525, profit_cents: 205475 },
        package_mix: [],
    });
    await settle();
    assert.equal(get('#report-earned').textContent, '₱2,500.00');
    assert.equal(get('#report-spent').textContent, '₱445.25');
    assert.equal(get('#report-profit').textContent, '₱2,054.75');

    windowListeners.pageshow({ persisted: true });
    assert.equal(requests[1].url, 'https://example.test/reports');
    requests[1].respond({
        month_finances: { sales_cents: 250000, expenses_cents: 50000, profit_cents: 200000 },
        package_mix: [],
    });
    await settle();
    assert.equal(get('#report-profit').textContent, '₱2,000.00');
});

test('Orders sidebar and table filters share selection, counts, and the current search', async () => {
    const { api, get, requests } = dashboardHarness();
    const [sidebarAll, sidebarPending] = get('#orders-nav-filters').querySelectorAll('button');
    const [tableAll, tablePending] = get('#status-tabs').querySelectorAll('button');
    api.setDashboard({ monthly: [], total_orders: 9, status_counts: { 'Pending confirmation': 3 } });
    api.updateSummaryDisplay();
    for (const button of [sidebarAll, tableAll]) assert.equal(Number(button.querySelector('span').textContent), 9);
    for (const button of [sidebarPending, tablePending]) assert.equal(Number(button.querySelector('span').textContent), 3);

    get('#order-search').value = 'Ana';
    get('#date-filter').value = 'today';
    get('#menu-button').listeners.click();
    sidebarPending.listeners.click();
    const params = new URL(requests[0].url).searchParams;
    assert.equal(params.get('status'), 'Pending confirmation');
    assert.equal(params.get('page'), '1');
    assert.equal(params.get('q'), 'Ana');
    assert.equal(params.get('date'), 'today');
    assert.equal(sidebarPending.getAttribute('aria-pressed'), 'true');
    assert.equal(tablePending.getAttribute('aria-pressed'), 'true');
    assert.equal(get('#menu-button').getAttribute('aria-expanded'), 'false');
    requests[0].respond({ orders: [], pagination: pagination() });
    await settle();

    tableAll.listeners.click();
    assert.equal(new URL(requests[1].url).searchParams.has('status'), false);
    assert.equal(sidebarAll.getAttribute('aria-pressed'), 'true');
    assert.equal(sidebarPending.getAttribute('aria-pressed'), 'false');
    requests[1].respond({ orders: [], pagination: pagination() });
    await settle();
});

test('older order searches cannot overwrite the newest results', async () => {
    const { api, requests } = dashboardHarness();
    const older = api.fetchOrders();
    const newer = api.fetchOrders();
    requests[1].respond({ orders: [], pagination: pagination(1, 1, 2) });
    await newer;
    requests[0].respond({ orders: [], pagination: pagination(1, 9, 400) });
    await older;
    assert.equal(api.state().ordersPagination.total, 2);
});

test('order rows lead with schedule and fulfillment, group by size and flavor, and open by reference', async () => {
    const { api, get, requests } = dashboardHarness();
    const single = {
        id: 'TB-LIST-SINGLE', customer: 'Ana', phone: '09170000001', status: 'Confirmed',
        schedule: '2030-01-15T15:45', fulfillment_method: 'Pickup', total: 2000, remaining_balance: 0,
        package: 'Barkadahan (3 kg)', items: [{ weight: '3 kg', flavor: 'Regular' }],
    };
    const mixed = {
        ...single, id: 'TB-LIST-MIXED', fulfillment_method: 'Delivery', total: 7900, remaining_balance: 7900,
        package: '4 bellies · 5 kg + 3 kg + 5 kg + 5 kg',
        items: [
            { weight: '5 kg', flavor: 'Spicy' }, { weight: '3 kg', flavor: 'Spicy' },
            { weight: '5 kg', flavor: 'Regular' }, { weight: '5 kg', flavor: 'Spicy' },
        ],
    };
    get('#order-search').value = 'TB-LIST';
    const search = api.fetchOrders();
    assert.equal(new URL(requests[0].url).searchParams.get('q'), 'TB-LIST');
    requests[0].respond({ orders: [single, mixed], pagination: pagination(1, 1, 2) });
    await search;

    const rows = [...get('#orders-body').innerHTML.matchAll(/<tr\b[^>]*>[\s\S]*?<\/tr>/g)].map(([row]) => row);
    const cells = rows.map((row) => [...row.matchAll(/<td\b[^>]*>([\s\S]*?)<\/td>/g)]
        .map(([, html]) => html.replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim()));
    assert.equal(cells.length, 2);
    assert.equal(cells[0].length, 7);
    assert.match(cells[0][0], /Jan/i);
    assert.match(cells[0][0], /15/);
    assert.match(cells[0][0], /3:45/i);
    assert.match(cells[0][0], /Pickup/);
    assert.match(cells[1][0], /Delivery/);
    assert.equal(cells[0][1], '3kg lechon belly (Regular)');
    assert.equal(cells[1][1], '2 × 5kg lechon belly (Spicy) 3kg lechon belly (Spicy) 5kg lechon belly (Regular)');
    assert.match(cells[0][2], /Ana.*09170000001/);
    assert.deepEqual(cells[0].slice(3, 6), ['₱2,000', '₱0', 'Confirmed']);
    assert.deepEqual(cells[1].slice(3, 6), ['₱7,900', '₱7,900', 'Confirmed']);
    assert.doesNotMatch(cells.flat().join(' '), /TB-LIST/);

    const reference = rows[1].match(/data-order-id="([^"]+)"/)[1];
    assert.equal(reference, mixed.id);
    get('#orders-body').listeners.click({ target: { closest: () => ({ dataset: { orderId: reference } }) } });
    assert.equal(get('#inspector-id').textContent, '#TB-LIST-MIXED');
});

test('deleting the final order on the last page returns to the remaining page', async () => {
    const { api, requests } = dashboardHarness();
    const pending = api.fetchOrders(2);
    requests[0].respond({ orders: [], pagination: pagination(2, 1, 50) });
    await settle();
    assert.equal(new URL(requests[1].url).searchParams.get('page'), '1');
    requests[1].respond({ orders: [], pagination: pagination(1, 1, 50) });
    await pending;
    assert.equal(api.state().ordersPagination.current_page, 1);
});

test('customer searches ignore stale responses', async () => {
    const { api, requests } = dashboardHarness();
    const older = api.fetchCustomers();
    const newer = api.fetchCustomers();
    requests[1].respond({ customers: [], pagination: pagination(1, 1, 1) });
    await newer;
    requests[0].respond({ customers: [], pagination: pagination(1, 5, 250) });
    await older;
    assert.equal(api.state().customersPagination.total, 1);
});

test('customer deletion also recovers from an empty last page', async () => {
    const { api, requests } = dashboardHarness();
    const pending = api.fetchCustomers(2);
    requests[0].respond({ customers: [], pagination: pagination(2, 1, 50) });
    await settle();
    assert.equal(new URL(requests[1].url).searchParams.get('page'), '1');
    requests[1].respond({ customers: [], pagination: pagination(1, 1, 50) });
    await pending;
    assert.equal(api.state().customersPagination.current_page, 1);
});

test('customer names cannot escape quoted HTML attributes', () => {
    const { api, get } = dashboardHarness();
    api.renderCustomers([{
        database_id: 1, name: 'Ana" onclick="alert(1)', phone: '+639171234567',
        email: '', orders: 1, completed_orders: 0, lifetime_value: 0, last_order: 'Oct 24, 2026',
    }]);
    assert.match(get('#customers-body').innerHTML, /data-customer-name="Ana&quot; onclick=&quot;alert\(1\)"/);
    assert.doesNotMatch(get('#customers-body').innerHTML, /data-customer-name="Ana" onclick=/);
    assert.equal(api.escapeHtml('<script>'), '&lt;script&gt;');
});

test('chart labels retain decimal thousands and summaries update across sections', () => {
    const { api, get } = dashboardHarness();
    api.setDashboard({
        monthly: [{ label: 'Oct', revenue: 2950, height: 100, orders: 2 }],
        status_counts: {}, total_revenue: 2950, month_revenue: 2950,
        pending: 1, confirmed: 9, upcoming_confirmed: 2, declined: 0, cancelled: 0, completed: 0,
    });
    api.updateSummaryDisplay();
    assert.match(get('#overview-monthly-chart').innerHTML, /3\.0k/);
    assert.equal(Number(get('#overview-confirmed').textContent), 9);
    assert.equal(get('#report-total-revenue').textContent, '₱2,950');
    assert.equal(get('#overview-total-revenue').textContent, '₱2,950');
});

test('inventory rendering preserves centavos in unit costs', () => {
    const { api, get } = dashboardHarness();
    api.setInventory([{ id: 1, name: 'Packaging', category: 'Supplies', unit: 'piece', quantity: 10, low_stock_threshold: 2, unit_cost: 125.50 }]);
    api.renderInventory();
    assert.match(get('#inventory-body').innerHTML, /125\.50/);
});

test('typing invalidates a pending search before its debounce timer fires', async () => {
    const { api, requests, get } = dashboardHarness();
    const pending = api.fetchOrders();
    get('#order-search').listeners.input();
    requests[0].respond({ orders: [], pagination: pagination(1, 9, 400) });
    await pending;
    assert.equal(api.state().ordersPagination.total, 0);
});
test('order selection shows only the actions for its current status', () => {
    const { get, inspectOrder, statusActions } = dashboardHarness();
    const expected = {
        'Pending confirmation': ['Confirmed', 'Declined'], Confirmed: ['Completed', 'Cancelled'],
        Completed: [], Declined: [], Cancelled: [],
    };
    for (const [status, targets] of Object.entries(expected)) {
        inspectOrder(status);
        const visible = get('#order-status-actions').hidden ? [] : Object.keys(statusActions).filter((key) => !statusActions[key].hidden);
        assert.deepEqual(visible, targets, status);
    }
});

test('editing any order starts on its current status and cancel discards the choice', () => {
    const { get, inspectOrder, requests } = dashboardHarness();
    const form = get('#edit-status-form');
    for (const status of ['Completed', 'Cancelled', 'Declined', 'Confirmed', 'Pending confirmation']) {
        inspectOrder(status);
        assert.equal(get('#edit-status').disabled, false);
        get('#edit-status').listeners.click();
        assert.equal(get('#edit-status-dialog').open, true);
        assert.equal(form.elements.status.value, status);
        assert.equal(get('#save-status').disabled, true);
        form.listeners.submit({ preventDefault() {} });
        form.elements.status.value = status === 'Confirmed' ? 'Cancelled' : 'Confirmed';
        form.listeners.change();
        assert.equal(get('#save-status').disabled, false);
        get('#cancel-status').listeners.click();
        assert.equal(get('#edit-status-dialog').open, false);
    }
    assert.equal(requests.length, 0);
});

test('reopening a completed order saves the correction once and refreshes the filtered dashboard', async () => {
    const { get, inspectOrder, requests, api } = dashboardHarness();
    const order = inspectOrder('Completed', 'Completed with balance');
    get('#edit-status').listeners.click();
    const form = get('#edit-status-form');
    form.elements.status.value = 'Confirmed';
    form.listeners.change();
    const update = form.listeners.submit({ preventDefault() {} });
    form.listeners.submit({ preventDefault() {} });
    assert.equal(requests.length, 1);
    assert.equal(get('#save-status').disabled, true);
    assert.equal(requests[0].url, 'https://example.test/orders/1/status');
    assert.deepEqual(JSON.parse(requests[0].options.body), { status: 'Confirmed', expected_status: 'Completed', correction: true });
    requests[0].respond({ order: { ...order, status: 'Confirmed' }, message: 'Order status updated.' });
    await settle();
    assert.equal(get('#edit-status-dialog').open, false);
    assert.equal(new URL(requests[1].url).searchParams.get('status'), 'Completed with balance');
    requests[1].respond({ orders: [], pagination: pagination() });
    await settle();
    assert.equal(new URL(requests[2].url).pathname, '/summary');
    requests[2].respond({ dashboard: { monthly: [], status_counts: {} }, customer_count: 1, inventory_count: 0 });
    await update;
    assert.equal(api.state().orders.length, 0);
});

test('a failed correction keeps the choice for retry and a stale retry reloads the current status', async () => {
    const { get, inspectOrder, requests } = dashboardHarness();
    const order = inspectOrder('Cancelled');
    get('#edit-status').listeners.click();
    const form = get('#edit-status-form');
    form.elements.status.value = 'Pending confirmation';
    form.listeners.change();
    const first = form.listeners.submit({ preventDefault() {} });
    requests[0].respond({ message: 'Please retry' }, 503);
    await first;
    assert.equal(get('#edit-status-error').textContent, 'Please retry');
    assert.equal(get('#edit-status-dialog').open, true);
    assert.equal(get('#save-status').disabled, false);
    assert.equal(form.elements.status.value, 'Pending confirmation');
    const retry = form.listeners.submit({ preventDefault() {} });
    requests[1].respond({ message: 'Order already updated' }, 409);
    await settle();
    assert.equal(get('#edit-status-dialog').open, false);
    requests[2].respond({ orders: [{ ...order, status: 'Confirmed' }], pagination: pagination(1, 1, 1) });
    await settle();
    requests[3].respond({ dashboard: { monthly: [], status_counts: {} }, customer_count: 1, inventory_count: 0 });
    await retry;
    assert.equal(get('#inspector-status').textContent, 'Confirmed');
    assert.equal(get('#toast-message').textContent, 'Order already updated');
});

test('the rider draft contains only the route, customer contact, and schedule', () => {
    const { api, get, inspectOrder } = dashboardHarness();
    const order = {
        ...inspectOrder('Confirmed'), fulfillment_method: 'Delivery', delivery_location: '7 Garden Lane',
        email: 'anna@example.test', note_raw: 'Call the owner about the discount.',
        items: [{ name: 'Bellyssimo Barkadahan', weight: '3 kg', flavor: 'Regular', line_total: 2000 }],
    };
    api.setOrders([order], 'all');
    get('#orders-body').listeners.click({ target: { closest: () => ({ dataset: { orderId: order.id } }) } });

    assert.equal(get('#rider-draft-panel').hidden, false);
    assert.deepEqual(get('#rider-draft').value.split('\n').filter(Boolean), [
        'Pickup: Bellyssimo atbang OLT, Bañadero, Ozamiz City',
        'Contact No.: 09762271228',
        'Drop-off: 7 Garden Lane',
        'Customer: Anna',
        'Phone: 09170000001',
        `Schedule: ${get('#order-schedule').textContent}`,
    ]);
});

test('payment summary shows collections, discount, and outstanding balance independently', () => {
    const { api, get, inspectOrder } = dashboardHarness();
    const order = {
        ...inspectOrder('Completed'), amount_paid: 600, discount_amount: 150, remaining_balance: 1250,
        payment: 'Deposit received', payment_history: [
            { kind: 'payment', amount: 600, payment_method: 'GCash', paid_on: '2030-01-15' },
            { kind: 'discount', amount: 150, payment_method: null, paid_on: '2030-01-15' },
        ],
    };
    api.setOrders([order], 'all');
    get('#orders-body').listeners.click({ target: { closest: () => ({ dataset: { orderId: order.id } }) } });
    assert.equal(get('#payment-summary-total').textContent, '₱2,000');
    assert.equal(get('#payment-amount-paid').textContent, '₱600');
    assert.equal(get('#payment-discount').textContent, '₱150');
    assert.equal(get('#payment-balance').textContent, '₱1,250');
    assert.equal(get('#payment-form').hidden, true);
    assert.match(get('#payment-history-list').innerHTML, /GCash/);
    assert.match(get('#payment-history-list').innerHTML, /discount/i);
});

test('recording an additional payment sends its own method and date, and blocks a second click', async () => {
    const { api, get, inspectOrder, requests } = dashboardHarness();
    const order = { ...inspectOrder('Completed'), amount_paid: 400, discount_amount: 100, remaining_balance: 1500 };
    api.setOrders([order], 'all');
    get('#orders-body').listeners.click({ target: { closest: () => ({ dataset: { orderId: order.id } }) } });
    get('#record-payment').listeners.click();
    assert.equal(get('#payment-form').hidden, false);
    assert.equal(get('#payment-entry-amount').value, '');
    get('#use-full-balance').listeners.click();
    assert.equal(Number(get('#payment-entry-amount').value), 1500);
    get('#payment-entry-amount').value = '375';
    get('#payment-entry-method').value = 'GCash';
    get('#payment-entry-date').value = '2026-01-12';
    const form = get('#payment-form');
    const submission = form.listeners.submit({ preventDefault() {} });
    form.listeners.submit({ preventDefault() {} });
    assert.equal(requests.length, 1);
    const { request_id, ...payload } = JSON.parse(requests[0].options.body);
    assert.match(request_id, /^[0-9a-f-]{36}$/);
    assert.deepEqual(payload, {
        operation: 'record_payment', amount: 375, payment_method: 'GCash', paid_on: '2026-01-12',
        expected_status: 'Completed', expected_amount_paid: 400, expected_discount_amount: 100, expected_order_total: 2000,
    });
    const updated = { ...order, amount_paid: 775, remaining_balance: 1125 };
    requests[0].respond({ order: updated, message: 'Payment recorded.' });
    await settle();
    requests[1].respond({ orders: [updated], pagination: pagination(1, 1, 1) });
    await settle();
    requests[2].respond({ dashboard: { monthly: [], status_counts: {} }, customer_count: 1, inventory_count: 0 });
    await submission;
    assert.equal(get('#payment-amount-paid').textContent, '₱775');
    assert.equal(get('#payment-balance').textContent, '₱1,125');
    assert.match(get('#orders-body').innerHTML, /data-label="Balance due">₱1,125<\/td>/);
});

test('cancelled and declined orders keep their payment summary read-only', () => {
    const { get, inspectOrder, requests } = dashboardHarness();
    for (const status of ['Cancelled', 'Declined']) {
        inspectOrder(status);
        assert.equal(get('#order-payment-received').hidden, false);
        assert.equal(get('#payment-actions').hidden, true);
        for (const id of ['#record-payment', '#edit-payment']) {
            get(id).listeners.click();
            assert.equal(get('#payment-form').hidden, true);
        }
    }
    assert.equal(requests.length, 0);
});

test('retrying a payment after a network failure reuses the same receipt identifier', async () => {
    const { get, inspectOrder, requests } = dashboardHarness();
    inspectOrder('Confirmed');
    get('#record-payment').listeners.click();
    get('#payment-entry-amount').value = '250';
    const form = get('#payment-form');
    const first = form.listeners.submit({ preventDefault() {} });
    requests[0].respond({ message: 'Try again.' }, 503);
    await first;
    const retry = form.listeners.submit({ preventDefault() {} });
    assert.equal(JSON.parse(requests[0].options.body).request_id, JSON.parse(requests[1].options.body).request_id);
    requests[1].respond({ message: 'Try again.' }, 503);
    await retry;
});

for (const [target, operation, field, value] of [
    ['discount', 'set_discount', 'discount_amount', 120],
    ['legacy', 'correct_received', 'amount_paid', 0],
]) {
    test(`${operation} sends only the edited amount and refreshes a stale receipt`, async () => {
        const { api, get, inspectOrder, requests } = dashboardHarness();
        const order = {
            ...inspectOrder('Completed'), amount_paid: 1800, discount_amount: 200, remaining_balance: 0,
            payment_history: [{ kind: 'opening', amount: 1800, payment_method: null, paid_on: null }],
        };
        api.setOrders([order], 'all');
        get('#orders-body').listeners.click({ target: { closest: () => ({ dataset: { orderId: order.id } }) } });
        get('#edit-payment').listeners.click();
        get('#payment-edit-target').value = target;
        get('#payment-edit-target').listeners.change();
        get('#payment-entry-amount').value = String(value);
        const submission = get('#payment-form').listeners.submit({ preventDefault() {} });
        assert.deepEqual(JSON.parse(requests[0].options.body), {
            operation, [field]: value, expected_status: 'Completed', expected_amount_paid: 1800,
            expected_discount_amount: 200, expected_order_total: 2000,
        });
        requests[0].respond({ message: 'Review the current amount.' }, 409);
        await settle();
        requests[1].respond({ orders: [{ ...order, amount_paid: 1750, discount_amount: 250 }], pagination: pagination(1, 1, 1) });
        await settle();
        requests[2].respond({ dashboard: { monthly: [], status_counts: {} }, customer_count: 1, inventory_count: 0 });
        await submission;
        assert.equal(get('#payment-discount').textContent, '₱250');
        assert.match(get('#toast-message').textContent, /Review the current amount/);
    });
}

test('Edit payment loads the selected receipt and submits its corrected amount, method, and date', async () => {
    const { api, get, inspectOrder, requests } = dashboardHarness();
    const deposit = {
        kind: 'payment', receipt_id: 10, revision: 10, amount: 300, paid_on: '2026-01-12',
        payment_method: 'Cash', is_down_payment: true, edits: [],
    };
    const installment = { ...deposit, receipt_id: 12, revision: 14, amount: 500, payment_method: 'GCash', is_down_payment: false };
    const order = {
        ...inspectOrder('Completed'), amount_paid: 800, discount_amount: 100, remaining_balance: 1100,
        payment_history: [deposit, installment],
    };
    api.setOrders([order], 'all');
    get('#orders-body').listeners.click({ target: { closest: () => ({ dataset: { orderId: order.id } }) } });
    get('#edit-payment').listeners.click();
    const target = get('#payment-edit-target');
    assert.equal(target.value, 'receipt:12');
    assert.equal(Number(get('#payment-entry-amount').value), 500);
    target.value = 'receipt:10';
    target.listeners.change();
    assert.equal(Number(get('#payment-entry-amount').value), 300);
    assert.equal(get('#payment-entry-method').value, 'Cash');
    assert.equal(get('#payment-entry-date').value, '2026-01-12');
    get('#payment-entry-amount').value = '0';
    get('#payment-entry-amount').listeners.input();
    assert.equal(get('#save-payment-entry').textContent, 'Void payment');
    get('#payment-entry-amount').value = '375';
    get('#payment-entry-method').value = 'GCash';
    get('#payment-entry-date').value = '2026-01-11';
    get('#payment-entry-amount').listeners.input();
    assert.match(get('#payment-preview').textContent, /₱1,025/);
    const form = get('#payment-form');
    const submission = form.listeners.submit({ preventDefault() {} });
    const { request_id, ...edit } = JSON.parse(requests[0].options.body);
    assert.match(request_id, /^[0-9a-f-]{36}$/);
    assert.deepEqual(edit, {
        operation: 'edit_payment', receipt_id: 10, expected_revision: 10, amount: 375, paid_on: '2026-01-11',
        payment_method: 'GCash', expected_status: 'Completed', expected_amount_paid: 800,
        expected_order_total: 2000, expected_discount_amount: 100,
    });
    requests[0].respond({ message: 'Try again.' }, 503);
    await submission;
    const retry = form.listeners.submit({ preventDefault() {} });
    assert.equal(JSON.parse(requests[1].options.body).request_id, request_id);
    requests[1].respond({ message: 'Try again.' }, 503);
    await retry;
});

test('receipt history keeps the original details alongside the edited payment', () => {
    const { api, get, inspectOrder } = dashboardHarness();
    const before = { amount: 540, payment_method: 'Cash', paid_on: '2026-01-11' };
    const after = { amount: 460, payment_method: 'GCash', paid_on: '2026-01-13' };
    const order = {
        ...inspectOrder('Confirmed'), amount_paid: 460, remaining_balance: 1540,
        payment_history: [{ ...after, kind: 'payment', receipt_id: 3, revision: 4, is_down_payment: true,
            edits: [{ changed_on: '2026-01-15', before, after }] }],
    };
    api.setOrders([order], 'all');
    get('#orders-body').listeners.click({ target: { closest: () => ({ dataset: { orderId: order.id } }) } });
    const history = get('#payment-history-list').innerHTML;
    assert.match(history, /₱540/);
    assert.match(history, /₱460/);
    assert.match(history, /\bCash\b/);
    assert.match(history, /GCash/);
    assert.match(history, /<details\b/);
});

test('changing status refreshes the active filter and removes a nonmatching order', async () => {
    const { api, inspectOrder, requests, statusActions } = dashboardHarness();
    inspectOrder('Pending confirmation', 'Pending confirmation');
    const pending = statusActions.Confirmed.listeners.click();
    assert.equal(requests[0].url, 'https://example.test/orders/1/status');
    assert.equal(requests[0].options.method, 'PATCH');
    assert.deepEqual(JSON.parse(requests[0].options.body), { status: 'Confirmed', expected_status: 'Pending confirmation' });
    assert.equal(statusActions.Declined.disabled, true);
    statusActions.Declined.listeners.click();
    assert.equal(requests.length, 1);
    requests[0].respond({ order: { id: 'TB-1', database_id: 1, status: 'Confirmed' }, message: 'Saved' });
    await settle();
    assert.equal(new URL(requests[1].url).searchParams.get('status'), 'Pending confirmation');
    requests[1].respond({ orders: [], pagination: pagination() });
    await settle();
    requests[2].respond({ dashboard: { monthly: [], status_counts: {} }, customer_count: 1, inventory_count: 0 });
    await pending;
    assert.equal(api.state().orders.length, 0);
});

test('an unsuccessful status action re-enables both choices and can be retried', async () => {
    const { api, get, inspectOrder, requests, statusActions } = dashboardHarness();
    inspectOrder('Confirmed');
    const first = statusActions.Completed.listeners.click();
    assert.deepEqual(JSON.parse(requests[0].options.body), { status: 'Completed', expected_status: 'Confirmed' });
    requests[0].respond({ message: 'Update unavailable' }, 503);
    await first;
    await settle();
    assert.ok(get('#toast-message').textContent);
    assert.equal(statusActions.Completed.disabled, false);
    assert.equal(statusActions.Cancelled.disabled, false);
    assert.equal(api.state().orders[0].status, 'Confirmed');

    const retry = statusActions.Cancelled.listeners.click();
    assert.deepEqual(JSON.parse(requests[1].options.body), { status: 'Cancelled', expected_status: 'Confirmed' });
    requests[1].respond({ message: 'Update unavailable' }, 503);
    await retry;
});

test('a conflicting status update reloads the order and refreshes dashboard counts', async () => {
    const { get, inspectOrder, requests, statusActions } = dashboardHarness();
    const order = inspectOrder('Pending confirmation');
    const pending = statusActions.Declined.listeners.click();
    requests[0].respond({ message: 'Order already updated' }, 409);
    await settle();
    assert.equal(new URL(requests[1].url).pathname, '/orders');
    requests[1].respond({ orders: [{ ...order, status: 'Confirmed' }], pagination: pagination(1, 1, 1) });
    await settle();
    assert.equal(new URL(requests[2].url).pathname, '/summary');
    requests[2].respond({ dashboard: { monthly: [], status_counts: {} }, customer_count: 1, inventory_count: 0 });
    await pending;
    await settle();
    assert.equal(get('#inspector-status').textContent, 'Confirmed');
    assert.equal(statusActions.Declined.hidden, true);
    assert.equal(statusActions.Completed.hidden, false);
});

for (const [status, target] of [
    ['Pending confirmation', 'Confirmed'], ['Pending confirmation', 'Declined'],
    ['Confirmed', 'Completed'], ['Confirmed', 'Cancelled'],
]) {
    test(`scheduled ${status.toLowerCase()} order can be marked ${target.toLowerCase()} from its filtered month`, async () => {
        const { get, requests, statusActions, reloads, url, history } = scheduleHarness(status);
        assert.equal(get('#schedule-dialog').open, true);
        assert.equal(statusActions[target].hidden, false);

        const update = statusActions[target].listeners.click();
        const expected = { status: target, expected_status: status };
        assert.equal(requests[0].url, 'https://example.test/orders/17/status');
        assert.equal(requests[0].options.method, 'PATCH');
        assert.equal(requests[0].options.headers['X-CSRF-TOKEN'], 'csrf');
        assert.deepEqual(JSON.parse(requests[0].options.body), expected);
        requests[0].respond({ order: { id: 'TB-SCHEDULE', database_id: 17, status: target, amount_paid: 2000 }, message: 'Order updated.' });
        await update;
        await settle();
        assert.deepEqual(reloads, [url]);
        assert.match(history.state.scheduleNotice, /TB-SCHEDULE/);
        assert.ok(history.state.scheduleNotice.includes(target));
    });
}

for (const status of ['Pending confirmation', 'Confirmed', 'Completed']) {
    test(`a scheduled ${status.toLowerCase()} booking opens its exact receipt across all dates`, async () => {
        const schedule = scheduleHarness(status);
        assert.match(schedule.get('#schedule-payment').textContent, /Partially paid.*₱500 received.*₱1,500 due/);
        assert.equal(schedule.get('#schedule-open-label').textContent, 'Update payment');
        const { get, requests, document } = dashboardHarness(schedule.get('#schedule-open-order').hash);
        const filters = new URL(requests[0].url).searchParams;
        assert.equal(filters.get('status') ?? 'all', 'all');
        assert.equal(filters.get('date') ?? 'all', 'all');
        assert.equal(filters.get('q'), 'TB-SCHEDULE');

        const order = {
            id: 'TB-SCHEDULE', database_id: 17, status, customer: 'Anna', phone: '09170000001',
            schedule: '2030-01-15T15:45', fulfillment_method: 'Pickup', total: 2000, amount_paid: 500,
            remaining_balance: 1500, discount_amount: 0, payment: 'Deposit received', payment_method: 'Cash', items: [],
        };
        requests[0].respond({ orders: [{ ...order, id: 'TB-SCHEDULE-2' }, order], pagination: pagination(1, 1, 2) });
        await settle();
        assert.equal(get('#inspector-id').textContent, '#TB-SCHEDULE');
        assert.equal(document.activeElement, get('#payment-received-heading'));
        assert.equal(get('#payment-amount-paid').textContent, '₱500');
        assert.equal(get('#payment-balance').textContent, '₱1,500');
        assert.match(get('#order-payment').textContent, /Partially paid/);
    });
}

test('schedule status failures keep the dialog usable and a conflict refreshes its filtered month', async () => {
    const { get, requests, statusActions, reloads, url } = scheduleHarness('Confirmed');
    const first = statusActions.Cancelled.listeners.click();
    requests[0].respond({ message: 'Please retry.' }, 503);
    await first;
    await settle();
    assert.deepEqual(reloads, []);
    assert.equal(get('#schedule-dialog').open, true);
    assert.equal(statusActions.Cancelled.disabled, false);
    assert.ok(get('#schedule-status-message').textContent);

    const retry = statusActions.Cancelled.listeners.click();
    requests[1].respond({ message: 'Order changed.' }, 409);
    await retry;
    await settle();
    assert.deepEqual(reloads, [url]);
});

test('inventory edits send multipart POST with method override and an empty cost', async () => {
    const { requests, get } = dashboardHarness();
    get('#inventory-form').formValues = { id: '3', name: 'Packaging', unit_cost: '' };
    const pending = get('#inventory-form').listeners.submit({ preventDefault() {} });
    assert.equal(requests[0].options.method, 'POST');
    assert.equal(requests[0].options.body.get('_method'), 'PATCH');
    assert.equal(requests[0].options.body.get('unit_cost'), '');
    requests[0].respond({ item: { id: 3, name: 'Packaging', unit: 'piece', unit_cost: null }, message: 'Saved' });
    await settle();
    requests[1].respond({ dashboard: { monthly: [], status_counts: {} }, customer_count: 0, inventory_count: 1 });
    await pending;
});

test('order deletion uses multipart POST with DELETE override and refreshes the dashboard', async () => {
    const { api, requests, get } = dashboardHarness();
    api.setOrders([{ id: 'TB-1', database_id: 1 }]);
    const pending = get('#confirm-delete-order').listeners.click();
    assert.equal(requests[0].options.method, 'POST');
    assert.equal(requests[0].options.body.get('_method'), 'DELETE');
    assert.equal(requests[0].options.headers['X-CSRF-TOKEN'], 'csrf');
    requests[0].respond({ message: 'Deleted' });
    await settle();
    requests[1].respond({ orders: [], pagination: pagination() });
    await settle();
    requests[2].respond({ dashboard: { monthly: [], status_counts: {} }, customer_count: 1, inventory_count: 0 });
    await pending;
    assert.equal(api.state().orders.length, 0);
    assert.equal(get('#toast-message').textContent, 'Deleted');
});

test('order edits submit every selected belly using multipart method override', async () => {
    const { inspectOrder, requests, get } = dashboardHarness();
    const order = inspectOrder('Confirmed');
    get('#edit-order-form').formValues = {
        customer: 'Local Test', 'items[0][package]': 'handaan', 'items[0][flavor]': 'Spicy',
        'items[1][package]': 'barkadahan', 'items[1][flavor]': 'Regular',
    };
    const pending = get('#edit-order-form').listeners.submit({ preventDefault() {} });
    assert.equal(requests[0].options.method, 'POST');
    assert.equal(requests[0].options.body.get('_method'), 'PATCH');
    assert.equal(requests[0].options.body.get('items[0][package]'), 'handaan');
    assert.equal(requests[0].options.body.get('items[1][flavor]'), 'Regular');
    requests[0].respond({ order: { ...order, customer: 'Local Test' }, message: 'Updated' });
    await settle();
    requests[1].respond({ orders: [], pagination: pagination() });
    await settle();
    requests[2].respond({ dashboard: { monthly: [], status_counts: {} }, customer_count: 1, inventory_count: 0 });
    await pending;
    assert.equal(get('#toast-message').textContent, 'Updated');
});
