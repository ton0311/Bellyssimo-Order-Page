<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreAdminOrderRequest;
use App\Http\Requests\UpdateAdminOrderRequest;
use App\Http\Requests\UpdateOrderPaymentRequest;
use App\Http\Requests\UpdateOrderStatusRequest;
use App\Jobs\SendOrderEmail;
use App\Models\Customer;
use App\Models\InventoryItem;
use App\Models\Order;
use App\Models\OrderAudit;
use App\Services\ExpenseReport;
use App\Services\OrderAuditLogger;
use App\Services\OrderEmailService;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminOrderController extends Controller
{
    private const ORDERS_PER_PAGE = 50;

    private const PACKAGES = [
        'barkadahan' => [
            'name' => Order::BARKADAHAN_NAME,
            'weight' => '3 kg',
            'price' => 2000,
            'image' => 'images/lechon-barkadahan-3kg-480.jpg',
        ],
        'salo-salo' => [
            'name' => 'Bellyssimo Salo-Salo',
            'weight' => '4 kg',
            'price' => 2550,
            'image' => 'images/lechon-salo-salo-4kg-480.jpg',
        ],
        'handaan' => [
            'name' => 'Bellyssimo Handaan',
            'weight' => '5 kg',
            'price' => 2950,
            'image' => 'images/lechon-handaan-5kg-480.jpg',
        ],
    ];

    public function index(): View
    {
        $upcoming = $this->ordersListQuery(['date' => 'upcoming'])
            ->paginate(self::ORDERS_PER_PAGE, page: 1);
        $ordersPage = $this->paginatedOrdersPayload($upcoming);
        $inventoryItems = InventoryItem::query()->orderBy('name')->get();
        $dashboard = $this->dashboardData();

        return view('admin.orders', [
            'orders' => $ordersPage['orders'],
            'packages' => self::PACKAGES,
            'ordersPagination' => $ordersPage['pagination'],
            'customerCount' => Customer::query()->count(),
            'inventoryItems' => $inventoryItems,
            'dashboard' => $dashboard,
        ]);
    }

    public function data(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'in:all,Pending confirmation,Confirmed,Completed,Completed with balance,Declined,Cancelled'],
            'date' => ['nullable', 'in:all,today,upcoming,next7'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $paginator = $this->ordersListQuery($filters)
            ->paginate(self::ORDERS_PER_PAGE)
            ->withQueryString();

        return response()->json($this->paginatedOrdersPayload($paginator));
    }

    public function export(Request $request): StreamedResponse
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'in:all,Pending confirmation,Confirmed,Completed,Completed with balance,Declined,Cancelled'],
            'date' => ['nullable', 'in:all,today,upcoming,next7'],
        ]);

        return response()->streamDownload(function () use ($filters): void {
            $output = fopen('php://output', 'wb');
            $writeCsv = static fn (array $fields): int|false => fputcsv($output, $fields, ',', '"', '');
            $writeCsv([
                'Order ID',
                'Customer',
                'Phone',
                'Email',
                'Package',
                'Flavor',
                'Schedule',
                'Fulfillment',
                'Payment Method',
                'Payment Status',
                'Total',
                'Amount Paid',
                'Remaining Balance',
                'Status',
                'Note',
                'Discount',
            ]);

            foreach ($this->ordersListQuery($filters)->cursor() as $order) {
                $payload = $this->dashboardPayload($order, includeHistory: false);
                $writeCsv([
                    $payload['id'],
                    $payload['customer'],
                    $payload['phone'],
                    $payload['email'],
                    $payload['package'],
                    $payload['flavor'],
                    $payload['schedule'],
                    $payload['fulfillment'],
                    $payload['payment_method'],
                    $payload['payment'],
                    $payload['total'],
                    $payload['amount_paid'],
                    $payload['remaining_balance'],
                    $payload['status'],
                    $payload['note'],
                    $payload['discount_amount'],
                ]);
            }

            fclose($output);
        }, 'bellyssimo-orders-'.now('Asia/Manila')->toDateString().'.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    public function summary(): JsonResponse
    {
        return response()->json([
            'dashboard' => $this->dashboardData(),
            'customer_count' => Customer::query()->count(),
            'inventory_count' => InventoryItem::query()->count(),
        ]);
    }

    public function reports(ExpenseReport $expenses): JsonResponse
    {
        $today = CarbonImmutable::today('Asia/Manila');
        $packageMix = ['3 kg' => 0, '4 kg' => 0, '5 kg' => 0];

        Order::query()
            ->select(['id', 'items'])
            ->orderBy('id')
            ->chunkById(500, function ($orders) use (&$packageMix): void {
                foreach ($orders as $order) {
                    foreach ($order->items as $item) {
                        $weight = $item['package']['weight'] ?? null;

                        if (is_string($weight) && array_key_exists($weight, $packageMix)) {
                            $packageMix[$weight]++;
                        }
                    }
                }
            });

        $packageMax = max(1, ...array_values($packageMix));

        return response()->json([
            'month_finances' => $expenses->ready() ? $expenses->summary($today->startOfMonth(), $today->endOfMonth()) : null,
            'package_mix' => collect($packageMix)->map(
                fn (int $count, string $weight): array => [
                    'weight' => $weight,
                    'count' => $count,
                    'width' => max(3, (int) round(($count / $packageMax) * 100)),
                ],
            )->values(),
        ]);
    }

    public function schedule(Request $request): View
    {
        $today = CarbonImmutable::now('Asia/Manila')->startOfDay();
        $requestedMonth = $request->query('month');
        $month = is_string($requestedMonth) && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $requestedMonth) === 1
            ? CarbonImmutable::createFromFormat('!Y-m', $requestedMonth, $today->getTimezone())
            : $today->startOfMonth();
        $requestedStatus = $request->query('status');
        $orderStatus = match ($requestedStatus) {
            'pending' => 'Pending confirmation',
            'confirmed' => 'Confirmed',
            'completed' => 'Completed',
            default => null,
        };
        $requestedView = $request->query('view');
        $scheduleView = in_array($requestedView, ['orders', 'kitchen', 'handoffs'], true) ? $requestedView : 'orders';

        $monthOrders = Order::query()
            ->where('preferred_date', '>=', $month->toDateString())
            ->where('preferred_date', '<', $month->addMonth()->toDateString());
        $orderModels = (clone $monthOrders)
            ->with('paymentAudits')
            ->whereNotIn('status', ['Declined', 'Cancelled'])
            ->when($orderStatus, fn (Builder $query, string $status): Builder => $query->where('status', $status))
            ->orderBy('preferred_date')
            ->orderBy('preferred_time')
            ->get();
        $pendingCount = match ($orderStatus) {
            null => $orderModels->where('status', 'Pending confirmation')->count(),
            'Pending confirmation' => $orderModels->count(),
            default => $monthOrders->where('status', 'Pending confirmation')->count(),
        };
        $orders = $orderModels
            ->map(fn (Order $order): array => $this->dashboardPayload($order))
            ->values();
        $ordersByDate = $orders->groupBy(
            fn (array $order): string => substr($order['schedule'], 0, 10),
        );
        $calendarStart = $month->startOfWeek(CarbonInterface::SUNDAY);
        $days = collect(range(0, 41))->map(function (int $offset) use ($calendarStart, $month, $today, $ordersByDate): array {
            $date = $calendarStart->addDays($offset);

            return [
                'date' => $date,
                'is_current_month' => $date->month === $month->month,
                'is_today' => $date->isSameDay($today),
                'orders' => $ordersByDate->get($date->toDateString(), collect()),
            ];
        });

        return view('admin.schedule', [
            'today' => $today,
            'month' => $month,
            'scheduleStatus' => $orderStatus === null ? 'all' : $requestedStatus,
            'scheduleView' => $scheduleView,
            'days' => $days,
            'orders' => $orders,
            'allOrdersCount' => Order::query()->count(),
            'totalOrders' => $orderModels->count(),
            'totalBellies' => $orderModels->sum('quantity'),
            'pickupCount' => $orderModels->where('fulfillment', 'Pickup')->count(),
            'deliveryCount' => $orderModels->where('fulfillment', 'Delivery')->count(),
            'pendingCount' => $pendingCount,
        ]);
    }

    public function store(StoreAdminOrderRequest $request, OrderAuditLogger $auditLogger): JsonResponse
    {
        $data = $request->validated();
        $package = self::PACKAGES[$data['package']];
        $spicyUpgrade = $data['flavor'] === 'Spicy' ? 50 : 0;
        $schedule = CarbonImmutable::parse($data['schedule'], 'Asia/Manila');
        $item = [
            'package_key' => $data['package'],
            'package' => $package,
            'flavor' => $data['flavor'],
            'spicy_upgrade' => $spicyUpgrade,
            'line_total' => $package['price'] + $spicyUpgrade,
        ];

        $total = $item['line_total'];
        $downPayment = (int) ($data['down_payment'] ?? 0);
        if (! array_key_exists('down_payment', $data) && ($data['payment'] ?? null) === 'Paid') {
            $downPayment = $total;
        }

        $submittedAt = CarbonImmutable::now('Asia/Manila');
        $order = new Order([
            'reference' => 'TB-'.$submittedAt->format('Ymd').'-'.Str::upper(Str::random(4)),
            'items' => [$item],
            'quantity' => 1,
            'package_subtotal' => $package['price'],
            'spicy_subtotal' => $spicyUpgrade,
            'order_total' => $total,
            ...$this->paymentValues('Pending confirmation', $total, $downPayment, amountField: 'down_payment'),
            'fulfillment' => $data['fulfillment'],
            'delivery_location' => $data['delivery_location'] ?? null,
            'customer_name' => $data['customer'],
            'contact_number' => '+63'.$data['phone'],
            'email' => $data['email'] ?? null,
            'preferred_date' => $schedule->toDateString(),
            'preferred_time' => $schedule->format('H:i'),
            'notes' => $data['note'] ?? null,
            'status' => 'Pending confirmation',
            'payment_method' => $data['payment_method'],
            'submitted_at' => $submittedAt->utc(),
        ]);
        DB::transaction(function () use ($order, $auditLogger, $request, $downPayment, $submittedAt): void {
            $order->save();
            $this->syncCustomer($order);
            $auditLogger->record($order, 'admin_created', [], $order->only([
                'status', 'payment_status', 'amount_paid', 'order_total',
            ]), $request);
            if ($downPayment > 0) {
                $auditLogger->record($order, 'payment_recorded', [], [
                    'amount' => $downPayment,
                    'source' => 'booking',
                    'payment_method' => $order->payment_method,
                    'paid_on' => $submittedAt->toDateString(),
                ], $request);
            }
        });

        if ($order->email) {
            SendOrderEmail::dispatch(
                $order->getKey(),
                OrderEmailService::CONFIRMATION,
                null,
                'order-confirmation-'.$order->reference,
            );
        }

        SendOrderEmail::dispatch(
            $order->getKey(),
            OrderEmailService::OWNER_NOTIFICATION,
            null,
            'new-order-notification-'.$order->reference,
        );

        return response()->json([
            'message' => 'Order added to the dashboard.',
            'order' => $this->dashboardPayload($order),
        ], 201);
    }

    public function updateStatus(
        UpdateOrderStatusRequest $request,
        Order $order,
        OrderAuditLogger $auditLogger,
    ): JsonResponse {
        $status = $request->validated('status');
        [$order, $previousStatus] = DB::transaction(function () use ($order, $status, $request, $auditLogger): array {
            $order = Order::query()->lockForUpdate()->findOrFail($order->getKey());
            $previousStatus = $order->status;
            $this->checkOrderSnapshot($order, $request->validated());

            $beforeValues = $order->only(['status', 'payment_status', 'amount_paid', 'discount_amount', 'completed_at']);
            $beforeValues['amount_paid'] = $order->amountReceived();
            $updates = ['status' => $status];
            if ($status === 'Completed') {
                $amountPaid = $request->validated('amount_paid');
                $balanceAction = $request->validated('balance_action');
                if ($previousStatus === 'Completed') {
                    $amountChanged = $amountPaid !== null && (int) $amountPaid !== $order->amountReceived();
                    $requestedDiscount = $balanceAction === 'keep_due' ? 0 : $order->order_total - $order->amountReceived();
                    $settlementChanged = ($amountPaid !== null || $balanceAction !== null)
                        && $requestedDiscount !== (int) $order->discount_amount;
                    abort_if($amountChanged || $settlementChanged, 409, 'This order is already completed. Use Payment received to correct its payment.');

                    return [$order->load('paymentAudits'), $previousStatus];
                }
                $discount = (int) $order->discount_amount;
                if ($amountPaid !== null || $balanceAction !== null) {
                    $amountPaid ??= $order->amountReceived();
                    $discount = $balanceAction === 'keep_due' ? 0 : $order->order_total - (int) $amountPaid;
                }
                $updates += $this->paymentValues($status, $order->order_total, (int) ($amountPaid ?? $order->amountReceived()), $discount);
                $updates['completed_at'] = now();
            } elseif ($previousStatus === 'Completed') {
                $updates += $this->paymentValues($status, $order->order_total, $order->amountReceived(), (int) $order->discount_amount);
                $updates['completed_at'] = null;
            }

            $order->update($updates);
            if ($order->wasChanged(array_keys($beforeValues))) {
                $auditLogger->record($order, 'status_updated', $beforeValues, $order->only(array_keys($beforeValues)), $request);
            }

            return [$order->load('paymentAudits'), $previousStatus];
        });

        $emailKinds = match ($status) {
            'Confirmed' => array_values(array_filter([
                OrderEmailService::CONFIRMED,
                $order->payment_method === 'GCash' ? OrderEmailService::GCASH_PAYMENT : null,
            ])),
            'Declined' => [OrderEmailService::DECLINED],
            'Completed' => [OrderEmailService::COMPLETED],
            default => [],
        };

        if (! $request->boolean('correction') && $previousStatus !== $status && $order->email && $emailKinds !== []) {
            $transition = hash('sha256', $previousStatus.'|'.$status.'|'.$order->updated_at?->toISOString());

            foreach ($emailKinds as $emailKind) {
                SendOrderEmail::dispatch(
                    $order->getKey(),
                    $emailKind,
                    $status,
                    'order-status-'.$order->reference.'-'.$emailKind.'-'.substr($transition, 0, 32),
                );
            }
        }

        return response()->json([
            'message' => match (true) {
                $status !== 'Completed' => 'Order status updated.',
                $order->payment_status === Order::BALANCE_DUE => 'Order marked Completed with a balance due.',
                default => 'Order marked Completed and Paid.',
            },
            'order' => $this->dashboardPayload($order),
        ]);
    }

    public function update(
        UpdateAdminOrderRequest $request,
        Order $order,
        OrderAuditLogger $auditLogger,
    ): JsonResponse {
        $data = $request->validated();
        $schedule = CarbonImmutable::parse($data['schedule'], 'Asia/Manila');

        $order = DB::transaction(function () use ($request, $order, $data, $schedule, $auditLogger): Order {
            $order = Order::query()->lockForUpdate()->findOrFail($order->getKey());
            $beforeValues = $order->only([
                'items', 'quantity', 'package_subtotal', 'spicy_subtotal', 'order_total',
                'amount_paid', 'payment_status', 'customer_name', 'contact_number', 'email',
                'preferred_date', 'preferred_time', 'fulfillment', 'delivery_location', 'payment_method', 'notes',
            ]);
            $updates = [
                'customer_name' => $data['customer'],
                'contact_number' => '+63'.$data['phone'],
                'email' => $data['email'] ?? null,
                'preferred_date' => $schedule->toDateString(),
                'preferred_time' => $schedule->format('H:i'),
                'fulfillment' => $data['fulfillment'],
                'delivery_location' => $data['delivery_location'] ?? null,
                'payment_method' => $data['payment_method'],
                'notes' => $data['note'] ?? null,
            ];

            if (isset($data['items'])) {
                $currentItems = array_map(fn (array $item): array => [
                    'package' => $item['package_key'],
                    'flavor' => $item['flavor'],
                ], $order->items);
                $requestedItems = array_map(fn (array $item): array => [
                    'package' => $item['package'],
                    'flavor' => $item['flavor'],
                ], array_values($data['items']));

                if ($requestedItems !== $currentItems) {
                    $items = array_map(function (array $item): array {
                        $package = self::PACKAGES[$item['package']];
                        $spicyUpgrade = $item['flavor'] === 'Spicy' ? 50 : 0;

                        return [
                            'package_key' => $item['package'],
                            'package' => $package,
                            'flavor' => $item['flavor'],
                            'spicy_upgrade' => $spicyUpgrade,
                            'line_total' => $package['price'] + $spicyUpgrade,
                        ];
                    }, $requestedItems);
                    $total = array_sum(array_column($items, 'line_total'));

                    if ($total - $order->discount_amount < $order->amountReceived()) {
                        throw ValidationException::withMessages([
                            'items' => 'The new total after discount is below the amount already paid. Review the recorded payment and discount before changing the items.',
                        ]);
                    }

                    if ($order->status === 'Completed' && $total !== $order->order_total) {
                        throw ValidationException::withMessages([
                            'items' => 'Change the order status from Completed before changing its total.',
                        ]);
                    }

                    $updates = array_merge($updates, [
                        'items' => $items,
                        'quantity' => count($items),
                        'package_subtotal' => array_sum(array_column(array_column($items, 'package'), 'price')),
                        'spicy_subtotal' => array_sum(array_column($items, 'spicy_upgrade')),
                        'order_total' => $total,
                    ]);
                    if ($order->status !== 'Completed') {
                        $updates += $this->paymentValues($order->status, $total, $order->amountReceived(), (int) $order->discount_amount);
                    }
                }
            }

            $order->update($updates);
            $order->refresh();
            $this->syncCustomer($order);
            $afterValues = $order->only(array_keys($beforeValues));

            if ($beforeValues !== $afterValues) {
                $auditLogger->record($order, 'details_updated', $beforeValues, $afterValues, $request);
            }

            return $order->load('paymentAudits');
        });

        return response()->json([
            'message' => 'Order details updated.',
            'order' => $this->dashboardPayload($order),
        ]);
    }

    public function updatePayment(
        UpdateOrderPaymentRequest $request,
        Order $order,
        OrderAuditLogger $auditLogger,
    ): JsonResponse {
        $data = $request->validated();
        $operation = $data['operation'] ?? null;
        $order = DB::transaction(function () use ($order, $data, $operation, $auditLogger, $request): Order {
            $order = Order::query()->lockForUpdate()->findOrFail($order->getKey());
            if (isset($data['request_id'])) {
                $priorReceipt = $order->paymentAudits()->whereIn('event', ['payment_recorded', 'payment_edited'])
                    ->where('after_values->request_id', $data['request_id'])->first();
                if ($priorReceipt) {
                    $prior = $priorReceipt->after_values;
                    $sameTarget = ($prior['receipt_id'] ?? null) === (isset($data['receipt_id']) ? (int) $data['receipt_id'] : null);
                    $sameRevision = ($prior['expected_revision'] ?? null) === (isset($data['expected_revision']) ? (int) $data['expected_revision'] : null);
                    abort_unless($sameTarget && $sameRevision && OrderAudit::receiptDetails($prior) === OrderAudit::receiptDetails($data),
                        409, 'That payment reference was already used for different details.');

                    return $order->load('paymentAudits');
                }
            }
            $this->checkOrderSnapshot($order, $data);
            if (in_array($order->status, ['Cancelled', 'Declined'], true)) {
                throw ValidationException::withMessages([
                    'amount_paid' => 'Payment received is read-only for cancelled and declined orders.',
                ]);
            }
            if ($operation === 'edit_payment') {
                return $this->editReceipt($order, $data, $auditLogger, $request);
            }

            $beforeValues = $order->only(['amount_paid', 'discount_amount', 'payment_status']);
            $beforeValues['amount_paid'] = $order->amountReceived();
            $discount = (int) $order->discount_amount;
            $amountPaid = $beforeValues['amount_paid'];
            $amountField = 'amount_paid';
            switch ($operation) {
                case 'record_payment':
                    $amountPaid += (int) $data['amount'];
                    $amountField = 'amount';
                    break;
                case 'set_discount':
                    $discount = (int) $data['discount_amount'];
                    if ($discount > $order->order_total - $amountPaid) {
                        throw ValidationException::withMessages(['discount_amount' => 'The discount cannot exceed the order total less the amount already received.']);
                    }
                    break;
                case 'correct_received':
                    $amountPaid = (int) $data['amount_paid'];
                    break;
                default:
                    $amountPaid = (int) $data['amount_paid'];
                    $balanceAction = $data['balance_action'] ?? null;
                    if ($balanceAction !== null && $order->status !== 'Completed') {
                        throw ValidationException::withMessages(['balance_action' => 'Choose how to settle the balance when the order is completed.']);
                    }
                    if ($order->status === 'Completed') {
                        if ($balanceAction === 'discount' || ($balanceAction === null && $order->payment_status !== Order::BALANCE_DUE)) {
                            $discount = $order->order_total - $amountPaid;
                        } elseif ($balanceAction === 'keep_due') {
                            $discount = 0;
                        }
                    }
            }
            $order->update($this->paymentValues($order->status, $order->order_total, $amountPaid, $discount, $amountField));
            $afterValues = $order->only(array_keys($beforeValues));
            if ($operation === 'record_payment') {
                $auditLogger->record($order, 'payment_recorded', $beforeValues, [
                    ...$afterValues,
                    ...OrderAudit::receiptDetails($data),
                    'request_id' => $data['request_id'],
                ], $request);
            } elseif ($beforeValues !== $afterValues) {
                $auditLogger->record($order, 'payment_updated', $beforeValues, $afterValues, $request);
            }

            return $order->load('paymentAudits');
        }, attempts: 3);

        return response()->json([
            'message' => match ($operation) {
                'record_payment' => 'Payment recorded.',
                'edit_payment' => (int) $data['amount'] === 0 ? 'Payment voided.' : 'Payment updated.',
                'set_discount' => 'Discount saved.',
                'correct_received' => 'Received total corrected.',
                default => $order->amountReceived() === 0 && $order->status !== 'Completed' ? 'Payment amount cleared.' : 'Payment amount saved.',
            },
            'order' => $this->dashboardPayload($order),
        ]);
    }

    /** @param array<string, mixed> $data */
    private function editReceipt(Order $order, array $data, OrderAuditLogger $auditLogger, Request $request): Order
    {
        $receiptId = (int) $data['receipt_id'];
        $receipt = collect($order->paymentHistory())->firstWhere('receipt_id', $receiptId);
        if ($receipt === null) {
            throw ValidationException::withMessages(['receipt_id' => 'Choose a recorded payment on this order.']);
        }
        abort_if($receipt['revision'] !== (int) $data['expected_revision'], 409, 'This payment has already changed. Review its latest details before editing it.');

        $before = OrderAudit::receiptDetails($receipt);
        $after = OrderAudit::receiptDetails($data);
        if ($before === $after) {
            return $order;
        }

        $previousTotal = $order->amountReceived();
        $newTotal = $previousTotal - $before['amount'] + $after['amount'];
        if ($newTotal < 0) {
            throw ValidationException::withMessages(['amount' => 'This edit would make the received total negative. Review the earlier receipt adjustments.']);
        }
        $order->update($this->paymentValues($order->status, $order->order_total, $newTotal, (int) $order->discount_amount, 'amount'));
        $auditLogger->record($order, 'payment_edited', [
            ...$before,
            'amount_paid' => $previousTotal,
        ], [
            ...$after,
            'amount_paid' => $newTotal,
            'receipt_id' => $receiptId,
            'expected_revision' => (int) $data['expected_revision'],
            'request_id' => $data['request_id'],
        ], $request);

        return $order->load('paymentAudits');
    }

    /** @param array<string, mixed> $data */
    private function checkOrderSnapshot(Order $order, array $data): void
    {
        abort_if(isset($data['expected_status']) && $data['expected_status'] !== $order->status,
            409, 'This order’s status has already changed. Check its current status before continuing.');

        $amountChanged = isset($data['expected_amount_paid']) && (int) $data['expected_amount_paid'] !== $order->amountReceived();
        $totalChanged = isset($data['expected_order_total']) && (int) $data['expected_order_total'] !== (int) $order->order_total;
        $discountChanged = isset($data['expected_discount_amount']) && (int) $data['expected_discount_amount'] !== (int) $order->discount_amount;
        abort_if($amountChanged || $totalChanged || $discountChanged, 409, 'This order’s payment or price has changed. Review the latest amounts and try again.');
    }

    /** @return array{amount_paid: int, discount_amount: int, payment_status: string} */
    private function paymentValues(string $status, int $total, int $amountPaid, int $discount = 0, string $amountField = 'amount_paid'): array
    {
        if ($amountPaid > $total || $amountPaid > $total - $discount) {
            throw ValidationException::withMessages([$amountField => 'The amount received cannot be more than the order total after discount.']);
        }

        return [
            'amount_paid' => $amountPaid,
            'discount_amount' => $discount,
            'payment_status' => match (true) {
                $amountPaid === $total - $discount => 'Paid',
                $status === 'Completed' => Order::BALANCE_DUE,
                $amountPaid === 0 => 'Unpaid',
                default => 'Deposit received',
            },
        ];
    }

    public function destroy(Request $request, Order $order, OrderAuditLogger $auditLogger): JsonResponse
    {
        $reference = $order->reference;
        DB::transaction(function () use ($request, $order, $auditLogger): void {
            $order = Order::query()->lockForUpdate()->findOrFail($order->getKey());
            $auditLogger->record(
                $order,
                'deleted',
                [
                    'status' => $order->status,
                    'payment_status' => $order->payment_status,
                    'amount_paid' => $order->amount_paid,
                    'order_total' => $order->order_total,
                ],
                [],
                $request,
            );
            $order->delete();
        });

        return response()->json([
            'message' => "Order {$reference} was deleted.",
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function dashboardPayload(Order $order, bool $includeHistory = true): array
    {
        $items = collect($order->items)->map(function (array $item): array {
            return [
                'package_key' => $item['package_key'],
                'name' => Order::packageDisplayName($item['package']['name']),
                'weight' => $item['package']['weight'],
                'flavor' => $item['flavor'],
                'line_total' => $item['line_total'],
                'image' => asset($item['package']['image']),
            ];
        })->values();
        $packageSummary = $items->count() === 1
            ? $items->first()['name'].' ('.$items->first()['weight'].')'
            : $items->count().' bellies · '.$items->map(fn (array $item): string => $item['weight'])->join(' + ');
        $spicyCount = $items->where('flavor', 'Spicy')->count();
        $flavorSummary = match (true) {
            $spicyCount === 0 => 'Regular',
            $spicyCount === $items->count() => 'Spicy (+₱'.number_format($order->spicy_subtotal).')',
            default => 'Mixed · '.$spicyCount.' spicy, '.($items->count() - $spicyCount).' regular',
        };
        $fulfillment = $order->fulfillment === 'Delivery'
            ? 'Delivery · '.$order->delivery_location
            : 'Pickup · '.config('store.pickup_location');
        $amountPaid = $order->amountReceived();

        return [
            'database_id' => $order->getKey(),
            'id' => $order->reference,
            'customer' => $order->customer_name,
            'phone' => $order->contact_number,
            'email' => $order->email,
            'package' => $packageSummary,
            'items' => $items,
            'flavor' => $flavorSummary,
            'schedule' => $order->preferred_date->format('Y-m-d').'T'.substr($order->preferred_time, 0, 5),
            'fulfillment' => $fulfillment,
            'fulfillment_method' => $order->fulfillment,
            'delivery_location' => $order->delivery_location,
            'payment' => $order->paymentLabel(),
            'payment_method' => $order->payment_method,
            'total' => $order->order_total,
            'amount_paid' => $amountPaid,
            'discount_amount' => (int) $order->discount_amount,
            'remaining_balance' => max(0, $order->order_total - $amountPaid - (int) $order->discount_amount),
            'payment_history' => $includeHistory ? $order->paymentHistory() : [],
            'status' => $order->status,
            'created' => 'Added '.$order->submitted_at->diffForHumans(),
            'note' => $order->notes ?: 'No customer note.',
            'note_raw' => $order->notes,
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function ordersListQuery(array $filters): Builder
    {
        $now = CarbonImmutable::now('Asia/Manila')->startOfMinute();
        $slots = Order::query()->select('orders.*')->selectRaw(
            'CASE WHEN (DATE(preferred_date), TIME(preferred_time)) >= (?, ?) THEN 1 ELSE 0 END AS is_upcoming',
            [$now->toDateString(), $now->toTimeString()],
        );
        $query = Order::query()->fromSub($slots, 'orders')->with('paymentAudits');
        $search = trim((string) ($filters['q'] ?? ''));

        if ($search !== '') {
            $query->where(function (Builder $query) use ($search): void {
                $like = '%'.$search.'%';

                $query->where('reference', 'like', $like)
                    ->orWhere('customer_name', 'like', $like)
                    ->orWhere('contact_number', 'like', $like)
                    ->orWhere('email', 'like', $like);
            });
        }

        $status = $filters['status'] ?? 'all';
        if ($status === 'Completed with balance') {
            $query->where('status', 'Completed')->where('payment_status', Order::BALANCE_DUE);
        } elseif ($status !== 'all') {
            $query->where('status', $status);
        }

        $date = $filters['date'] ?? 'all';
        if ($date === 'today') {
            $query->whereDate('preferred_date', $now->toDateString());
        } elseif ($date === 'upcoming') {
            $query->where('is_upcoming', 1);
        } elseif ($date === 'next7') {
            [$start, $exclusiveEnd] = $this->nextSevenDaysRange($now);
            $query->where('preferred_date', '>=', $start)->where('preferred_date', '<', $exclusiveEnd);
        }

        return $query->orderByDesc('is_upcoming')
            ->orderByRaw('CASE WHEN is_upcoming = 0 THEN DATE(preferred_date) END DESC')
            ->orderByRaw('CASE WHEN is_upcoming = 0 THEN TIME(preferred_time) END DESC')
            ->orderByRaw('DATE(preferred_date) ASC, TIME(preferred_time) ASC')
            ->latest('submitted_at')
            ->orderByDesc('id');
    }

    /**
     * Today and the following seven calendar days, with an exclusive upper bound.
     *
     * @return array{string, string}
     */
    private function nextSevenDaysRange(CarbonImmutable $today): array
    {
        return [$today->toDateString(), $today->addDays(8)->toDateString()];
    }

    /**
     * @param  LengthAwarePaginator<int, Order>  $paginator
     * @return array<string, mixed>
     */
    private function paginatedOrdersPayload(LengthAwarePaginator $paginator): array
    {
        return [
            'orders' => collect($paginator->items())
                ->map(fn (Order $order): array => $this->dashboardPayload($order))
                ->values(),
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => max(1, $paginator->lastPage()),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function dashboardData(): array
    {
        $today = CarbonImmutable::now('Asia/Manila')->startOfDay();
        [$todayDate, $weekEndExclusive] = $this->nextSevenDaysRange($today);

        $collections = Order::query()
            ->select(['status', 'submitted_at', 'preferred_date'])
            ->selectRaw('order_total - discount_amount as net_order_total')
            ->selectRaw('CASE WHEN status = ? AND payment_status <> ? THEN order_total - discount_amount ELSE amount_paid END as amount_received', ['Completed', Order::BALANCE_DUE])
            ->selectRaw('CASE WHEN status = ? AND payment_status = ? THEN order_total - discount_amount - amount_paid ELSE 0 END as balance_due', ['Completed', Order::BALANCE_DUE]);

        $summary = DB::query()->fromSub($collections, 'collections')
            ->selectRaw('COUNT(*) as total_orders')
            ->selectRaw('COALESCE(SUM(amount_received), 0) as total_revenue')
            ->selectRaw('SUM(CASE WHEN balance_due > 0 THEN 1 ELSE 0 END) as completed_with_balance')
            ->selectRaw('COALESCE(SUM(balance_due), 0) as completed_balance_due')
            ->selectRaw(
                'COALESCE(AVG(CASE WHEN status = ? THEN net_order_total END), 0) as average_order',
                ['Completed'],
            )
            ->selectRaw(
                'SUM(CASE WHEN status = ? AND preferred_date >= ? AND preferred_date < ? THEN 1 ELSE 0 END) as upcoming_confirmed',
                ['Confirmed', $todayDate, $weekEndExclusive],
            )
            ->selectRaw(
                'SUM(CASE WHEN status = ? AND preferred_date < ? THEN 1 ELSE 0 END) as overdue_pending',
                ['Pending confirmation', $todayDate],
            )
            ->selectRaw(
                'SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as pending',
                ['Pending confirmation'],
            )
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as confirmed', ['Confirmed'])
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as completed', ['Completed'])
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as declined', ['Declined'])
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as cancelled', ['Cancelled'])
            ->first();

        $months = collect(range(5, 0))->map(
            fn (int $offset): CarbonImmutable => $today->startOfMonth()->subMonths($offset),
        );
        $monthlyQuery = DB::query()->fromSub($collections, 'collections')
            ->where('submitted_at', '>=', $months->first()->utc()->format('Y-m-d H:i:s'))
            ->where('submitted_at', '<', $today->startOfMonth()->addMonth()->utc()->format('Y-m-d H:i:s'))
            ->selectRaw('COUNT(*) as ignored_total');

        foreach ($months as $index => $month) {
            $from = $month->utc()->format('Y-m-d H:i:s');
            $until = $month->addMonth()->utc()->format('Y-m-d H:i:s');

            $monthlyQuery
                ->selectRaw(
                    "COALESCE(SUM(CASE WHEN submitted_at >= ? AND submitted_at < ? THEN amount_received ELSE 0 END), 0) as revenue_{$index}",
                    [$from, $until],
                )
                ->selectRaw(
                    "SUM(CASE WHEN amount_received > 0 AND submitted_at >= ? AND submitted_at < ? THEN 1 ELSE 0 END) as orders_{$index}",
                    [$from, $until],
                );
        }

        $monthlySummary = $monthlyQuery->first();
        $monthly = $months->map(fn (CarbonImmutable $month, int $index): array => [
            'label' => $month->format('M'),
            'revenue' => (int) $monthlySummary->{"revenue_{$index}"},
            'orders' => (int) $monthlySummary->{"orders_{$index}"},
        ]);
        $monthlyMax = max(1, (int) $monthly->max('revenue'));
        $monthly = $monthly->map(fn (array $month): array => [
            ...$month,
            'height' => max(4, (int) round(($month['revenue'] / $monthlyMax) * 100)),
        ]);

        $lowStockQuery = InventoryItem::query()
            ->whereColumn('quantity', '<=', 'low_stock_threshold');
        $lowStockCount = (clone $lowStockQuery)->count();
        $lowStockItems = $lowStockQuery
            ->orderBy('quantity')
            ->limit(5)
            ->get();

        $statusCounts = collect([
            'Pending confirmation' => (int) $summary->pending,
            'Confirmed' => (int) $summary->confirmed,
            'Completed' => (int) $summary->completed,
            'Declined' => (int) $summary->declined,
            'Cancelled' => (int) $summary->cancelled,
        ]);

        return [
            'pending' => (int) $summary->pending,
            'confirmed' => (int) $summary->confirmed,
            'completed' => (int) $summary->completed,
            'completed_with_balance' => (int) $summary->completed_with_balance,
            'completed_balance_due' => (int) $summary->completed_balance_due,
            'declined' => (int) $summary->declined,
            'cancelled' => (int) $summary->cancelled,
            'total_orders' => (int) $summary->total_orders,
            'total_revenue' => (int) $summary->total_revenue,
            'month_revenue' => (int) $monthly->last()['revenue'],
            'average_order' => (int) round((float) $summary->average_order),
            'upcoming_confirmed' => (int) $summary->upcoming_confirmed,
            'overdue_pending' => (int) $summary->overdue_pending,
            'low_stock_count' => $lowStockCount,
            'low_stock_items' => $lowStockItems,
            'status_counts' => $statusCounts,
            'monthly' => $monthly,
        ];
    }

    private function syncCustomer(Order $order): void
    {
        Customer::query()->updateOrCreate(
            [
                'name' => $order->customer_name,
                'contact_number' => $order->contact_number,
            ],
            [
                'email' => $order->email,
                'last_order_at' => $order->submitted_at,
            ],
        );
    }
}
