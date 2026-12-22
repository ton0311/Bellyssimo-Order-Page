<?php

namespace Tests\Feature;

use App\Models\Expense;
use App\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class HistoricalSalesReportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withSession(['admin.authenticated' => true]);
    }

    private function historicalSale(int $row, string $date, int $cents, int $quantity = 1): void
    {
        DB::table('historical_sales')->insert([
            'sold_on' => $date,
            'product' => 'Lechon belly',
            'quantity' => $quantity,
            'amount_cents' => $cents,
            'source_row' => $row,
            'fingerprint' => hash('sha256', "fixture-row-{$row}"),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_tracker_starts_at_the_first_historical_sale_and_combines_sales_without_adding_orders_or_balances(): void
    {
        $this->travelTo('2026-03-14 16:10:00 UTC');
        $this->historicalSale(2, '2025-12-29', 400050, quantity: 2);
        $this->historicalSale(3, '2026-03-01', 250000);
        $this->historicalSale(4, '2026-03-15', 200025);
        $this->historicalSale(5, '2026-03-16', 900000);
        Order::factory()->create([
            'status' => 'Completed', 'completed_at' => '2026-02-28 16:00:00',
            'order_total' => 2550, 'discount_amount' => 50, 'payment_status' => Order::BALANCE_DUE, 'amount_paid' => 1000,
        ]);
        Order::factory()->create([
            'status' => 'Completed', 'completed_at' => '2026-03-08 05:00:00',
            'order_total' => 2000, 'payment_status' => 'Paid', 'amount_paid' => 2000,
        ]);
        Expense::factory()->create(['spent_on' => '2026-02-28', 'amount_cents' => 5500]);
        Expense::factory()->create(['spent_on' => '2026-03-15', 'amount_cents' => 125025]);

        $response = $this->get(route('admin.expenses.index', ['period' => 'tracker']));

        $response->assertOk()->assertViewHasAll([
            'summary.historical_count' => 3, 'summary.historical_cents' => 850075,
            'summary.completed_count' => 2, 'summary.balance_cents' => 150000,
            'summary.sales_cents' => 1300075, 'summary.expenses_cents' => 130525, 'summary.profit_cents' => 1169550,
        ]);
        $this->assertSame('2025-12-29', $response->viewData('start')->toDateString());
        $this->assertSame('2026-03-15', $response->viewData('end')->toDateString());
        $this->assertSame([
            '2025-12' => [400050, 0, 400050],
            '2026-01' => [0, 0, 0],
            '2026-02' => [0, 5500, -5500],
            '2026-03' => [900025, 125025, 775000],
        ], array_map(static fn (array $month): array => [
            $month['sales_cents'], $month['expenses_cents'], $month['profit_cents'],
        ], $response->viewData('monthlyBreakdown')));
    }

    public function test_daily_report_and_current_month_finances_include_only_historical_sales_in_each_period(): void
    {
        $this->travelTo('2026-04-30 04:00:00 UTC');
        $this->historicalSale(2, '2026-03-31', 123000);
        $this->historicalSale(3, '2026-04-01', 200025);
        $this->historicalSale(4, '2026-04-01', 150000);
        $this->historicalSale(5, '2026-04-30', 32000);
        $this->historicalSale(6, '2026-05-01', 640000);
        Order::factory()->create([
            'status' => 'Completed', 'completed_at' => '2026-03-31 16:00:00',
            'order_total' => 2000, 'discount_amount' => 50, 'payment_status' => 'Paid', 'amount_paid' => 1950,
        ]);
        Expense::factory()->create(['spent_on' => '2026-04-01', 'amount_cents' => 27025]);
        Expense::factory()->create(['spent_on' => '2026-04-02', 'amount_cents' => 1000]);

        $this->get(route('admin.expenses.index', ['period' => 'daily', 'date' => '2026-04-01']))
            ->assertOk()->assertViewHasAll([
                'summary.historical_count' => 2, 'summary.historical_cents' => 350025,
                'summary.completed_count' => 1, 'summary.balance_cents' => 0,
                'summary.sales_cents' => 545025, 'summary.expenses_cents' => 27025, 'summary.profit_cents' => 518000,
            ]);

        $this->getJson(route('admin.reports.data'))->assertOk()->assertJsonPaths([
            'month_finances.historical_count' => 3, 'month_finances.historical_cents' => 382025,
            'month_finances.completed_count' => 1, 'month_finances.balance_cents' => 0,
            'month_finances.sales_cents' => 577025, 'month_finances.expenses_cents' => 28025,
            'month_finances.profit_cents' => 549000,
        ]);
    }

    public function test_local_tracker_snapshot_does_not_add_the_same_historical_sales_a_second_time(): void
    {
        $this->travelTo('2026-04-30 04:00:00 UTC');
        $this->app->instance('env', 'local');
        Storage::fake('local')->put('bellyssimo-tracker.json', json_encode([
            'from' => '2026-04-01', 'to' => '2026-04-30', 'last_sale' => '2026-04-12',
            'sales_cents' => 250050, 'sales_count' => 1, 'unpriced_count' => 0,
            'monthly_sales_cents' => ['2026-04' => 250050],
        ], JSON_THROW_ON_ERROR));
        $this->historicalSale(2, '2026-04-12', 250050);
        Expense::factory()->create(['spent_on' => '2026-04-12', 'amount_cents' => 100050]);

        $this->get(route('admin.expenses.index', ['period' => 'tracker']))
            ->assertOk()->assertSee('Tracker profit')->assertViewHasAll([
                'summary.historical_count' => 0, 'summary.historical_cents' => 0,
                'summary.sales_cents' => 250050, 'summary.expenses_cents' => 100050, 'summary.profit_cents' => 150000,
                'monthlyBreakdown.2026-04.sales_cents' => 250050, 'monthlyBreakdown.2026-04.profit_cents' => 150000,
            ]);
    }
}
