<?php

namespace Tests\Feature;

use App\Jobs\SendOrderEmail;
use App\Models\Customer;
use App\Models\InventoryItem;
use App\Models\Order;
use App\Services\OrderEmailService;
use Carbon\CarbonImmutable;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class AdminOrderPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withSession(['admin.authenticated' => true]);
    }

    public function test_admin_order_tracker_renders(): void
    {
        Order::factory()->create([
            'reference' => 'TB-20261017-LIVE',
            'customer_name' => 'Ana Santos',
        ]);

        $response = $this->get(route('admin.dashboard'));

        $response
            ->assertOk()
            ->assertViewIs('admin.orders')
            ->assertSee('Order command center')
            ->assertSee('Track every Bellyssimo order')
            ->assertSee('What needs your attention today')
            ->assertSee('dashboard-grid overview-insights', false)
            ->assertSee('Customers for future reference')
            ->assertSee('Track kitchen items and supplies')
            ->assertSee('Revenue and order performance')
            ->assertSee('New order')
            ->assertSee('Pending confirmation')
            ->assertSee('Confirmed')
            ->assertSee('Completed')
            ->assertSee('Cancelled')
            ->assertSeeInOrder(['aria-label="Order actions"', 'id="edit-order"', 'id="delete-order"'], false)
            ->assertDontSee('Change items, customer details, schedule, fulfillment, payment method, or notes.')
            ->assertDontSee('Permanently remove this booking from the dashboard and reports.')
            ->assertSee('Payment summary')
            ->assertSee('Record payment')
            ->assertSee('Edit payment')
            ->assertSee('Payment history')
            ->assertSee('id="order-payment-received"', false)
            ->assertSee('Rider hand-off')
            ->assertSee('Copy rider details')
            ->assertSee('riderPickupLocation: '.json_encode('Bellyssimo atbang OLT, Bañadero, Ozamiz City'), false)
            ->assertSee('pickupContact: "09762271228"', false)
            ->assertDontSee('data-inspector-tab', false)
            ->assertSee('Delete customer details?')
            ->assertSee('Live order feed')
            ->assertSee('TB-20261017-LIVE')
            ->assertSee('Ana Santos')
            ->assertSee(route('admin.schedule'), false)
            ->assertSee(asset('css/admin-orders.css'), false)
            ->assertSee(asset('js/admin-orders.js'), false);
    }

    public function test_orders_sidebar_lists_each_status_with_its_order_count(): void
    {
        Order::factory()->count(2)->create(['status' => 'Pending confirmation']);
        Order::factory()->create(['status' => 'Confirmed']);

        $response = $this->get(route('admin.dashboard'))->assertOk();

        $document = new DOMDocument;
        $document->loadHTML($response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($document);
        $filters = [];
        foreach ($xpath->query('//aside//*[@id="orders-nav-filters"]//button') as $button) {
            $filters[$button->getAttribute('data-order-filter')] = $xpath->evaluate('normalize-space(.)', $button);
        }

        $this->assertSame([
            'all' => 'All 3',
            'Pending confirmation' => 'Pending 2',
            'Confirmed' => 'Confirmed 1',
            'Completed' => 'Completed 0',
            'Declined' => 'Declined 0',
            'Cancelled' => 'Cancelled 0',
            'Completed with balance' => 'Completed with balance 0',
        ], $filters);
    }

    public function test_admin_can_delete_an_order_without_deleting_the_customer_record(): void
    {
        $customer = Customer::factory()->create([
            'name' => 'Ana Santos',
            'contact_number' => '+639171234567',
        ]);
        $order = Order::factory()->create([
            'reference' => 'TB-DELETE-ME',
            'customer_name' => $customer->name,
            'contact_number' => $customer->contact_number,
        ]);

        $this->deleteJson(route('admin.orders.destroy', $order))
            ->assertOk()
            ->assertJsonPath('message', 'Order TB-DELETE-ME was deleted.');

        $this->assertDatabaseMissing('orders', ['id' => $order->id]);
        $this->assertDatabaseHas('customers', ['id' => $customer->id]);
    }

    public function test_admin_can_delete_customer_details_without_deleting_order_history(): void
    {
        $customer = Customer::factory()->create([
            'name' => 'Ana Santos',
            'contact_number' => '+639171234567',
        ]);
        $order = Order::factory()->create([
            'customer_name' => $customer->name,
            'contact_number' => $customer->contact_number,
        ]);

        $this->deleteJson(route('admin.customers.destroy', $customer))
            ->assertOk()
            ->assertJsonPath('message', 'Customer details for Ana Santos were deleted.');

        $this->assertDatabaseMissing('customers', ['id' => $customer->id]);
        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'customer_name' => 'Ana Santos',
            'contact_number' => '+639171234567',
        ]);
    }

    #[TestWith([null, 'February 2027'])]
    #[TestWith(['2027-01', 'January 2027'])]
    public function test_roasting_schedule_uses_the_manila_date_at_month_start(?string $month, string $title): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-02-01 00:30', 'Asia/Manila'));

        $response = $this->get(route('admin.schedule', ['month' => $month]));

        $response->assertOk()->assertSee('Monday, February 1');
        $page = $this->schedulePageXPath($response->getContent());
        $this->assertSame($title, $page->evaluate('normalize-space(//*[@id="calendar-title"])'));
        $this->assertSame('2027-02-01', $page->evaluate('string(//article[contains(@class, "today")]//time/@datetime)'));
        $this->assertSame(route('admin.schedule', ['month' => '2027-02']), $page->evaluate('string(//a[span="today"]/@href)'));
    }

    #[TestWith([null])]
    #[TestWith(['all'])]
    #[TestWith(['cancelled'])]
    #[TestWith([['completed']])]
    public function test_roasting_schedule_displays_orders_in_the_selected_month(string|array|null $status): void
    {
        $scheduledOrder = Order::factory()->create([
            'customer_name' => 'October Celebration',
            'preferred_date' => now()->startOfMonth()->addDays(20)->toDateString(),
            'preferred_time' => '11:30',
            'quantity' => 2,
        ]);
        Order::factory()->create([
            'customer_name' => 'November Celebration',
            'preferred_date' => now()->addMonth()->startOfMonth()->toDateString(),
        ]);
        $declinedOrder = Order::factory()->create([
            'customer_name' => 'Declined Celebration',
            'preferred_date' => now()->startOfMonth()->addDays(21)->toDateString(),
            'status' => 'Declined',
        ]);
        $cancelledOrder = Order::factory()->create([
            'customer_name' => 'Cancelled Celebration',
            'preferred_date' => now()->startOfMonth()->addDays(22)->toDateString(),
            'status' => 'Cancelled',
        ]);

        $response = $this->get(route('admin.schedule', [
            'month' => now()->format('Y-m'),
            'status' => $status,
        ]));

        $response
            ->assertOk()
            ->assertViewIs('admin.schedule')
            ->assertSee('Roasting schedule')
            ->assertSee('Monthly production plan')
            ->assertSee('October Celebration')
            ->assertSee($scheduledOrder->reference)
            ->assertDontSee('November Celebration')
            ->assertDontSee($declinedOrder->reference)
            ->assertDontSee($cancelledOrder->reference)
            ->assertViewHas('scheduleStatus', 'all')
            ->assertViewHas('totalOrders', 1)
            ->assertSee(asset('css/admin-schedule.css'), false)
            ->assertSee(asset('js/admin-schedule.js'), false);
    }

    #[TestWith(['pending', 'Pending confirmation'])]
    #[TestWith(['confirmed', 'Confirmed'])]
    #[TestWith(['completed', 'Completed'])]
    public function test_schedule_status_filters_the_calendar_agenda_and_totals(string $filter, string $status): void
    {
        $selectedOrder = Order::factory()->create([
            'status' => $status,
            'preferred_date' => '2027-02-28',
            'quantity' => 2,
            'fulfillment' => 'Delivery',
        ]);
        $otherStatuses = array_diff(['Pending confirmation', 'Confirmed', 'Completed'], [$status]);
        foreach ($otherStatuses as $otherStatus) {
            Order::factory()->create(['status' => $otherStatus, 'preferred_date' => '2027-02-18']);
        }
        Order::factory()->create(['status' => $status, 'preferred_date' => '2027-03-01']);

        $response = $this->get(route('admin.schedule', ['month' => '2027-02', 'status' => $filter]));

        $response->assertOk()
            ->assertViewHas('scheduleStatus', $filter)
            ->assertViewHas('totalOrders', 1)
            ->assertViewHas('totalBellies', 2)
            ->assertViewHas('pickupCount', 0)
            ->assertViewHas('deliveryCount', 1)
            ->assertViewHas('pendingCount', 1);
        $this->assertSame([$selectedOrder->reference], $response->viewData('orders')->pluck('id')->all());
        $calendarOrders = $response->viewData('days')->flatMap(fn (array $day) => $day['orders']);
        $this->assertSame([$selectedOrder->reference], $calendarOrders->pluck('id')->all());
    }

    public function test_monthly_schedule_tiles_open_the_corresponding_orders_kitchen_pending_and_handoff_lists(): void
    {
        $regular = Order::factory()->make()->items[0];
        $spicy = array_replace($regular, ['flavor' => 'Spicy']);
        $confirmed = Order::factory()->state(['status' => 'Confirmed', 'preferred_date' => '2027-02-09']);
        $confirmed->create([
            'reference' => 'TB-PICKUP', 'fulfillment' => 'Pickup', 'preferred_time' => '14:15',
            'items' => [$regular, $spicy], 'quantity' => 2,
        ]);
        $confirmed->create(['reference' => 'TB-DELIVERY', 'fulfillment' => 'Delivery', 'preferred_time' => '11:00']);
        Order::factory()->create(['reference' => 'TB-PENDING', 'status' => 'Pending confirmation', 'preferred_date' => '2027-02-22']);
        Order::factory()->create(['reference' => 'TB-OTHER-MONTH', 'status' => 'Pending confirmation', 'preferred_date' => '2027-03-01']);

        $pageUrl = route('admin.schedule', ['month' => '2027-02', 'status' => 'confirmed']);
        $page = $this->schedulePageXPath($this->get($pageUrl)->assertOk()->getContent());
        $tiles = $page->query('//*[contains(concat(" ", normalize-space(@class), " "), " schedule-metrics ")]//a');
        $this->assertCount(4, $tiles);

        $targets = [
            ['Scheduled orders', 'orders', 'confirmed', ['TB-DELIVERY', 'TB-PICKUP']],
            ['Kitchen load', 'kitchen', 'confirmed', ['TB-DELIVERY', 'TB-PICKUP', 'TB-PICKUP']],
            ['Pending confirmation', 'orders', 'pending', ['TB-PENDING']],
            ['Hand-off plan', 'handoffs', 'confirmed', ['TB-PICKUP', 'TB-DELIVERY']],
        ];
        $agendas = [];
        foreach ($targets as $index => [$label, $view, $status, $references]) {
            $tile = $tiles->item($index);
            $this->assertStringContainsString($label, $tile->textContent);
            $href = $tile->getAttribute('href');
            $target = str_starts_with($href, '#') ? $pageUrl.$href : $href;
            $this->assertSame('schedule-agenda', parse_url($target, PHP_URL_FRAGMENT));
            parse_str(parse_url($target, PHP_URL_QUERY), $query);
            $this->assertSame('2027-02', $query['month']);
            $this->assertSame($status, $query['status']);
            $this->assertSame($view, $query['view'] ?? 'orders');

            $result = $this->get($target)->assertOk();
            $agenda = $this->schedulePageXPath($result->getContent());
            $links = $agenda->query('//*[@id="schedule-agenda"]//button/@data-order-id');
            $this->assertSame($references, array_map(fn ($node) => $node->value, iterator_to_array($links)), $label);
            $agendas[$label] = $agenda;
        }

        $kitchen = $agendas['Kitchen load'];
        $bellies = $kitchen->query('//*[@id="schedule-agenda"]//button[@data-order-id="TB-PICKUP"]');
        foreach (['Regular', 'Spicy'] as $index => $flavor) {
            $row = $bellies->item($index);
            $this->assertStringContainsString($regular['package']['name'], $row->textContent);
            $this->assertStringContainsString($flavor, $row->textContent);
            $this->assertStringContainsString('2:15 PM', $row->textContent);
            $this->assertStringStartsWith('2027-02-09', $kitchen->evaluate('string(.//time/@datetime)', $row));
        }

        $handoffs = $agendas['Hand-off plan'];
        foreach (['Pickups' => 'TB-PICKUP', 'Deliveries' => 'TB-DELIVERY'] as $heading => $reference) {
            $order = $handoffs->query('//*[@id="schedule-agenda"]//button[@data-order-id="'.$reference.'"]')->item(0);
            $this->assertSame($heading, $handoffs->evaluate('normalize-space(preceding::*[self::h3 or self::h4][1])', $order));
        }
    }

    #[TestWith(['unrecognized', 'orders'])]
    #[TestWith([['kitchen'], 'orders'])]
    #[TestWith(['kitchen', 'kitchen'])]
    #[TestWith(['handoffs', 'handoffs'])]
    public function test_empty_schedule_agendas_render_for_supported_and_unknown_views(string|array $requested, string $effective): void
    {
        $response = $this->get(route('admin.schedule', ['month' => '2027-02', 'view' => $requested]))
            ->assertOk()->assertViewHas('scheduleView', $effective);
        $page = $this->schedulePageXPath($response->getContent());
        $this->assertCount(0, $page->query('//*[@id="schedule-agenda"]//button[@data-order-id]'));
        $this->assertStringContainsStringIgnoringCase('no ', $page->evaluate('normalize-space(//*[@id="schedule-agenda"])'));
    }

    private function schedulePageXPath(string $html): DOMXPath
    {
        $document = new DOMDocument;
        $document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);

        return new DOMXPath($document);
    }

    public function test_admin_can_update_an_order_status(): void
    {
        $order = Order::factory()->create();

        $this->patchJson(route('admin.orders.status', $order), [
            'status' => 'Confirmed',
        ])->assertOk()
            ->assertJsonPath('order.status', 'Confirmed');

        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'status' => 'Confirmed',
        ]);
    }

    #[TestWith(['Completed', 'Confirmed'])]
    #[TestWith(['Cancelled', 'Pending confirmation'])]
    #[TestWith(['Declined', 'Completed'])]
    #[TestWith(['Pending confirmation', 'Cancelled'])]
    #[TestWith(['Confirmed', 'Declined'])]
    public function test_status_corrections_are_audited_without_changing_receipts_or_sending_emails(string $from, string $to): void
    {
        Bus::fake([SendOrderEmail::class]);
        $this->freezeSecond();
        $order = Order::factory()->create([
            'status' => $from, 'email' => 'customer@example.com', 'payment_method' => 'GCash',
            'amount_paid' => 500, 'discount_amount' => 200,
            'payment_status' => $from === 'Completed' ? Order::BALANCE_DUE : 'Deposit received',
            'completed_at' => $from === 'Completed' ? now()->subDay() : null,
        ]);

        $response = $this->patchJson(route('admin.orders.status', $order), [
            'correction' => true, 'expected_status' => $from, 'status' => $to,
        ]);

        $response->assertOk()->assertJsonPaths([
            'order.status' => $to, 'order.payment' => 'Deposit received', 'order.amount_paid' => 500,
            'order.discount_amount' => 200, 'order.remaining_balance' => 1300,
        ]);
        $this->assertDatabaseHas('orders', [
            'id' => $order->id, 'status' => $to, 'amount_paid' => 500, 'discount_amount' => 200,
            'payment_status' => $to === 'Completed' ? Order::BALANCE_DUE : 'Deposit received',
            'completed_at' => $to === 'Completed' ? now() : null,
        ]);
        $audit = $order->audits()->where('event', 'status_updated')->sole();
        $this->assertSame($from, $audit->before_values['status']);
        $this->assertSame($to, $audit->after_values['status']);
        Bus::assertNotDispatched(SendOrderEmail::class);
    }

    public function test_status_correction_preserves_a_legacy_settlement_even_if_only_the_deposit_was_stored(): void
    {
        $order = Order::factory()->create([
            'status' => 'Completed', 'payment_status' => 'Paid', 'amount_paid' => 500, 'discount_amount' => 200,
        ]);

        $response = $this->patchJson(route('admin.orders.status', $order), [
            'correction' => true, 'expected_status' => 'Completed', 'status' => 'Confirmed',
        ]);

        $response->assertOk()->assertJsonPaths([
            'order.payment' => 'Paid', 'order.amount_paid' => 1800, 'order.remaining_balance' => 0,
        ]);
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'status' => 'Confirmed', 'amount_paid' => 1800, 'discount_amount' => 200]);
    }

    #[TestWith([[], ['expected_status']])]
    #[TestWith([['expected_status' => 'Confirmed', 'correction' => 'yes'], ['correction']])]
    #[TestWith([['expected_status' => 'Confirmed', 'amount_paid' => 1000, 'balance_action' => 'discount'], ['amount_paid', 'balance_action']])]
    #[TestWith([['expected_status' => 'Confirmed', 'discount_amount' => 500, 'payment_status' => 'Paid'], ['discount_amount', 'payment_status']])]
    #[TestWith([['expected_status' => 'Confirmed', 'status' => 'Completed with balance'], ['status']])]
    public function test_invalid_status_corrections_return_422_and_leave_the_order_unchanged(array $fields, array $errors): void
    {
        Bus::fake([SendOrderEmail::class]);
        $order = Order::factory()->create(['status' => 'Confirmed', 'email' => 'customer@example.com']);

        $response = $this->patchJson(route('admin.orders.status', $order), [
            'correction' => true, 'status' => 'Completed', ...$fields,
        ]);

        $response->assertUnprocessable()->assertJsonValidationErrors($errors);
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'status' => 'Confirmed', 'amount_paid' => 0, 'completed_at' => null]);
        $this->assertDatabaseMissing('order_audits', ['order_id' => $order->id]);
        Bus::assertNotDispatched(SendOrderEmail::class);
    }

    public function test_stale_status_correction_returns_409_and_preserves_the_newer_status(): void
    {
        Bus::fake([SendOrderEmail::class]);
        $order = Order::factory()->create(['status' => 'Cancelled', 'email' => 'customer@example.com']);

        $response = $this->patchJson(route('admin.orders.status', $order), [
            'correction' => true, 'expected_status' => 'Completed', 'status' => 'Confirmed',
        ]);

        $response->assertConflict();
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'status' => 'Cancelled']);
        $this->assertDatabaseMissing('order_audits', ['order_id' => $order->id]);
        Bus::assertNotDispatched(SendOrderEmail::class);
    }

    public function test_admin_order_details_show_the_current_barkadahan_name_for_historical_bookings(): void
    {
        $items = Order::factory()->make()->items;
        $items[0]['package']['name'] = 'The Bellyssimo Barkadahan';
        $booking = Order::factory()->create(['items' => $items, 'preferred_date' => now()->subMonth()->toDateString()]);

        $this->getJson(route('admin.orders.data', ['q' => $booking->reference, 'date' => 'all']))
            ->assertOk()
            ->assertJsonPath('orders.0.package', 'Bellyssimo Barkadahan (3 kg)')
            ->assertJsonPath('orders.0.items.0.name', 'Bellyssimo Barkadahan')
            ->assertJsonPath('orders.0.items.0.line_total', 2000);
    }

    #[TestWith(['Completed', 'Unpaid', 0, 'Paid', 2000, 0])]
    #[TestWith(['Completed', 'Deposit received', 500, 'Paid', 2000, 0])]
    #[TestWith(['Confirmed', 'Deposit received', 500, 'Deposit received', 500, 1500])]
    #[TestWith(['Pending confirmation', 'Unpaid', 0, 'Unpaid', 0, 2000])]
    #[TestWith(['Cancelled', 'Deposit received', 500, 'Deposit received', 500, 1500])]
    #[TestWith(['Declined', 'Deposit received', 300, 'Deposit received', 300, 1700])]
    public function test_admin_payment_details_preserve_legacy_completed_receipts(
        string $status,
        string $storedPayment,
        int $storedAmount,
        string $payment,
        int $paid,
        int $balance,
    ): void {
        Order::factory()->create(['status' => $status, 'payment_status' => $storedPayment, 'amount_paid' => $storedAmount, 'order_total' => 2000]);

        $this->getJson(route('admin.orders.data', ['date' => 'all']))
            ->assertOk()
            ->assertJsonPath('orders.0.payment', $payment)
            ->assertJsonPath('orders.0.amount_paid', $paid)
            ->assertJsonPath('orders.0.remaining_balance', $balance);
    }

    #[TestWith(['admin.dashboard', 'inspector-content', ['order-schedule', 'order-items', 'order-total', 'order-status-actions', 'payment-form', 'customer-name', 'customer-phone']])]
    #[TestWith(['admin.schedule', 'schedule-dialog', ['schedule-start', 'schedule-items', 'order-status-actions', 'schedule-customer', 'schedule-phone', 'schedule-call']])]
    public function test_order_details_offer_status_actions_after_the_booking_summary_and_before_contact_details(string $route, string $containerId, array $expectedOrder): void
    {
        $response = $this->get(route($route))->assertOk();

        $document = new DOMDocument;
        $document->loadHTML($response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($document);
        $container = $document->getElementById($containerId);
        $this->assertNotNull($container);
        $this->assertSame(session()->token(), $xpath->evaluate('string(//meta[@name="csrf-token"]/@content)'));
        $response->assertSee(json_encode(route('admin.orders.status', ['order' => '__ORDER__'])), false);
        $actions = [];
        foreach ($xpath->query('.//button[@data-order-status]', $container) as $button) {
            $actions[$button->getAttribute('data-from-status')][$button->getAttribute('data-order-status')] = trim($button->textContent);
            $this->assertTrue($button->hasAttribute('hidden'));
        }

        $this->assertSame([
            'Pending confirmation' => ['Confirmed' => 'Accept order', 'Declined' => 'Decline order'],
            'Confirmed' => ['Completed' => 'Complete order', 'Cancelled' => 'Cancelled'],
        ], $actions);

        $inspectorOrder = [];
        foreach ($xpath->query('.//*[@id]', $container) as $element) {
            $id = $element->getAttribute('id');
            if (in_array($id, $expectedOrder, true)) {
                $inspectorOrder[] = $id;
            }
        }
        $this->assertSame($expectedOrder, $inspectorOrder);
    }

    public function test_outdated_status_action_returns_409_and_preserves_the_current_order(): void
    {
        Bus::fake([SendOrderEmail::class]);
        $order = Order::factory()->create(['status' => 'Cancelled', 'amount_paid' => 100, 'email' => 'customer@example.com']);

        $this->patchJson(route('admin.orders.status', $order), [
            'status' => 'Completed',
            'expected_status' => 'Confirmed',
            'amount_paid' => 1750,
        ])->assertConflict();

        $this->assertDatabaseHas('orders', ['id' => $order->id, 'status' => 'Cancelled', 'amount_paid' => 100, 'completed_at' => null]);
        $this->assertDatabaseMissing('order_audits', ['order_id' => $order->id]);
        Bus::assertNotDispatched(SendOrderEmail::class);
    }

    public function test_admin_can_edit_customer_order_details_without_changing_items_or_total(): void
    {
        $order = Order::factory()->create([
            'customer_name' => 'Old Customer',
            'contact_number' => '+639171111111',
            'email' => 'old@example.com',
            'preferred_date' => now()->addDay()->toDateString(),
            'preferred_time' => '10:00',
            'fulfillment' => 'Pickup',
            'delivery_location' => null,
            'payment_method' => 'Cash',
            'notes' => null,
            'order_total' => 2550,
        ]);
        $originalItems = $order->items;

        $this->patchJson(route('admin.orders.update', $order), [
            'customer' => 'Ana Santos',
            'phone' => '09181234567',
            'email' => 'ANA@EXAMPLE.COM',
            'schedule' => now()->addDays(3)->format('Y-m-d\T15:30'),
            'fulfillment' => 'Delivery',
            'delivery_location' => 'Carmen Annex, Ozamiz City',
            'payment_method' => 'GCash',
            'note' => 'Call before delivery.',
        ])->assertOk()
            ->assertJsonPath('message', 'Order details updated.')
            ->assertJsonPath('order.customer', 'Ana Santos')
            ->assertJsonPath('order.phone', '+639181234567')
            ->assertJsonPath('order.email', 'ana@example.com')
            ->assertJsonPath('order.fulfillment_method', 'Delivery')
            ->assertJsonPath('order.delivery_location', 'Carmen Annex, Ozamiz City')
            ->assertJsonPath('order.payment_method', 'GCash')
            ->assertJsonPath('order.total', 2550);

        $order->refresh();
        $this->assertSame($originalItems, $order->items);
        $this->assertSame(2550, $order->order_total);
        $this->assertDatabaseHas('customers', [
            'name' => 'Ana Santos',
            'contact_number' => '+639181234567',
            'email' => 'ana@example.com',
        ]);
    }

    public function test_editing_an_order_requires_a_delivery_location_for_delivery(): void
    {
        $order = Order::factory()->create();

        $this->patchJson(route('admin.orders.update', $order), [
            'customer' => 'Ana Santos',
            'phone' => '09181234567',
            'email' => null,
            'schedule' => now()->addDay()->format('Y-m-d\TH:i'),
            'fulfillment' => 'Delivery',
            'delivery_location' => '',
            'payment_method' => 'Cash',
            'note' => null,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('delivery_location');
    }

    public function test_admin_can_replace_order_items_using_post_method_override(): void
    {
        $order = Order::factory()->create([
            'amount_paid' => 500,
            'payment_status' => 'Deposit received',
            'status' => 'Confirmed',
        ]);

        $this->post(route('admin.orders.update', $order), $this->itemEditData([
            ['package' => 'salo-salo', 'flavor' => 'Spicy'],
            ['package' => 'handaan', 'flavor' => 'Regular'],
        ]) + ['_method' => 'PATCH'], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('order.total', 5550)
            ->assertJsonPath('order.amount_paid', 500)
            ->assertJsonPath('order.remaining_balance', 5050)
            ->assertJsonPath('order.status', 'Confirmed')
            ->assertJsonPath('order.items.0.package_key', 'salo-salo')
            ->assertJsonPath('order.items.0.flavor', 'Spicy')
            ->assertJsonPath('order.items.1.package_key', 'handaan');

        $this->assertDatabaseHas('orders', [
            'id' => $order->id, 'quantity' => 2, 'package_subtotal' => 5500,
            'spicy_subtotal' => 50, 'order_total' => 5550, 'amount_paid' => 500,
        ]);
        $audit = $order->audits()->where('event', 'details_updated')->sole();
        $this->assertSame(2000, $audit->before_values['order_total']);
        $this->assertSame(5550, $audit->after_values['order_total']);
    }

    public function test_removing_items_recalculates_quantity_and_marks_an_exact_payment_paid(): void
    {
        $order = Order::factory()->create([
            'items' => array_fill(0, 2, Order::factory()->make()->items[0]),
            'quantity' => 2, 'package_subtotal' => 4000, 'order_total' => 4000,
            'amount_paid' => 2000, 'payment_status' => 'Deposit received',
        ]);

        $this->patchJson(route('admin.orders.update', $order), $this->itemEditData([
            ['package' => 'barkadahan', 'flavor' => 'Regular'],
        ]))->assertOk()->assertJsonPath('order.payment', 'Paid')
            ->assertJsonPath('order.remaining_balance', 0);
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'quantity' => 1, 'order_total' => 2000, 'amount_paid' => 2000]);
    }

    public function test_increasing_a_paid_order_total_preserves_the_payment_and_updates_the_balance(): void
    {
        $order = Order::factory()->create(['amount_paid' => 2000, 'payment_status' => 'Paid']);

        $this->patchJson(route('admin.orders.update', $order), $this->itemEditData([
            ['package' => 'handaan', 'flavor' => 'Spicy'],
        ]))->assertOk()->assertJsonPath('order.payment', 'Deposit received')
            ->assertJsonPath('order.remaining_balance', 1000);
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'order_total' => 3000, 'amount_paid' => 2000]);
    }

    public function test_item_edits_cannot_reduce_the_total_below_the_recorded_payment(): void
    {
        $order = Order::factory()->create(['order_total' => 3000, 'amount_paid' => 2500]);
        $original = $order->fresh()->getAttributes();
        $this->patchJson(route('admin.orders.update', $order), $this->itemEditData([
            ['package' => 'barkadahan', 'flavor' => 'Spicy'],
        ]))->assertUnprocessable()->assertJsonValidationErrors('items');
        $this->assertSame($original, $order->fresh()->getAttributes());
    }

    public function test_completed_orders_cannot_change_total_until_reopened(): void
    {
        $order = Order::factory()->create(['status' => 'Completed', 'payment_status' => 'Paid', 'amount_paid' => 2000]);

        $this->patchJson(route('admin.orders.update', $order), $this->itemEditData([
            ['package' => 'handaan', 'flavor' => 'Regular'],
        ]))->assertUnprocessable()->assertJsonValidationErrors('items');
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'order_total' => 2000, 'amount_paid' => 2000, 'status' => 'Completed']);
    }

    public function test_unchanged_item_selection_preserves_an_existing_custom_price(): void
    {
        $order = Order::factory()->create(['package_subtotal' => 1900, 'order_total' => 1900]);
        $originalItems = $order->items;

        $this->patchJson(route('admin.orders.update', $order), $this->itemEditData([
            ['package' => 'barkadahan', 'flavor' => 'Regular'],
        ]))->assertOk()->assertJsonPath('order.total', 1900);
        $this->assertSame($originalItems, $order->fresh()->items);
    }

    public function test_invalid_item_selections_leave_the_order_unchanged(): void
    {
        $order = Order::factory()->create();
        $original = $order->fresh()->getAttributes();
        $cases = [
            [],
            [['package' => 'fake', 'flavor' => 'Regular']],
            [['package' => 'barkadahan', 'flavor' => 'fake']],
            [['package' => 'barkadahan']],
            [['package' => 'barkadahan', 'flavor' => 'Regular', 'price' => 1]],
            array_fill(0, 21, ['package' => 'barkadahan', 'flavor' => 'Regular']),
        ];
        foreach ($cases as $items) {
            $this->patchJson(route('admin.orders.update', $order), $this->itemEditData($items))
                ->assertUnprocessable();
            $this->assertSame($original, $order->fresh()->getAttributes());
        }
    }

    /** @param array<int, array<string, mixed>> $items
     * @return array<string, mixed>
     */
    private function itemEditData(array $items): array
    {
        return [
            'customer' => 'Local Test Customer', 'phone' => '9171234567',
            'schedule' => '2026-11-01T12:00', 'fulfillment' => 'Pickup',
            'payment_method' => 'Cash', 'items' => $items,
        ];
    }

    public function test_status_change_queues_a_customer_email_when_an_address_is_available(): void
    {
        Queue::fake();
        $order = Order::factory()->create([
            'email' => 'ana@example.com',
            'status' => 'Pending confirmation',
        ]);

        $this->patchJson(route('admin.orders.status', $order), [
            'status' => 'Confirmed',
        ])->assertOk();

        Queue::assertPushed(SendOrderEmail::class, 1);
        Queue::assertPushed(SendOrderEmail::class, function (SendOrderEmail $job) use ($order): bool {
            return $job->orderId === $order->getKey()
                && $job->kind === OrderEmailService::CONFIRMED
                && $job->status === 'Confirmed'
                && str_starts_with($job->idempotencyKey, 'order-status-'.$order->reference.'-');
        });
    }

    public function test_admin_can_decline_an_order_and_queue_a_customer_email(): void
    {
        Queue::fake();
        $order = Order::factory()->create([
            'email' => 'ana@example.com',
            'status' => 'Pending confirmation',
        ]);

        $this->patchJson(route('admin.orders.status', $order), [
            'status' => 'Declined',
        ])->assertOk()
            ->assertJsonPath('order.status', 'Declined');

        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'status' => 'Declined',
        ]);
        Queue::assertPushed(SendOrderEmail::class, function (SendOrderEmail $job) use ($order): bool {
            return $job->orderId === $order->getKey()
                && $job->kind === OrderEmailService::DECLINED
                && $job->status === 'Declined';
        });
    }

    public function test_confirming_a_gcash_order_queues_confirmation_and_payment_emails(): void
    {
        Queue::fake();
        $order = Order::factory()->create([
            'email' => 'ana@example.com',
            'status' => 'Pending confirmation',
            'payment_method' => 'GCash',
        ]);

        $this->patchJson(route('admin.orders.status', $order), [
            'status' => 'Confirmed',
        ])->assertOk();

        Queue::assertPushed(SendOrderEmail::class, 2);
        Queue::assertPushed(SendOrderEmail::class, fn (SendOrderEmail $job): bool => $job->kind === OrderEmailService::CONFIRMED);
        Queue::assertPushed(SendOrderEmail::class, fn (SendOrderEmail $job): bool => $job->kind === OrderEmailService::GCASH_PAYMENT);
    }

    public function test_other_status_changes_do_not_queue_a_customer_email(): void
    {
        Queue::fake();
        $order = Order::factory()->create([
            'email' => 'ana@example.com',
            'status' => 'Confirmed',
        ]);

        $this->patchJson(route('admin.orders.status', $order), [
            'status' => 'Cancelled',
        ])->assertOk();

        Queue::assertNotPushed(SendOrderEmail::class);
    }

    public function test_completing_an_order_queues_one_thank_you_email_and_repeated_saves_do_not_resend(): void
    {
        Bus::fake([SendOrderEmail::class]);
        $order = Order::factory()->create([
            'status' => 'Confirmed',
            'email' => 'customer@example.com',
        ]);

        $this->patchJson(route('admin.orders.payment', $order), ['amount_paid' => 500])->assertOk();
        $this->patchJson(route('admin.orders.payment', $order), ['amount_paid' => 500])->assertOk();
        $this->getJson(route('admin.dashboard.summary'))->assertOk()
            ->assertJsonPath('dashboard.total_revenue', 500)
            ->assertJsonPath('dashboard.month_revenue', 500);

        $this->patchJson(route('admin.orders.status', $order), ['status' => 'Completed'])
            ->assertOk()->assertJsonPath('order.status', 'Completed')->assertJsonPath('order.payment', 'Deposit received');
        $this->patchJson(route('admin.orders.status', $order), ['status' => 'Completed'])->assertOk();

        $this->getJson(route('admin.dashboard.summary'))->assertOk()
            ->assertJsonPath('dashboard.total_revenue', 500)
            ->assertJsonPath('dashboard.month_revenue', 500)
            ->assertJsonPath('dashboard.monthly.5.orders', 1);

        Bus::assertDispatched(SendOrderEmail::class, 1);
        Bus::assertDispatched(SendOrderEmail::class, fn (SendOrderEmail $job): bool => $job->orderId === $order->id
            && $job->kind === OrderEmailService::COMPLETED
            && $job->status === 'Completed'
            && str_starts_with($job->idempotencyKey, 'order-status-'.$order->reference.'-completed-'));
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'status' => 'Completed', 'amount_paid' => 500]);
    }

    public function test_completing_an_order_without_email_does_not_queue_a_thank_you(): void
    {
        Queue::fake();
        $order = Order::factory()->create(['status' => 'Confirmed', 'email' => null]);

        $this->patchJson(route('admin.orders.status', $order), ['status' => 'Completed'])
            ->assertOk()->assertJsonPath('order.status', 'Completed');

        Queue::assertNothingPushed();
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'status' => 'Completed']);
    }

    public function test_unchanged_status_does_not_queue_a_customer_email(): void
    {
        Queue::fake();
        $order = Order::factory()->create([
            'email' => 'ana@example.com',
            'status' => 'Confirmed',
        ]);

        $this->patchJson(route('admin.orders.status', $order), [
            'status' => 'Confirmed',
        ])->assertOk();

        Queue::assertNotPushed(SendOrderEmail::class);
    }

    public function test_completing_without_a_receipt_keeps_the_entire_balance_due(): void
    {
        $order = Order::factory()->create([
            'status' => 'Confirmed',
            'payment_status' => 'Unpaid',
        ]);

        $this->patchJson(route('admin.orders.status', $order), [
            'status' => 'Completed',
        ])->assertOk()
            ->assertJsonPath('order.status', 'Completed')
            ->assertJsonPath('order.payment', 'Unpaid')
            ->assertJsonPath('order.remaining_balance', 2000);

        $order->refresh();

        $this->assertSame('Completed', $order->status);
        $this->assertSame(0, $order->amount_paid);
        $this->assertNotNull($order->completed_at);
    }

    #[TestWith([500, 1800, 200, []])]
    #[TestWith([0, 0, 2000, ['balance_action' => 'discount']])]
    public function test_completing_an_order_records_the_final_receipt_and_settles_the_discount(
        int $deposit,
        int $received,
        int $discount,
        array $settlement,
    ): void {
        Bus::fake([SendOrderEmail::class]);
        $order = Order::factory()->create([
            'status' => 'Confirmed',
            'email' => 'customer@example.com',
            'payment_status' => $deposit > 0 ? 'Deposit received' : 'Unpaid',
            'amount_paid' => $deposit,
        ]);

        $this->patchJson(route('admin.orders.status', $order), [
            'status' => 'Completed',
            'expected_status' => 'Confirmed',
            'expected_amount_paid' => $deposit,
            'amount_paid' => $received,
            ...$settlement,
        ])->assertOk()->assertJsonPaths([
            'order.status' => 'Completed', 'order.payment' => 'Paid', 'order.total' => 2000,
            'order.amount_paid' => $received, 'order.discount_amount' => $discount, 'order.remaining_balance' => 0,
        ]);

        $this->patchJson(route('admin.orders.status', $order), ['status' => 'Completed'])
            ->assertOk()->assertJsonPath('order.amount_paid', $received);
        $this->patchJson(route('admin.orders.status', $order), ['status' => 'Completed', 'amount_paid' => 2000])
            ->assertConflict();
        $this->assertDatabaseHas('orders', [
            'id' => $order->id, 'amount_paid' => $received, 'order_total' => 2000, 'discount_amount' => $discount,
        ]);
        $this->getJson(route('admin.dashboard.summary'))->assertOk()->assertJsonPaths([
            'dashboard.total_revenue' => $received, 'dashboard.month_revenue' => $received,
            'dashboard.average_order' => $received, 'dashboard.completed' => 1,
        ]);
        Bus::assertDispatched(SendOrderEmail::class, 1);
    }

    public function test_admin_can_correct_a_completed_receipt_and_remove_its_discount(): void
    {
        Bus::fake([SendOrderEmail::class]);
        $completedAt = now()->subDay()->startOfMinute();
        $order = Order::factory()->create([
            'status' => 'Completed', 'payment_status' => 'Paid', 'amount_paid' => 2000,
            'completed_at' => $completedAt, 'email' => 'customer@example.com',
        ]);

        $this->patchJson(route('admin.orders.payment', $order), [
            'expected_status' => 'Completed', 'expected_amount_paid' => 2000, 'amount_paid' => 1700,
        ])->assertOk()->assertJsonPaths([
            'order.total' => 2000, 'order.amount_paid' => 1700, 'order.discount_amount' => 300,
            'order.payment' => 'Paid', 'order.remaining_balance' => 0,
        ]);
        $audit = $order->audits()->where('event', 'payment_updated')->sole();
        $this->assertSame(2000, $audit->before_values['amount_paid']);
        $this->assertSame(1700, $audit->after_values['amount_paid']);
        $this->assertSame(300, $audit->after_values['discount_amount']);

        $this->patchJson(route('admin.orders.payment', $order), [
            'expected_status' => 'Completed', 'expected_amount_paid' => 1700, 'amount_paid' => 2000,
        ])->assertOk()->assertJsonPaths(['order.amount_paid' => 2000, 'order.discount_amount' => 0]);
        $this->assertDatabaseHas('orders', [
            'id' => $order->id, 'status' => 'Completed', 'payment_status' => 'Paid', 'amount_paid' => 2000,
            'order_total' => 2000, 'discount_amount' => 0, 'completed_at' => $completedAt,
        ]);
        Bus::assertNotDispatched(SendOrderEmail::class);
    }

    #[TestWith([0, 'Unpaid', 2000])]
    #[TestWith([500, 'Deposit received', 1500])]
    public function test_completing_with_a_balance_preserves_collections_and_lists_the_order_for_follow_up(
        int $received,
        string $paymentStatus,
        int $balance,
    ): void {
        $customer = Customer::factory()->create();
        $order = Order::factory()->create([
            'status' => 'Confirmed', 'amount_paid' => $received, 'payment_status' => $paymentStatus,
            'customer_name' => $customer->name, 'contact_number' => $customer->contact_number,
            'preferred_date' => now()->subDay()->toDateString(),
        ]);
        Order::factory()->create(['status' => 'Confirmed']);
        Order::factory()->create(['status' => 'Completed', 'amount_paid' => 1800, 'discount_amount' => 200, 'payment_status' => 'Paid']);

        $this->patchJson(route('admin.orders.status', $order), [
            'status' => 'Completed', 'balance_action' => 'keep_due', 'amount_paid' => $received,
            'expected_status' => 'Confirmed', 'expected_amount_paid' => $received,
        ])->assertOk()->assertJsonPaths([
            'order.status' => 'Completed', 'order.payment' => $paymentStatus, 'order.amount_paid' => $received,
            'order.remaining_balance' => $balance, 'order.discount_amount' => 0,
        ]);

        $this->patchJson(route('admin.orders.status', $order), ['status' => 'Completed'])
            ->assertOk()->assertJsonPath('order.remaining_balance', $balance);
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'status' => 'Completed', 'amount_paid' => $received, 'discount_amount' => 0]);
        $this->assertNotNull($order->fresh()->completed_at);
        $this->getJson(route('admin.dashboard.summary'))->assertOk()->assertJsonPaths([
            'dashboard.completed_with_balance' => 1, 'dashboard.completed_balance_due' => $balance,
            'dashboard.completed' => 2, 'dashboard.average_order' => 1900, 'dashboard.total_revenue' => 1800 + $received,
        ]);
        $this->getJson(route('admin.customers.data'))->assertOk()->assertJsonPaths([
            'customers.0.completed_orders' => 1, 'customers.0.lifetime_value' => $received,
        ]);
        $filter = ['status' => 'Completed with balance', 'date' => 'all'];
        $this->getJson(route('admin.orders.data', $filter))->assertOk()->assertJsonCount(1, 'orders')
            ->assertJsonPaths(['orders.0.id' => $order->reference, 'orders.0.remaining_balance' => $balance]);
        $export = $this->get(route('admin.orders.export', $filter))->assertOk();
        $lines = explode("\n", trim($export->streamedContent()));
        $this->assertCount(2, $lines);
        [$header, $values] = array_map(fn (string $line): array => str_getcsv($line, ',', '"', ''), $lines);
        $row = array_combine($header, $values);
        $this->assertSame($order->reference, $row['Order ID']);
        $this->assertSame((string) $balance, $row['Remaining Balance']);
        $this->assertSame($paymentStatus, $row['Payment Status']);
    }

    public function test_an_owner_can_correct_a_previous_completion_and_collect_the_balance_later(): void
    {
        Bus::fake([SendOrderEmail::class]);
        $completedAt = now()->subWeek()->startOfMinute();
        $order = Order::factory()->create([
            'status' => 'Completed', 'payment_status' => 'Paid', 'amount_paid' => 2000,
            'completed_at' => $completedAt, 'email' => 'customer@example.com',
        ]);

        $this->patchJson(route('admin.orders.payment', $order), [
            'expected_status' => 'Completed', 'expected_amount_paid' => 2000,
            'balance_action' => 'keep_due', 'amount_paid' => 0,
        ])->assertOk()->assertJsonPaths([
            'order.payment' => 'Unpaid', 'order.discount_amount' => 0, 'order.remaining_balance' => 2000,
        ]);
        $this->patchJson(route('admin.orders.payment', $order), ['amount_paid' => 500])
            ->assertOk()->assertJsonPaths(['order.payment' => 'Deposit received', 'order.remaining_balance' => 1500]);
        $this->patchJson(route('admin.orders.payment', $order), ['expected_amount_paid' => 0, 'amount_paid' => 2000])
            ->assertConflict();
        $this->patchJson(route('admin.orders.payment', $order), ['expected_amount_paid' => 500, 'amount_paid' => 2000])
            ->assertOk()->assertJsonPaths(['order.status' => 'Completed', 'order.payment' => 'Paid', 'order.remaining_balance' => 0]);

        $this->assertDatabaseHas('orders', [
            'id' => $order->id, 'amount_paid' => 2000, 'discount_amount' => 0, 'completed_at' => $completedAt,
        ]);
        $this->assertSame(3, $order->audits()->where('event', 'payment_updated')->count());
        $this->getJson(route('admin.dashboard.summary'))->assertOk()->assertJsonPaths([
            'dashboard.completed_with_balance' => 0, 'dashboard.completed_balance_due' => 0, 'dashboard.total_revenue' => 2000,
        ]);
        $this->getJson(route('admin.orders.data', ['status' => 'Completed with balance']))->assertOk()->assertJsonCount(0, 'orders');
        Bus::assertNotDispatched(SendOrderEmail::class);
    }

    #[TestWith(['admin.orders.status', 'Confirmed', 2001])]
    #[TestWith(['admin.orders.status', 'Confirmed', -1])]
    #[TestWith(['admin.orders.payment', 'Completed', 2001])]
    public function test_invalid_final_receipts_return_422_without_changing_the_order(
        string $route,
        string $status,
        int $received,
    ): void {
        $order = Order::factory()->create([
            'status' => $status, 'payment_status' => 'Paid', 'amount_paid' => 2000,
        ]);
        $payload = ['amount_paid' => $received];
        if ($route === 'admin.orders.status') {
            $payload['status'] = 'Completed';
        }

        $this->patchJson(route($route, $order), $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('amount_paid');

        $this->assertDatabaseHas('orders', ['id' => $order->id, 'status' => $status, 'amount_paid' => 2000]);
        $this->assertDatabaseMissing('order_audits', ['order_id' => $order->id]);
    }

    #[TestWith(['admin.orders.status', 'Confirmed', ['status' => 'Completed', 'expected_amount_paid' => 0]])]
    #[TestWith(['admin.orders.status', 'Confirmed', ['status' => 'Completed', 'expected_order_total' => 2400]])]
    #[TestWith(['admin.orders.payment', 'Completed', ['expected_status' => 'Confirmed']])]
    #[TestWith(['admin.orders.payment', 'Completed', ['expected_amount_paid' => 2000]])]
    #[TestWith(['admin.orders.payment', 'Completed', ['expected_order_total' => 2400]])]
    #[TestWith(['admin.orders.payment', 'Completed', ['expected_discount_amount' => 0]])]
    public function test_stale_payment_information_returns_409_and_preserves_the_current_receipt(
        string $route,
        string $status,
        array $changes,
    ): void {
        $completed = $status === 'Completed';
        $order = Order::factory()->create([
            'status' => $status, 'amount_paid' => 1500,
            'discount_amount' => $completed ? 500 : 0, 'payment_status' => $completed ? 'Paid' : 'Deposit received',
        ]);

        $this->patchJson(route($route, $order), ['amount_paid' => 1800, ...$changes])->assertConflict();

        $this->assertDatabaseHas('orders', [
            'id' => $order->id, 'status' => $status, 'amount_paid' => 1500, 'discount_amount' => $completed ? 500 : 0,
        ]);
        $this->assertDatabaseMissing('order_audits', ['order_id' => $order->id]);
    }

    public function test_reopening_a_discounted_order_preserves_the_receipt_and_discount(): void
    {
        $order = Order::factory()->create([
            'status' => 'Completed', 'payment_status' => 'Paid', 'amount_paid' => 1800, 'discount_amount' => 200,
            'completed_at' => now(),
        ]);

        $this->patchJson(route('admin.orders.status', $order), ['status' => 'Confirmed'])
            ->assertOk()->assertJsonPaths([
                'order.status' => 'Confirmed', 'order.payment' => 'Paid', 'order.amount_paid' => 1800,
                'order.discount_amount' => 200, 'order.remaining_balance' => 0,
            ]);
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'status' => 'Confirmed', 'amount_paid' => 1800, 'discount_amount' => 200]);
    }

    public function test_admin_can_record_a_down_payment_and_see_the_remaining_balance(): void
    {
        $order = Order::factory()->create([
            'order_total' => 2000,
            'amount_paid' => 0,
            'payment_status' => 'Unpaid',
        ]);

        $this->patchJson(route('admin.orders.payment', $order), [
            'amount_paid' => 750,
        ])->assertOk()
            ->assertJsonPath('message', 'Payment amount saved.')
            ->assertJsonPath('order.amount_paid', 750)
            ->assertJsonPath('order.remaining_balance', 1250)
            ->assertJsonPath('order.payment', 'Deposit received');

        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'amount_paid' => 750,
            'payment_status' => 'Deposit received',
        ]);
    }

    public function test_down_payment_cannot_exceed_the_order_total(): void
    {
        $order = Order::factory()->create([
            'order_total' => 2000,
            'amount_paid' => 0,
        ]);

        $this->patchJson(route('admin.orders.payment', $order), [
            'amount_paid' => 2001,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('amount_paid');

        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'amount_paid' => 0,
        ]);
    }

    #[TestWith(['Cancelled', 'Deposit received', 500])]
    #[TestWith(['Declined', 'Deposit received', 300])]
    public function test_cancelled_and_declined_order_payments_cannot_be_changed(string $status, string $paymentStatus, int $paid): void
    {
        $order = Order::factory()->create([
            'status' => $status,
            'payment_status' => $paymentStatus,
            'order_total' => 2000,
            'amount_paid' => $paid,
        ]);

        $this->patchJson(route('admin.orders.payment', $order), [
            'amount_paid' => 750,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('amount_paid');

        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'amount_paid' => $paid,
            'payment_status' => $paymentStatus,
        ]);
    }

    public function test_legacy_progress_statuses_are_rejected(): void
    {
        $order = Order::factory()->create();

        $this->patchJson(route('admin.orders.status', $order), [
            'status' => 'In preparation',
        ])->assertUnprocessable();
    }

    public function test_admin_can_add_a_manual_order(): void
    {
        Queue::fake([SendOrderEmail::class]);
        $this->travelTo(CarbonImmutable::parse('2027-02-01 00:30', 'Asia/Manila'));

        $response = $this->postJson(route('admin.orders.store'), [
            'customer' => 'Mario Cruz',
            'phone' => '09171234567',
            'email' => 'Mario@Example.com',
            'schedule' => '2027-02-02T11:00',
            'package' => 'salo-salo',
            'flavor' => 'Spicy',
            'fulfillment' => 'Delivery',
            'delivery_location' => 'Carmen Annex, Ozamiz City',
            'payment' => 'Deposit received',
            'payment_method' => 'GCash',
            'note' => 'Call before delivery.',
        ]);

        $response
            ->assertCreated()
            ->assertJsonPath('order.customer', 'Mario Cruz')
            ->assertJsonPath('order.schedule', '2027-02-02T11:00')
            ->assertJsonPath('order.total', 2600)
            ->assertJsonPath('order.payment_method', 'GCash')
            ->assertJsonPath('order.status', 'Pending confirmation');
        $this->assertStringStartsWith('TB-20270201-', $response->json('order.id'));

        $this->assertDatabaseHas('orders', [
            'customer_name' => 'Mario Cruz',
            'order_total' => 2600,
            'submitted_at' => '2027-01-31 16:30:00',
            'delivery_location' => 'Carmen Annex, Ozamiz City',
            'payment_method' => 'GCash',
            'contact_number' => '+639171234567',
            'email' => 'mario@example.com',
        ]);
        $this->assertDatabaseHas('customers', [
            'name' => 'Mario Cruz',
            'contact_number' => '+639171234567',
            'email' => 'mario@example.com',
        ]);
        $order = Order::query()->where('email', 'mario@example.com')->sole();
        Queue::assertPushed(SendOrderEmail::class, fn (SendOrderEmail $job): bool => $job->orderId === $order->getKey()
            && $job->kind === OrderEmailService::CONFIRMATION);
        Queue::assertPushed(SendOrderEmail::class, fn (SendOrderEmail $job): bool => $job->orderId === $order->getKey()
            && $job->kind === OrderEmailService::OWNER_NOTIFICATION
            && $job->idempotencyKey === 'new-order-notification-'.$order->reference);
        Queue::assertPushed(SendOrderEmail::class, 2);
    }

    public function test_manual_order_without_customer_email_still_queues_an_owner_alert(): void
    {
        Queue::fake([SendOrderEmail::class]);
        $this->freezeTime();

        $this->postJson(route('admin.orders.store'), [
            'customer' => 'Maria Santos',
            'phone' => '09181234567',
            'schedule' => now()->addDay()->format('Y-m-d\TH:i'),
            'package' => 'barkadahan',
            'flavor' => 'Regular',
            'fulfillment' => 'Pickup',
            'payment' => 'Unpaid',
            'payment_method' => 'Cash',
        ])
            ->assertCreated()
            ->assertJsonPath('order.customer', 'Maria Santos');

        $this->assertDatabaseHas('orders', [
            'customer_name' => 'Maria Santos',
            'contact_number' => '+639181234567',
            'email' => null,
        ]);
        $order = Order::query()->where('customer_name', 'Maria Santos')->sole();
        Queue::assertPushed(SendOrderEmail::class, fn (SendOrderEmail $job): bool => $job->orderId === $order->getKey()
            && $job->kind === OrderEmailService::OWNER_NOTIFICATION
            && $job->idempotencyKey === 'new-order-notification-'.$order->reference);
        Queue::assertPushed(SendOrderEmail::class, 1);
    }

    public function test_customers_with_the_same_contact_number_are_recorded_separately_by_name(): void
    {
        $baseOrder = [
            'phone' => '09181234567',
            'schedule' => now()->addDay()->format('Y-m-d\TH:i'),
            'package' => 'barkadahan',
            'flavor' => 'Regular',
            'fulfillment' => 'Pickup',
            'payment' => 'Unpaid',
            'payment_method' => 'Cash',
        ];

        $this->postJson(route('admin.orders.store'), [
            ...$baseOrder,
            'customer' => 'Juan Dela Cruz',
        ])->assertCreated();

        $this->postJson(route('admin.orders.store'), [
            ...$baseOrder,
            'customer' => 'Maria Santos',
        ])->assertCreated();

        $this->assertDatabaseCount('customers', 2);
        $this->assertDatabaseHas('customers', [
            'name' => 'Juan Dela Cruz',
            'contact_number' => '+639181234567',
        ]);
        $this->assertDatabaseHas('customers', [
            'name' => 'Maria Santos',
            'contact_number' => '+639181234567',
        ]);

        $this->get(route('admin.dashboard').'#customers')
            ->assertOk()
            ->assertSee('Juan Dela Cruz')
            ->assertSee('Maria Santos');
    }

    public function test_customer_booking_appears_in_admin_dashboard(): void
    {
        $this->post(route('order.confirm'), [
            'items' => [
                ['package' => 'barkadahan', 'flavor' => 'Spicy'],
                ['package' => 'handaan', 'flavor' => 'Regular'],
            ],
            'fulfillment' => 'Pickup',
            'delivery_location' => '',
            'payment_method' => 'Cash',
            'first_name' => 'Customer',
            'last_name' => 'Booking Test',
            'contact_number' => '9171234567',
            'email' => 'customer@example.com',
            'preferred_date' => now('Asia/Manila')->addDays(3)->toDateString(),
            'preferred_time' => '12:00',
            'notes' => 'Mixed package order.',
        ]);

        $this->post(route('order.place'))
            ->assertRedirect(route('order.thank-you'));

        $this->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee('Customer Booking Test')
            ->assertSee('2 bellies')
            ->assertViewHas('orders', function ($orders): bool {
                return $orders->first()['flavor'] === 'Mixed · 1 spicy, 1 regular'
                    && $orders->first()['payment_method'] === 'Cash';
            });

        $this->assertDatabaseHas('customers', [
            'name' => 'Customer Booking Test',
            'contact_number' => '+639171234567',
        ]);
    }

    public function test_admin_can_add_and_update_an_inventory_item(): void
    {
        $response = $this->postJson(route('admin.inventory.store'), [
            'name' => 'Pork belly',
            'category' => 'Ingredient',
            'quantity' => 24,
            'unit' => 'kg',
            'low_stock_threshold' => 8,
            'unit_cost' => 320,
            'notes' => 'Cold storage',
        ]);

        $response->assertCreated()
            ->assertJsonPath('item.name', 'Pork belly');

        $item = InventoryItem::query()->firstOrFail();

        $this->patchJson(route('admin.inventory.update', $item), [
            'name' => 'Pork belly',
            'category' => 'Ingredient',
            'quantity' => 6,
            'unit' => 'kg',
            'low_stock_threshold' => 8,
            'unit_cost' => 325,
            'notes' => 'Reorder this week',
        ])->assertOk()
            ->assertJsonPath('item.quantity', '6.00');

        $this->get(route('admin.dashboard').'#inventory')
            ->assertOk()
            ->assertSee('Pork belly')
            ->assertSee('Low stock');
    }

    public function test_reports_total_recorded_collections_including_deposits_across_order_statuses(): void
    {
        $this->freezeTime();
        Order::factory()->create([
            'status' => 'Completed',
            'payment_status' => 'Paid',
            'order_total' => 2950,
            'amount_paid' => 2950,
            'completed_at' => now(),
        ]);
        Order::factory()->create([
            'status' => 'Completed', 'payment_status' => 'Unpaid', 'amount_paid' => 0, 'order_total' => 2550,
        ]);
        Order::factory()->create([
            'status' => 'Pending confirmation',
            'payment_status' => 'Paid',
            'order_total' => 2550,
            'amount_paid' => 2550,
        ]);
        Order::factory()->create([
            'status' => 'Confirmed',
            'payment_status' => 'Deposit received',
            'amount_paid' => 1000,
        ]);
        Order::factory()->create([
            'status' => 'Cancelled',
            'payment_status' => 'Deposit received',
            'amount_paid' => 500,
        ]);
        Order::factory()->create([
            'status' => 'Declined',
            'payment_status' => 'Deposit received',
            'amount_paid' => 300,
        ]);
        Order::factory()->create(['status' => 'Confirmed']);

        $this->get(route('admin.dashboard'))
            ->assertOk()
            ->assertViewHas('dashboard', function (array $dashboard): bool {
                return $dashboard['total_revenue'] === 9850
                    && $dashboard['month_revenue'] === 9850
                    && $dashboard['monthly']->last()['revenue'] === 9850
                    && $dashboard['monthly']->last()['orders'] === 6
                    && $dashboard['average_order'] === 2750
                    && $dashboard['completed'] === 2
                    && $dashboard['pending'] === 1;
            })
            ->assertSee('id="overview-total-revenue">₱9,850</strong>', false)
            ->assertSee('id="report-total-revenue">₱9,850</strong>', false)
            ->assertSee('Amount collected includes deposits and final payments after discounts')
            ->assertSee('Collections by booking month');
    }

    public function test_monthly_collections_use_booking_month_in_manila_without_month_end_overflow(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-31 12:00:00', 'Asia/Manila'));
        Order::factory()->create([
            'amount_paid' => 1000,
            'submitted_at' => '2026-09-30 16:30:00+00:00',
            'preferred_date' => '2026-11-05',
        ]);
        Order::factory()->create([
            'amount_paid' => 500,
            'submitted_at' => '2026-09-30 15:30:00+00:00',
        ]);
        Order::factory()->create([
            'status' => 'Completed',
            'payment_status' => 'Deposit received',
            'amount_paid' => 500,
            'submitted_at' => '2026-04-01 00:00:00+00:00',
            'completed_at' => now(),
        ]);

        $response = $this->get(route('admin.dashboard'))->assertOk();
        $dashboard = $response->viewData('dashboard');

        $this->assertSame(3500, $dashboard['total_revenue']);
        $this->assertSame(1000, $dashboard['month_revenue']);
        $this->assertSame(['May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct'], $dashboard['monthly']->pluck('label')->all());
        $this->assertSame([0, 0, 0, 0, 500, 1000], $dashboard['monthly']->pluck('revenue')->all());
    }

    public function test_chart_includes_manila_month_boundaries_and_keeps_all_time_totals(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-26 12:00:00', 'Asia/Manila'));
        Order::factory()->create(['amount_paid' => 100, 'submitted_at' => '2026-04-30 15:59:59+00:00']);
        Order::factory()->create(['amount_paid' => 200, 'submitted_at' => '2026-04-30 16:00:00+00:00']);
        Order::factory()->create(['amount_paid' => 300, 'submitted_at' => '2026-10-31 15:59:59+00:00']);
        Order::factory()->create(['amount_paid' => 400, 'submitted_at' => '2026-10-31 16:00:00+00:00']);

        $response = $this->getJson(route('admin.dashboard.summary'))->assertOk();

        $response
            ->assertJsonPath('dashboard.total_orders', 4)
            ->assertJsonPath('dashboard.total_revenue', 1000)
            ->assertJsonPath('dashboard.month_revenue', 300)
            ->assertJsonPath('dashboard.monthly.0.revenue', 200)
            ->assertJsonPath('dashboard.monthly.0.orders', 1)
            ->assertJsonPath('dashboard.monthly.5.revenue', 300)
            ->assertJsonPath('dashboard.monthly.5.orders', 1);
    }

    public function test_reports_include_collections_beyond_the_latest_50_displayed_orders(): void
    {
        $this->freezeTime();
        Order::factory()->create(['amount_paid' => 1000, 'submitted_at' => now()->subDay()]);
        Order::factory()->count(50)->create();

        $response = $this->get(route('admin.dashboard'))->assertOk();

        $this->assertCount(50, $response->viewData('orders'));
        $this->assertSame(51, $response->viewData('ordersPagination')['total']);
        $this->assertSame(1000, $response->viewData('dashboard')['total_revenue']);
    }

    public function test_reports_recalculate_after_recording_and_clearing_a_payment(): void
    {
        $this->freezeTime();
        $order = Order::factory()->create(['status' => 'Confirmed']);

        $this->patchJson(route('admin.orders.payment', $order), ['amount_paid' => 1000])
            ->assertOk()->assertJsonPath('order.amount_paid', 1000);
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'amount_paid' => 1000]);
        $response = $this->get(route('admin.dashboard'))->assertOk();
        $this->assertSame(1000, $response->viewData('dashboard')['total_revenue']);

        $this->patchJson(route('admin.orders.payment', $order), ['amount_paid' => 0])
            ->assertOk()->assertJsonPath('order.amount_paid', 0);
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'amount_paid' => 0]);
        $response = $this->get(route('admin.dashboard'))->assertOk();
        $this->assertSame(0, $response->viewData('dashboard')['total_revenue']);
        $this->assertSame(0, $response->viewData('dashboard')['month_revenue']);
    }

    public function test_csv_export_streams_all_matching_orders_not_only_the_loaded_page(): void
    {
        Order::factory()->count(50)->create(['status' => 'Pending confirmation']);
        Order::factory()->create([
            'reference' => 'TB-EXPORT-COMPLETED',
            'customer_name' => 'Export Match',
            'status' => 'Completed',
            'payment_status' => 'Paid',
            'amount_paid' => 2700,
            'discount_amount' => 250,
            'order_total' => 2950,
            'notes' => null,
        ]);

        $response = $this->get(route('admin.orders.export', [
            'q' => 'Export Match',
            'status' => 'Completed',
        ]));

        $response
            ->assertOk()
            ->assertHeader('content-type', 'text/csv; charset=UTF-8');
        $lines = explode("\n", trim($response->streamedContent()));
        $this->assertCount(2, $lines);
        [$header, $values] = array_map(fn (string $line): array => str_getcsv($line, ',', '"', ''), $lines);
        $row = array_combine($header, $values);
        $this->assertSame('TB-EXPORT-COMPLETED', $row['Order ID']);
        $this->assertSame('Paid', $row['Payment Status']);
        $this->assertSame('2950', $row['Total']);
        $this->assertSame('2700', $row['Amount Paid']);
        $this->assertSame('250', $row['Discount']);
        $this->assertSame('0', $row['Remaining Balance']);
    }

    public function test_dashboard_data_endpoints_require_admin_authentication(): void
    {
        $this->withSession(['admin.authenticated' => false]);

        foreach (['admin.orders.data', 'admin.orders.export', 'admin.customers.data', 'admin.dashboard.summary', 'admin.reports.data'] as $route) {
            $this->get(route($route))->assertRedirect(route('admin.login'));
        }
    }

    public function test_order_pages_do_not_repeat_orders_with_equal_submission_timestamps(): void
    {
        $this->freezeTime();
        $orders = Order::factory()->count(51)->create();

        $first = $this->getJson(route('admin.orders.data'))->assertOk();
        $second = $this->getJson(route('admin.orders.data', ['page' => 2]))->assertOk();

        $this->assertSame($orders->last()->id, $first->json('orders.0.database_id'));
        $this->assertSame($orders->first()->id, $second->json('orders.0.database_id'));
        $this->assertSame([], array_intersect(
            array_column($first->json('orders'), 'database_id'),
            array_column($second->json('orders'), 'database_id'),
        ));
    }

    public function test_dashboard_defaults_to_upcoming_while_all_schedules_and_exports_include_the_past(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-24 12:30:45', 'Asia/Manila'));
        $today = Order::factory()->state(['preferred_date' => '2026-10-24']);
        $today->create(['reference' => 'TB-TIE-NEW', 'preferred_time' => '13:00:00']);
        $today->create(['reference' => 'TB-TIE-OLD', 'preferred_time' => '13:00', 'submitted_at' => now()->subDay()]);
        $today->create(['reference' => 'TB-EARLIER', 'preferred_time' => '11:00']);
        $today->create(['reference' => 'TB-RECENT', 'preferred_time' => '12:29']);
        Order::factory()->create(['reference' => 'TB-YESTERDAY', 'preferred_date' => '2026-10-23']);
        Order::factory()->create(['reference' => 'TB-TOMORROW', 'preferred_date' => '2026-10-25']);
        $laterToday = $today->count(45)->create(['preferred_time' => '18:00']);
        $today->create(['reference' => 'TB-NOW', 'preferred_time' => '12:30']);

        $upcoming = [
            'TB-NOW', 'TB-TIE-NEW', 'TB-TIE-OLD',
            ...$laterToday->reverse()->pluck('reference')->all(),
            'TB-TOMORROW',
        ];
        $allSchedules = [...$upcoming, 'TB-RECENT', 'TB-EARLIER', 'TB-YESTERDAY'];

        $dashboard = $this->get(route('admin.dashboard'))->assertOk();
        $first = $this->getJson(route('admin.orders.data', ['date' => 'all']))->assertOk();
        $second = $this->getJson(route('admin.orders.data', ['date' => 'all', 'page' => 2]))->assertOk();
        $export = $this->get(route('admin.orders.export', ['date' => 'all']))->assertOk();

        $dashboard->assertSee('<option value="upcoming" selected>Upcoming</option>', false);
        $this->assertSame($upcoming, $dashboard->viewData('orders')->pluck('id')->all());
        $this->assertSame(49, $dashboard->viewData('ordersPagination')['total']);
        $this->assertSame(1, $dashboard->viewData('ordersPagination')['last_page']);
        $this->assertSame(52, $dashboard->viewData('dashboard')['total_orders']);
        $this->assertSame(array_slice($allSchedules, 0, 50), array_column($first->json('orders'), 'id'));
        $this->assertSame(array_slice($allSchedules, 50), array_column($second->json('orders'), 'id'));
        preg_match_all('/^(TB-[^,\r\n]+),/m', $export->streamedContent(), $csvReferences);
        $this->assertSame($allSchedules, $csvReferences[1]);
    }

    public function test_confirmed_overview_card_count_matches_confirmed_orders_on_all_schedules(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-28 12:00', 'Asia/Manila'));
        $confirmed = Order::factory()->state(['status' => 'Confirmed']);
        $confirmed->create(['reference' => 'TB-PAST', 'preferred_date' => '2026-10-01']);
        $confirmed->create(['reference' => 'TB-NEAR', 'preferred_date' => '2026-10-29']);
        $confirmed->create(['reference' => 'TB-DISTANT', 'preferred_date' => '2027-03-01']);
        Order::factory()->create(['status' => 'Pending confirmation', 'preferred_date' => '2026-10-29']);
        Order::factory()->create(['status' => 'Completed', 'preferred_date' => '2026-10-01']);

        $dashboard = $this->get(route('admin.dashboard'))->assertOk();
        $document = new DOMDocument;
        $document->loadHTML($dashboard->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($document);
        $card = $xpath->query('//*[@id="overview"]//a[@href="#orders/confirmed"]')->item(0);
        $this->assertNotNull($card);
        $this->assertSame('Confirmed orders', $xpath->evaluate('normalize-space(.//p)', $card));
        $this->assertSame('All schedules', $xpath->evaluate('normalize-space(.//small)', $card));
        $count = $xpath->evaluate('normalize-space(.//*[@id="overview-confirmed"])', $card);
        $this->assertSame('3', $count);

        $list = $this->getJson(route('admin.orders.data', ['status' => 'Confirmed', 'date' => 'all']))
            ->assertOk()->assertJsonPath('pagination.total', (int) $count);
        $this->assertSame(['TB-NEAR', 'TB-DISTANT', 'TB-PAST'], array_column($list->json('orders'), 'id'));
    }

    public function test_next_seven_days_filter_still_matches_confirmed_rows_and_csv_in_manila(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-28 00:30', 'Asia/Manila'));
        $confirmed = Order::factory()->state(['status' => 'Confirmed']);
        $confirmed->create(['reference' => 'TB-YESTERDAY', 'preferred_date' => '2026-10-27']);
        $confirmed->create(['reference' => 'TB-EARLY-TODAY', 'preferred_date' => '2026-10-28', 'preferred_time' => '00:01']);
        $confirmed->create(['reference' => 'TB-MIDWEEK', 'preferred_date' => '2026-11-01']);
        $confirmed->create(['reference' => 'TB-DAY-SEVEN', 'preferred_date' => '2026-11-04', 'preferred_time' => '23:59']);
        $confirmed->create(['reference' => 'TB-DAY-EIGHT', 'preferred_date' => '2026-11-05', 'preferred_time' => '00:00']);
        Order::factory()->create(['reference' => 'TB-PENDING', 'preferred_date' => '2026-10-29']);
        $filters = ['status' => 'Confirmed', 'date' => 'next7'];
        $expectedReferences = ['TB-MIDWEEK', 'TB-DAY-SEVEN', 'TB-EARLY-TODAY'];

        $this->getJson(route('admin.dashboard.summary'))->assertOk()->assertJsonPath('dashboard.upcoming_confirmed', 3);
        $list = $this->getJson(route('admin.orders.data', $filters))->assertOk()->assertJsonPath('pagination.total', 3);
        $export = $this->get(route('admin.orders.export', $filters))->assertOk();

        $this->assertSame($expectedReferences, array_column($list->json('orders'), 'id'));
        preg_match_all('/^(TB-[^,\r\n]+),/m', $export->streamedContent(), $csvReferences);
        $this->assertSame($expectedReferences, $csvReferences[1]);
    }

    public function test_upcoming_filter_includes_the_current_manila_minute_and_later_bookings(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-24 12:30:45', 'Asia/Manila'));
        $today = Order::factory()->state(['preferred_date' => '2026-10-24']);
        $today->create(['reference' => 'TB-PAST', 'preferred_time' => '12:29']);
        $today->create(['reference' => 'TB-NOW', 'preferred_time' => '12:30']);
        $today->create(['reference' => 'TB-LATER-TODAY', 'preferred_time' => '13:00:00']);
        Order::factory()->create(['reference' => 'TB-FUTURE', 'preferred_date' => '2026-11-24']);

        $this->getJson(route('admin.orders.data', ['date' => 'upcoming']))
            ->assertOk()
            ->assertJsonCount(3, 'orders')
            ->assertJsonPath('orders.0.id', 'TB-NOW')
            ->assertJsonPath('orders.1.id', 'TB-LATER-TODAY')
            ->assertJsonPath('orders.2.id', 'TB-FUTURE');

        $this->getJson(route('admin.orders.data', ['date' => 'today']))
            ->assertOk()
            ->assertJsonCount(3, 'orders')
            ->assertJsonPath('orders.0.id', 'TB-NOW')
            ->assertJsonPath('orders.1.id', 'TB-LATER-TODAY')
            ->assertJsonPath('orders.2.id', 'TB-PAST');
    }

    public function test_customer_totals_combine_name_case_variants_and_exclude_incomplete_orders(): void
    {
        Customer::factory()->create(['name' => 'Ana Santos', 'contact_number' => '+639171234567']);
        Order::factory()->create([
            'customer_name' => 'Ana Santos', 'contact_number' => '+639171234567',
            'status' => 'Completed', 'payment_status' => 'Paid', 'order_total' => 2000,
        ]);
        Order::factory()->create([
            'customer_name' => 'ANA SANTOS', 'contact_number' => '+639171234567',
            'status' => 'Completed', 'payment_status' => 'Paid', 'order_total' => 2950,
            'amount_paid' => 2550, 'discount_amount' => 400,
        ]);
        Order::factory()->create([
            'customer_name' => 'Ana Santos', 'contact_number' => '+639171234567',
            'status' => 'Confirmed', 'amount_paid' => 1000,
        ]);

        $this->getJson(route('admin.customers.data'))
            ->assertOk()
            ->assertJsonPath('customers.0.orders', 3)
            ->assertJsonPath('customers.0.completed_orders', 2)
            ->assertJsonPath('customers.0.lifetime_value', 4550);
    }

    public function test_customer_pages_are_bounded_and_searchable(): void
    {
        $this->freezeTime();
        Customer::factory()->count(50)->create(['last_order_at' => now()->subDay()]);
        Customer::factory()->create(['name' => 'Unique Match', 'last_order_at' => now()]);

        $this->getJson(route('admin.customers.data'))
            ->assertOk()->assertJsonCount(50, 'customers')->assertJsonPath('pagination.total', 51);
        $this->getJson(route('admin.customers.data', ['page' => 2]))
            ->assertOk()->assertJsonCount(1, 'customers');
        $this->getJson(route('admin.customers.data', ['q' => 'Unique Match']))
            ->assertOk()->assertJsonCount(1, 'customers')->assertJsonPath('customers.0.name', 'Unique Match');
    }

    public function test_inventory_update_accepts_post_method_override_and_clears_unit_cost(): void
    {
        $item = InventoryItem::factory()->create(['unit_cost' => 125.50]);

        $this->post(route('admin.inventory.update', $item), [
            '_method' => 'PATCH',
            'name' => $item->name, 'category' => $item->category,
            'quantity' => 12.5, 'unit' => $item->unit, 'low_stock_threshold' => 3,
            'unit_cost' => '',
        ])->assertOk();

        $this->assertDatabaseHas('inventory_items', ['id' => $item->id, 'quantity' => 12.5, 'unit_cost' => null]);
    }

    public function test_customer_directory_uses_persistent_customer_records(): void
    {
        Customer::factory()->create([
            'name' => 'Repeat Customer',
            'contact_number' => '+639762271228',
            'email' => 'repeat@example.com',
            'last_order_at' => '2027-01-31 16:30:00',
        ]);
        Order::factory()->create([
            'customer_name' => 'Repeat Customer',
            'contact_number' => '+639762271228',
            'status' => 'Completed',
            'payment_status' => 'Paid',
            'order_total' => 2950,
        ]);

        $this->getJson(route('admin.customers.data', ['q' => 'Repeat']))
            ->assertOk()
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('customers.0.name', 'Repeat Customer')
            ->assertJsonPath('customers.0.phone', '+639762271228')
            ->assertJsonPath('customers.0.email', 'repeat@example.com')
            ->assertJsonPath('customers.0.last_order', 'Feb 1, 2027')
            ->assertJsonPath('customers.0.orders', 1)
            ->assertJsonPath('customers.0.completed_orders', 1)
            ->assertJsonPath('customers.0.lifetime_value', 2950);
    }

    public function test_order_data_endpoint_filters_and_paginates_on_the_server(): void
    {
        $this->freezeTime();
        Order::factory()->count(50)->create([
            'status' => 'Pending confirmation',
            'submitted_at' => now()->subMinute(),
        ]);
        Order::factory()->create([
            'reference' => 'TB-FILTER-MATCH',
            'customer_name' => 'Searchable Customer',
            'status' => 'Confirmed',
            'submitted_at' => now(),
        ]);

        $this->getJson(route('admin.orders.data', [
            'q' => 'Searchable',
            'status' => 'Confirmed',
        ]))
            ->assertOk()
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('pagination.per_page', 50)
            ->assertJsonPath('orders.0.id', 'TB-FILTER-MATCH');

        $this->getJson(route('admin.orders.data'))
            ->assertOk()
            ->assertJsonCount(50, 'orders')
            ->assertJsonPath('pagination.total', 51)
            ->assertJsonPath('pagination.last_page', 2);
    }

    public function test_summary_endpoint_returns_collections_from_all_orders(): void
    {
        Order::factory()->create([
            'status' => 'Cancelled',
            'payment_status' => 'Deposit received',
            'amount_paid' => 750,
        ]);
        Order::factory()->create([
            'status' => 'Completed',
            'payment_status' => 'Paid',
            'amount_paid' => 2000,
            'order_total' => 2000,
        ]);

        $this->getJson(route('admin.dashboard.summary'))
            ->assertOk()
            ->assertJsonPath('dashboard.total_orders', 2)
            ->assertJsonPath('dashboard.total_revenue', 2750)
            ->assertJsonPath('dashboard.completed', 1)
            ->assertJsonPath('dashboard.cancelled', 1);
    }

    public function test_report_data_counts_package_mix_without_embedding_it_in_initial_html(): void
    {
        Order::factory()->count(3)->create();

        $this->getJson(route('admin.reports.data'))
            ->assertOk()
            ->assertJsonPath('package_mix.0.weight', '3 kg')
            ->assertJsonPath('package_mix.0.count', 3);

        $this->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee('Package demand loads when you open Reports.')
            ->assertDontSee('"package_mix"', false);
    }
}
