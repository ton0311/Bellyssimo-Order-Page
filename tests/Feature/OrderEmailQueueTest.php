<?php

namespace Tests\Feature;

use App\Jobs\SendOrderEmail;
use App\Models\Order;
use App\Models\OrderEmailDelivery;
use App\Services\OrderEmailService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery\MockInterface;
use RuntimeException;
use Tests\TestCase;

class OrderEmailQueueTest extends TestCase
{
    use RefreshDatabase;

    public function test_customer_email_failure_does_not_block_owner_alert_and_retries_after_backoff(): void
    {
        $this->freezeTime();
        config(['queue.default' => 'sync']);
        $confirmationKeys = [];
        $this->mock(OrderEmailService::class, function (MockInterface $mock) use (&$confirmationKeys): void {
            $mock->shouldReceive('send')->times(3)->andReturnUsing(
                function (Order $order, string $kind, ?string $status, string $key) use (&$confirmationKeys): string {
                    if ($kind === OrderEmailService::OWNER_NOTIFICATION) {
                        return 'fdc0ece8-68b4-49b1-9f55-f300630ad132';
                    }

                    $confirmationKeys[] = $key;

                    if (count($confirmationKeys) === 1) {
                        throw new RuntimeException('Provider temporarily unavailable');
                    }

                    return '32c3dc1d-fbe5-4712-a86c-d2224de3281a';
                },
            );
        });

        $this->post(route('order.confirm'), $this->bookingPayload())->assertRedirect(route('order.confirmation'));
        $this->post(route('order.place'))->assertRedirect(route('order.thank-you'));

        $order = Order::query()->sole();
        $this->assertDatabaseCount('jobs', 2);
        $this->assertDatabaseCount('order_email_deliveries', 0);

        $this->workNextEmail();

        $this->assertDatabaseHas('order_email_deliveries', [
            'order_id' => $order->id,
            'email_kind' => OrderEmailService::CONFIRMATION,
            'status' => 'retrying',
            'failure_reason' => 'Provider temporarily unavailable',
        ]);
        $this->assertDatabaseHas('jobs', [
            'attempts' => 1,
            'available_at' => now()->addSeconds(60)->timestamp,
        ]);

        $this->workNextEmail();

        $this->assertDatabaseHas('order_email_deliveries', [
            'order_id' => $order->id,
            'email_kind' => OrderEmailService::OWNER_NOTIFICATION,
            'status' => 'sent',
        ]);
        $this->assertDatabaseCount('jobs', 1);

        $this->travel(60)->seconds();
        $this->workNextEmail();

        $this->assertDatabaseHas('order_email_deliveries', [
            'order_id' => $order->id,
            'email_kind' => OrderEmailService::CONFIRMATION,
            'status' => 'sent',
            'failure_reason' => null,
        ]);
        $this->assertSame([
            'order-confirmation-'.$order->reference,
            'order-confirmation-'.$order->reference,
        ], $confirmationKeys);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 0);
    }

    public function test_gcash_payment_email_runs_even_when_status_confirmation_fails(): void
    {
        $this->freezeTime();
        config(['queue.default' => 'sync']);
        $order = Order::factory()->create([
            'email' => 'customer@example.com',
            'payment_method' => 'GCash',
        ]);
        $this->mock(OrderEmailService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('send')
                ->withArgs(fn (Order $order, string $kind): bool => $kind === OrderEmailService::CONFIRMED)
                ->once()->andThrow(new RuntimeException('Confirmation template unavailable'));
            $mock->shouldReceive('send')
                ->withArgs(fn (Order $order, string $kind): bool => $kind === OrderEmailService::GCASH_PAYMENT)
                ->once()->andReturn('2f1669ca-1af5-4787-8158-f5625968ac8b');
        });

        $this->withSession(['admin.authenticated' => true])
            ->patchJson(route('admin.orders.status', $order), ['status' => 'Confirmed'])
            ->assertOk()->assertJsonPath('order.status', 'Confirmed');

        $this->assertDatabaseCount('jobs', 2);
        $this->workNextEmail();
        $this->workNextEmail();

        $this->assertDatabaseHas('order_email_deliveries', [
            'order_id' => $order->id,
            'email_kind' => OrderEmailService::CONFIRMED,
            'status' => 'retrying',
        ]);
        $this->assertDatabaseHas('order_email_deliveries', [
            'order_id' => $order->id,
            'email_kind' => OrderEmailService::GCASH_PAYMENT,
            'status' => 'sent',
        ]);
    }

    public function test_provider_failure_is_recorded_after_four_real_queue_attempts(): void
    {
        $this->freezeTime();
        $order = Order::factory()->create(['email' => 'customer@example.com']);
        $this->mock(OrderEmailService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('send')->times(4)->andThrow(new RuntimeException('Provider unavailable'));
        });

        SendOrderEmail::dispatch($order->id, OrderEmailService::CONFIRMATION, null, 'failure-test-'.$order->reference);

        foreach ([0, 60, 300, 900] as $delay) {
            $this->travel($delay)->seconds();
            $this->workNextEmail();
        }

        $this->assertDatabaseHas('order_email_deliveries', [
            'order_id' => $order->id,
            'status' => 'failed',
            'failure_reason' => 'Provider unavailable',
        ]);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 1);
        $this->assertDatabaseHas('failed_jobs', ['connection' => 'database', 'queue' => 'default']);
    }

    public function test_duplicate_job_does_not_resend_an_email_after_the_provider_idempotency_window(): void
    {
        $this->freezeTime();
        $order = Order::factory()->create(['email' => 'customer@example.com']);
        $key = 'order-confirmation-'.$order->reference;
        $this->mock(OrderEmailService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('send')->once()->andReturn('9a9964d0-6bab-4b58-8e74-4b52e331b31d');
        });
        SendOrderEmail::dispatch($order->id, OrderEmailService::CONFIRMATION, null, $key);
        $this->workNextEmail();
        OrderEmailDelivery::query()->where('idempotency_key', $key)->update(['status' => 'delivered']);

        $this->travel(25)->hours();
        SendOrderEmail::dispatch($order->id, OrderEmailService::CONFIRMATION, null, $key);
        $this->workNextEmail();

        $this->assertDatabaseHas('order_email_deliveries', [
            'idempotency_key' => $key,
            'resend_email_id' => '9a9964d0-6bab-4b58-8e74-4b52e331b31d',
            'status' => 'delivered',
        ]);
        $this->assertDatabaseCount('order_email_deliveries', 1);
        $this->assertDatabaseCount('jobs', 0);
    }

    private function workNextEmail(): void
    {
        $this->artisan('queue:work', [
            'connection' => 'database',
            '--once' => true,
            '--sleep' => 0,
            '--force' => true,
        ])->assertSuccessful();
    }

    /** @return array<string, mixed> */
    private function bookingPayload(): array
    {
        return [
            'items' => [['package' => 'barkadahan', 'flavor' => 'Regular']],
            'fulfillment' => 'Pickup',
            'payment_method' => 'Cash',
            'first_name' => 'Ana',
            'last_name' => 'Santos',
            'contact_number' => '9171234567',
            'email' => 'customer@example.com',
            'preferred_date' => now('Asia/Manila')->addDays(3)->toDateString(),
            'preferred_time' => '12:00',
        ];
    }
}
