<?php

namespace Tests\Feature;

use App\Models\Order;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class AdminOrderPaymentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withSession(['admin.authenticated' => true]);
        Queue::fake();
        $this->travelTo(now('Asia/Manila')->setTime(14, 0));
    }

    private function booking(): array
    {
        return [
            'customer' => 'Test Booking', 'phone' => '09181234567',
            'schedule' => now()->addDay()->format('Y-m-d\TH:i'), 'package' => 'barkadahan',
            'flavor' => 'Regular', 'fulfillment' => 'Pickup', 'payment_method' => 'GCash',
        ];
    }

    private function snapshot(Order $order): array
    {
        $order->refresh();

        return [
            'expected_status' => $order->status, 'expected_order_total' => $order->order_total,
            'expected_amount_paid' => $order->amountReceived(), 'expected_discount_amount' => $order->discount_amount,
        ];
    }

    private function recordReceipt(Order $order, int $amount): array
    {
        $response = $this->patchJson(route('admin.orders.payment', $order), [
            ...$this->snapshot($order), 'operation' => 'record_payment', 'amount' => $amount,
            'payment_method' => 'Cash', 'paid_on' => now('Asia/Manila')->toDateString(), 'request_id' => (string) Str::uuid(),
        ])->assertOk();

        return collect($response->json('order.payment_history'))->last();
    }

    private function receiptEdit(Order $order, array $receipt, array $changes): array
    {
        return [
            ...$this->snapshot($order), 'operation' => 'edit_payment', 'receipt_id' => $receipt['receipt_id'],
            'expected_revision' => $receipt['revision'], 'amount' => $receipt['amount'],
            'paid_on' => $receipt['paid_on'], 'payment_method' => $receipt['payment_method'],
            'request_id' => (string) Str::uuid(), ...$changes,
        ];
    }

    public function test_new_booking_offers_an_optional_empty_amount_and_receipt_history_starts_collapsed(): void
    {
        $html = $this->get(route('admin.dashboard'))->assertOk()->getContent();
        $document = new DOMDocument;
        $document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($document);

        $this->assertCount(1, $xpath->query('//form[@id="new-order-form"]//input[@name="down_payment" and @type="number" and not(@required) and not(string(@value))]'));
        $this->assertCount(1, $xpath->query('//details[@id="payment-history" and not(@open)]/summary'));
        $this->assertSame('Edit payment', $xpath->evaluate('normalize-space(//*[@id="payment-actions"]//button[@id="edit-payment"])'));
    }

    #[TestWith(['', 0, 'Unpaid'])]
    #[TestWith([731, 731, 'Deposit received'])]
    #[TestWith([2000, 2000, 'Paid'])]
    public function test_manual_bookings_accept_a_blank_or_owner_chosen_down_payment(int|string $downPayment, int $received, string $status): void
    {
        $result = $this->postJson(route('admin.orders.store'), [...$this->booking(), 'down_payment' => $downPayment]);

        $result->assertCreated()->assertJsonPaths([
            'order.amount_paid' => $received, 'order.payment' => $status, 'order.remaining_balance' => 2000 - $received,
        ]);
        $this->assertDatabaseHas('orders', ['amount_paid' => $received, 'payment_status' => $status]);
        if ($received === 0) {
            $result->assertJsonCount(0, 'order.payment_history');
        } else {
            $result->assertJsonPaths([
                'order.payment_history.0.kind' => 'payment', 'order.payment_history.0.amount' => $received,
                'order.payment_history.0.payment_method' => 'GCash', 'order.payment_history.0.paid_on' => now('Asia/Manila')->toDateString(),
            ]);
        }
    }

    #[TestWith([-1])]
    #[TestWith([2001])]
    public function test_invalid_down_payments_leave_no_booking(int $amount): void
    {
        $this->postJson(route('admin.orders.store'), [...$this->booking(), 'down_payment' => $amount])
            ->assertUnprocessable()->assertJsonValidationErrors('down_payment');
        $this->assertDatabaseCount('orders', 0);
        Queue::assertNothingPushed();
    }

    public function test_partial_receipts_and_discounts_survive_handoff_and_are_reported_separately(): void
    {
        $order = Order::factory()->create(['status' => 'Confirmed']);
        $payment = route('admin.orders.payment', $order);
        $yesterday = now('Asia/Manila')->subDay()->toDateString();
        $today = now('Asia/Manila')->toDateString();
        $cash = [
            'operation' => 'record_payment', 'amount' => 425, 'payment_method' => 'Cash',
            'paid_on' => $yesterday, 'request_id' => (string) Str::uuid(), ...$this->snapshot($order),
        ];
        $this->patchJson($payment, $cash)->assertOk()->assertJsonPath('order.remaining_balance', 1575);
        $this->patchJson($payment, $cash)->assertOk()->assertJsonCount(1, 'order.payment_history');
        $this->patchJson($payment, [...$cash, 'amount' => 426])->assertConflict();
        $this->patchJson($payment, [...$cash, 'request_id' => (string) Str::uuid()])->assertConflict();

        $this->patchJson($payment, [
            'operation' => 'set_discount', 'discount_amount' => 180, ...$this->snapshot($order),
        ])->assertOk()->assertJsonPaths(['order.amount_paid' => 425, 'order.remaining_balance' => 1395]);
        $this->patchJson(route('admin.orders.status', $order), [
            'status' => 'Completed', 'expected_status' => 'Confirmed',
        ])->assertOk()->assertJsonPaths([
            'order.status' => 'Completed', 'order.amount_paid' => 425,
            'order.discount_amount' => 180, 'order.remaining_balance' => 1395,
        ]);
        $this->getJson(route('admin.dashboard.summary'))->assertOk()->assertJsonPaths([
            'dashboard.completed_with_balance' => 1, 'dashboard.completed_balance_due' => 1395, 'dashboard.total_revenue' => 425,
        ]);
        $this->getJson(route('admin.orders.data', ['status' => 'Completed with balance']))
            ->assertOk()->assertJsonPath('orders.0.remaining_balance', 1395);

        $this->patchJson($payment, [
            'operation' => 'set_discount', 'discount_amount' => 300, ...$this->snapshot($order),
        ])->assertOk()->assertJsonPath('order.remaining_balance', 1275);
        $paid = $this->patchJson($payment, [
            'operation' => 'record_payment', 'amount' => 1275, 'payment_method' => 'GCash',
            'paid_on' => $today, 'request_id' => (string) Str::uuid(), ...$this->snapshot($order),
        ])->assertOk()->assertJsonPaths([
            'order.status' => 'Completed', 'order.payment' => 'Paid', 'order.amount_paid' => 1700,
            'order.remaining_balance' => 0, 'order.discount_amount' => 300,
        ]);
        $history = $paid->json('order.payment_history');
        $this->assertSame(['payment', 'discount', 'discount', 'payment'], array_column($history, 'kind'));
        $this->assertSame([425, 180, 300, 1275], array_column($history, 'amount'));
        $this->assertSame(['Cash', null, null, 'GCash'], array_column($history, 'payment_method'));
        $this->assertSame([$yesterday, $today, $today, $today], array_column($history, 'paid_on'));
        $this->getJson(route('admin.dashboard.summary'))->assertOk()->assertJsonPaths([
            'dashboard.completed_with_balance' => 0, 'dashboard.completed_balance_due' => 0, 'dashboard.total_revenue' => 1700,
        ]);
    }

    public function test_a_historical_receipt_can_be_corrected_without_losing_its_discount_or_inventing_a_payment_date(): void
    {
        $order = Order::factory()->create([
            'status' => 'Completed', 'payment_status' => 'Paid', 'amount_paid' => 1700, 'discount_amount' => 300,
        ]);
        $response = $this->patchJson(route('admin.orders.payment', $order), [
            'operation' => 'correct_received', 'amount_paid' => 450, ...$this->snapshot($order),
        ])->assertOk()->assertJsonPaths([
            'order.amount_paid' => 450, 'order.discount_amount' => 300, 'order.remaining_balance' => 1250,
        ]);
        $history = collect($response->json('order.payment_history'))->keyBy('kind');
        $this->assertSame(1700, $history['opening']['amount']);
        $this->assertNull($history['opening']['paid_on']);
        $this->assertNull($history['opening']['payment_method']);
        $this->assertNull($history['opening']['receipt_id'] ?? null);
        $this->assertSame(300, $history['opening_discount']['amount']);
        $this->assertSame(-1250, $history['adjustment']['amount']);

        $this->assertDatabaseHas('orders', ['id' => $order->id, 'amount_paid' => 450, 'discount_amount' => 300]);
    }

    public function test_editing_a_down_payment_and_later_installment_keeps_distinct_receipts_and_original_audits(): void
    {
        $booking = $this->postJson(route('admin.orders.store'), [...$this->booking(), 'down_payment' => 350])->assertCreated();
        $order = Order::findOrFail($booking->json('order.database_id'));
        $deposit = $booking->json('order.payment_history.0');
        $this->assertTrue($deposit['is_down_payment']);
        $payment = route('admin.orders.payment', $order);
        $installment = $this->recordReceipt($order, 700);
        $this->patchJson($payment, [...$this->snapshot($order), 'operation' => 'set_discount', 'discount_amount' => 150])->assertOk();
        $this->patchJson(route('admin.orders.status', $order), ['status' => 'Completed'])->assertOk();
        $yesterday = now('Asia/Manila')->subDay()->toDateString();

        $edit = $this->receiptEdit($order, $deposit, ['amount' => 250, 'paid_on' => $yesterday, 'payment_method' => 'Cash']);
        $saved = $this->patchJson($payment, $edit)->assertOk()->assertJsonPaths([
            'order.status' => 'Completed', 'order.amount_paid' => 950, 'order.discount_amount' => 150, 'order.remaining_balance' => 900,
        ]);
        $receipts = collect($saved->json('order.payment_history'))->where('kind', 'payment')->keyBy('receipt_id');
        $this->assertCount(2, $receipts);
        $this->assertSame(250, $receipts[$deposit['receipt_id']]['amount']);
        $this->assertSame($yesterday, $receipts[$deposit['receipt_id']]['paid_on']);
        $this->assertSame('Cash', $receipts[$deposit['receipt_id']]['payment_method']);
        $this->assertNotSame($deposit['revision'], $receipts[$deposit['receipt_id']]['revision']);
        $this->assertSame($installment, $receipts[$installment['receipt_id']]);
        $edits = $receipts[$deposit['receipt_id']]['edits'];
        $this->assertCount(1, $edits);
        $this->assertSame(350, $edits[0]['before']['amount']);
        $this->assertSame('GCash', $edits[0]['before']['payment_method']);
        $this->assertSame(250, $edits[0]['after']['amount']);
        $this->assertSame($yesterday, $edits[0]['after']['paid_on']);

        $this->patchJson($payment, $edit)->assertOk()->assertJsonPath('order.amount_paid', 950);
        $this->patchJson($payment, [...$edit, 'amount' => 251])->assertConflict();
        $this->assertSame(1, $order->audits()->where('event', 'payment_edited')->count());
        $original = $order->audits()->findOrFail($deposit['receipt_id'])->after_values;
        $this->assertSame(350, $original['amount']);
        $this->assertSame('GCash', $original['payment_method']);
        $this->assertSame(now('Asia/Manila')->toDateString(), $original['paid_on']);

        $this->patchJson($payment, $this->receiptEdit($order, $installment, ['amount' => 1600]))
            ->assertOk()->assertJsonPaths(['order.payment' => 'Paid', 'order.amount_paid' => 1850, 'order.remaining_balance' => 0]);
        $this->getJson(route('admin.dashboard.summary'))->assertOk()->assertJsonPaths([
            'dashboard.total_revenue' => 1850, 'dashboard.completed_with_balance' => 0,
        ]);
    }

    public function test_concurrent_edits_to_the_same_payment_date_or_method_conflict_even_when_cash_totals_are_identical(): void
    {
        $order = Order::factory()->create(['status' => 'Confirmed']);
        $receipt = $this->recordReceipt($order, 550);
        $payment = route('admin.orders.payment', $order);
        $unchanged = $this->patchJson($payment, $this->receiptEdit($order, $receipt, []))->assertOk();
        $this->assertSame($receipt, $unchanged->json('order.payment_history.0'));
        $this->assertDatabaseMissing('order_audits', ['order_id' => $order->id, 'event' => 'payment_edited']);
        $changeMethod = $this->receiptEdit($order, $receipt, ['payment_method' => 'GCash']);
        $changeDate = $this->receiptEdit($order, $receipt, ['paid_on' => now('Asia/Manila')->subDay()->toDateString()]);

        $saved = $this->patchJson($payment, $changeMethod)->assertOk()->assertJsonPath('order.amount_paid', 550);
        $this->patchJson($payment, $changeDate)->assertConflict();
        $this->patchJson($payment, $changeMethod)->assertOk()->assertJsonPath('order.payment_history.0.payment_method', 'GCash');
        $this->assertSame(1, $order->audits()->where('event', 'payment_edited')->count());

        $latest = $saved->json('order.payment_history.0');
        $voided = $this->patchJson($payment, $this->receiptEdit($order, $latest, ['amount' => 0]))
            ->assertOk()->assertJsonPaths(['order.payment' => 'Unpaid', 'order.remaining_balance' => 2000]);
        $updated = $voided->json('order.payment_history.0');
        $this->patchJson($payment, $this->receiptEdit($order, $updated, ['amount' => 550]))->assertOk()
            ->assertJsonPaths(['order.amount_paid' => 550, 'order.payment_history.0.receipt_id' => $receipt['receipt_id']]);
    }

    public function test_only_a_recorded_payment_on_the_current_booking_can_be_edited_within_its_balance(): void
    {
        $order = Order::factory()->create(['status' => 'Confirmed', 'discount_amount' => 200]);
        $otherOrder = Order::factory()->create(['status' => 'Confirmed']);
        $receipt = $this->recordReceipt($order, 500);
        $this->recordReceipt($order, 300);
        $otherReceipt = $this->recordReceipt($otherOrder, 500);
        $payment = route('admin.orders.payment', $order);
        $this->patchJson($payment, $this->receiptEdit($order, $otherReceipt, ['amount' => 450]))
            ->assertUnprocessable()->assertJsonValidationErrors('receipt_id');
        $this->patchJson($payment, $this->receiptEdit($order, $receipt, ['amount' => 1501]))
            ->assertUnprocessable()->assertJsonValidationErrors('amount');
        $this->patchJson($payment, [
            ...$this->snapshot($order), 'operation' => 'correct_received', 'amount_paid' => 100,
        ])->assertOk();
        $this->patchJson($payment, $this->receiptEdit($order, $receipt, ['amount' => 399]))
            ->assertUnprocessable()->assertJsonValidationErrors('amount');
        $this->patchJson(route('admin.orders.status', $order), ['status' => 'Cancelled'])->assertOk();
        $this->patchJson($payment, $this->receiptEdit($order, $receipt, ['amount' => 495]))
            ->assertUnprocessable();

        $this->assertDatabaseHas('orders', ['id' => $order->id, 'amount_paid' => 100, 'discount_amount' => 200]);
        $this->assertDatabaseHas('orders', ['id' => $otherOrder->id, 'amount_paid' => 500]);
        $this->assertDatabaseMissing('order_audits', ['event' => 'payment_edited']);
    }

    #[TestWith(['record_payment', 'amount', 1301])]
    #[TestWith(['record_payment', 'amount', 0])]
    #[TestWith(['set_discount', 'discount_amount', 1601])]
    #[TestWith(['correct_received', 'amount_paid', 1701])]
    public function test_amounts_outside_the_available_balance_are_rejected(string $operation, string $field, int $value): void
    {
        $order = Order::factory()->create(['status' => 'Confirmed', 'amount_paid' => 400, 'discount_amount' => 300]);
        $fields = $operation === 'record_payment' ? [
            'request_id' => (string) Str::uuid(), 'payment_method' => 'Cash', 'paid_on' => now('Asia/Manila')->toDateString(),
        ] : [];
        $this->patchJson(route('admin.orders.payment', $order), [
            ...$fields, ...$this->snapshot($order), 'operation' => $operation, $field => $value,
        ])->assertUnprocessable()->assertJsonValidationErrors($field);

        $this->assertDatabaseHas('orders', ['id' => $order->id, 'amount_paid' => 400, 'discount_amount' => 300]);
        $this->assertDatabaseMissing('order_audits', ['order_id' => $order->id]);
    }
}
