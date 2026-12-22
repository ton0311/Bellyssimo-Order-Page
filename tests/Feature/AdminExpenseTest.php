<?php

namespace Tests\Feature;

use App\Models\Expense;
use App\Models\Order;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class AdminExpenseTest extends TestCase
{
    use RefreshDatabase;

    private const TRACKER_SNAPSHOT = [
        'from' => '2026-04-05', 'to' => '2026-04-15', 'last_sale' => '2026-04-14',
        'sales_cents' => 600050, 'sales_count' => 2, 'unpriced_count' => 1,
    ];

    public function test_admin_can_enable_only_expense_storage_once_after_a_code_only_deploy(): void
    {
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $order = Order::factory()->create(['order_total' => 2550]);
        Schema::drop('expenses');
        DB::table('migrations')->whereIn('migration', [
            '2026_12_22_105558_create_expenses_table',
            '2026_12_22_112126_add_source_category_to_expenses_table',
        ])->delete();
        $setup = route('admin.expenses.setup');
        $this->postJson($setup)->assertUnauthorized();
        $this->withSession(['admin.authenticated' => true]);
        $this->get(route('admin.expenses.index'))->assertOk()->assertSee('Enable expense tracker');
        $this->getJson(route('admin.reports.data'))->assertOk()->assertJsonPath('month_finances', null);
        $this->assertFalse(Schema::hasTable('expenses'));

        $this->post($setup)->assertRedirectToRoute('admin.expenses.index', ['period' => 'tracker']);
        $this->assertTrue(Schema::hasColumn('expenses', 'source_category'));
        $this->post($setup)->assertNotFound();
        $this->assertDatabaseCount('expenses', 0);
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'order_total' => 2550]);
    }

    private function expenseInput(): array
    {
        return [
            'spent_on' => '2026-12-02', 'category' => 'Packaging', 'description' => 'Foil trays',
            'mode' => 'total', 'amount' => '172.29', 'notes' => 'Market receipt',
        ];
    }

    public function test_guests_are_redirected_to_login_and_receive_401_for_expense_changes(): void
    {
        $expense = Expense::factory()->create(['amount_cents' => 2300]);

        $this->get(route('admin.expenses.index'))->assertRedirectToRoute('admin.login');
        $this->postJson(route('admin.expenses.store'), $this->expenseInput())->assertUnauthorized();
        $this->patchJson(route('admin.expenses.update', $expense), $this->expenseInput())->assertUnauthorized();
        $this->deleteJson(route('admin.expenses.destroy', $expense))->assertUnauthorized();

        $this->assertDatabaseCount('expenses', 1);
        $this->assertDatabaseHas($expense, ['amount_cents' => 2300]);
    }

    public function test_admin_can_record_a_single_total_with_centavos(): void
    {
        $this->withSession(['admin.authenticated' => true]);

        $this->postJson(route('admin.expenses.store'), [
            ...$this->expenseInput(), 'quantity' => 3, 'unit_price' => '45.00', 'amount_cents' => 1,
        ])->assertCreated()->assertJsonPaths([
            'expense.amount_cents' => 17229, 'expense.spent_on' => '2026-12-02',
        ]);

        $this->assertDatabaseHas('expenses', [
            'category' => 'Packaging', 'description' => 'Foil trays', 'notes' => 'Market receipt',
            'amount_cents' => 17229, 'quantity' => null, 'unit_price_cents' => null,
        ]);
    }

    public function test_itemized_total_is_rounded_half_up_and_editing_to_a_flat_total_clears_unit_cost(): void
    {
        $this->withSession(['admin.authenticated' => true]);
        $item = [
            ...$this->expenseInput(), 'mode' => 'itemized', 'category' => 'Ingredients',
            'description' => 'Pork belly', 'quantity' => '1.125', 'unit_price' => '310.12',
        ];

        $response = $this->postJson(route('admin.expenses.store'), $item)
            ->assertCreated()->assertJsonPath('expense.amount_cents', 34889);
        $id = $response->json('expense.id');
        $this->assertDatabaseHas('expenses', [
            'id' => $id, 'amount_cents' => 34889, 'unit_price_cents' => 31012, 'quantity' => 1.125,
        ]);

        $this->patchJson(route('admin.expenses.update', $id), [
            ...$item, 'mode' => 'total', 'amount' => '350', 'notes' => null,
        ])->assertOk()->assertJsonPath('expense.amount_cents', 35000);

        $this->assertDatabaseHas('expenses', [
            'id' => $id, 'amount_cents' => 35000, 'quantity' => null, 'unit_price_cents' => null, 'notes' => null,
        ]);
    }

    public function test_admin_can_remove_a_mistaken_expense(): void
    {
        $expense = Expense::factory()->create();
        $other = Expense::factory()->create();

        $this->withSession(['admin.authenticated' => true])
            ->deleteJson(route('admin.expenses.destroy', $expense))->assertOk();

        $this->assertModelMissing($expense);
        $this->assertModelExists($other);
    }

    public function test_invalid_edit_returns_422_and_keeps_the_original_expense(): void
    {
        $expense = Expense::factory()->create(['amount_cents' => 5000]);

        $this->withSession(['admin.authenticated' => true])
            ->patchJson(route('admin.expenses.update', $expense), [
                ...$this->expenseInput(), 'mode' => 'itemized', 'quantity' => '0.01', 'unit_price' => '0.20',
            ])->assertUnprocessable()->assertJsonValidationErrors([
                'unit_price' => 'The expense total must be between ₱0.01 and ₱9,999,999.99.',
            ]);

        $this->assertDatabaseHas($expense, ['amount_cents' => 5000]);
    }

    #[TestWith([['category' => 'Unknown', 'spent_on' => '2026-02-30', 'description' => ' '], ['category', 'spent_on', 'description']])]
    #[TestWith([['mode' => 'other'], ['mode']])]
    #[TestWith([['amount' => '0'], ['amount']])]
    #[TestWith([['amount' => '0.001'], ['amount']])]
    #[TestWith([['mode' => 'itemized'], ['quantity', 'unit_price']])]
    #[TestWith([['mode' => 'itemized', 'quantity' => '1.0001', 'unit_price' => '-1'], ['quantity', 'unit_price']])]
    #[TestWith([['mode' => 'itemized', 'quantity' => '999999', 'unit_price' => '9999999'], ['unit_price']])]
    public function test_invalid_expenses_return_422_without_saving(array $changes, array $errors): void
    {
        $this->withSession(['admin.authenticated' => true]);

        $this->postJson(route('admin.expenses.store'), [...$this->expenseInput(), ...$changes])
            ->assertUnprocessable()->assertJsonValidationErrors($errors);

        $this->assertDatabaseCount('expenses', 0);
    }

    public function test_default_month_counts_discounted_completed_sales_separately_from_balances_and_deposits(): void
    {
        $this->travelTo('2026-11-30 16:15:00 UTC');
        $completed = Order::factory()->state(['status' => 'Completed', 'payment_status' => 'Paid']);
        $completed->create([
            'completed_at' => '2026-11-30 16:00:00', 'order_total' => 2550, 'discount_amount' => 50,
            'payment_status' => Order::BALANCE_DUE, 'amount_paid' => 1000,
        ]);
        $completed->create(['completed_at' => '2026-12-31 15:59:59', 'order_total' => 2000]);
        $completed->create(['completed_at' => null, 'preferred_date' => '2026-12-20', 'order_total' => 2000]);
        $completed->create(['completed_at' => '2026-11-30 15:59:59', 'preferred_date' => '2026-12-01']);
        $completed->create(['completed_at' => '2026-12-31 16:00:00', 'preferred_date' => '2026-12-31']);
        Order::factory()->create(['status' => 'Confirmed', 'amount_paid' => 500, 'payment_status' => 'Deposit received']);
        Expense::factory()->create(['spent_on' => '2026-12-01', 'category' => 'Ingredients', 'amount_cents' => 75000]);
        Expense::factory()->create(['spent_on' => '2026-12-05', 'category' => 'Ingredients', 'amount_cents' => 12525]);
        Expense::factory()->create(['spent_on' => '2026-12-31', 'category' => 'Packaging', 'amount_cents' => 5800]);

        $response = $this->withSession(['admin.authenticated' => true])->get(route('admin.expenses.index'));

        $response->assertOk()->assertViewIs('admin.expenses')->assertViewHasAll([
            'summary.completed_count' => 3, 'summary.sales_cents' => 650000, 'summary.balance_cents' => 150000,
            'summary.expenses_cents' => 93325, 'summary.profit_cents' => 556675, 'summary.margin_percent' => 85.6,
            'breakdown' => ['Ingredients' => 87525, 'Packaging' => 5800],
        ])->assertSee('₱5,566.75');

        $this->getJson(route('admin.reports.data'))->assertOk()->assertJsonPaths([
            'month_finances.sales_cents' => 650000,
            'month_finances.expenses_cents' => 93325,
            'month_finances.profit_cents' => 556675,
        ]);
    }

    public function test_expense_pages_escape_user_input_and_keep_totals_for_the_entire_period(): void
    {
        $description = '<script>test()</script>';
        $notes = '<b>Receipt</b>';
        $date = '2026-12-10';
        Expense::factory()->create([
            'spent_on' => $date, 'category' => 'Labor', 'amount_cents' => 20000,
            'description' => $description, 'notes' => $notes,
        ]);
        Expense::factory()->count(20)->create([
            'spent_on' => $date, 'category' => 'Packaging', 'amount_cents' => 125,
        ]);

        $response = $this->withSession(['admin.authenticated' => true])
            ->get(route('admin.expenses.index', ['period' => 'daily', 'date' => $date, 'page' => 2]));

        $response->assertOk()->assertViewHas('summary.expenses_cents', 22500)
            ->assertViewHas('breakdown', ['Labor' => 20000, 'Packaging' => 2500])
            ->assertSee($description)->assertDontSee($description, false)
            ->assertSee($notes)->assertDontSee($notes, false);
    }

    #[TestWith([['period' => 'daily', 'date' => '2026-12-02'], '2026-12-02', '2026-12-02'])]
    #[TestWith([['period' => 'weekly', 'date' => '2026-12-02'], '2026-11-30', '2026-12-06'])]
    #[TestWith([['period' => 'monthly', 'date' => '2024-02-15'], '2024-02-01', '2024-02-29'])]
    #[TestWith([['period' => 'yearly', 'date' => '2026-12-02'], '2026-01-01', '2026-12-31'])]
    #[TestWith([['period' => 'custom', 'from' => '2025-12-26', 'to' => '2026-01-04'], '2025-12-26', '2026-01-04'])]
    public function test_periods_include_both_boundary_dates_and_show_a_loss_with_no_sales(array $query, string $first, string $last): void
    {
        Expense::factory()->create(['spent_on' => CarbonImmutable::parse($first)->subDay()]);
        Expense::factory()->create(['spent_on' => $first, 'amount_cents' => 300]);
        Expense::factory()->create(['spent_on' => $last, 'amount_cents' => 150]);
        Expense::factory()->create(['spent_on' => CarbonImmutable::parse($last)->addDay()]);

        $response = $this->withSession(['admin.authenticated' => true])->get(route('admin.expenses.index', $query));

        $response->assertOk()->assertViewHas('summary.profit_cents', -450);
        $this->assertNull($response->viewData('summary')['margin_percent']);
        $this->assertSame(2, $response->viewData('expenses')->total());
    }

    #[TestWith([['period' => 'invalid'], 'period'])]
    #[TestWith([['period' => 'custom', 'from' => '2026-01-02', 'to' => '2026-01-01'], 'to'])]
    #[TestWith([['period' => 'custom'], 'from'])]
    public function test_invalid_report_period_returns_422(array $query, string $field): void
    {
        $this->withSession(['admin.authenticated' => true])
            ->getJson(route('admin.expenses.index', $query))
            ->assertUnprocessable()->assertJsonValidationErrors($field);
    }

    public function test_invalid_filter_in_the_browser_redirects_to_a_clean_report_with_an_error(): void
    {
        $this->withSession(['admin.authenticated' => true])
            ->get(route('admin.expenses.index', ['period' => 'daily', 'date' => '2026-02-30']))
            ->assertRedirectToRoute('admin.expenses.index')->assertSessionHasErrors('date');
    }

    public function test_missing_expense_page_returns_to_the_last_available_page_in_the_same_period(): void
    {
        $filters = ['period' => 'weekly', 'date' => '2026-12-17'];

        $this->withSession(['admin.authenticated' => true])
            ->get(route('admin.expenses.index', [...$filters, 'page' => 2]))
            ->assertRedirectToRoute('admin.expenses.index', [...$filters, 'page' => 1]);
    }

    public function test_local_tracker_uses_snapshot_sales_and_only_expenses_in_its_date_range_without_changing_monthly_profit(): void
    {
        Storage::fake('local')->put('bellyssimo-tracker.json', json_encode(self::TRACKER_SNAPSHOT, JSON_THROW_ON_ERROR));
        $this->app->instance('env', 'local');
        $this->withSession(['admin.authenticated' => true]);
        Order::factory()->create([
            'status' => 'Completed', 'completed_at' => '2026-04-10 04:00:00',
            'order_total' => 2000, 'discount_amount' => 50, 'payment_status' => 'Paid',
        ]);
        Expense::factory()->create(['spent_on' => '2026-04-04', 'amount_cents' => 1000]);
        Expense::factory()->create(['spent_on' => '2026-04-05', 'amount_cents' => 10000]);
        Expense::factory()->create(['spent_on' => '2026-04-15', 'amount_cents' => 25025]);
        Expense::factory()->create(['spent_on' => '2026-04-16', 'amount_cents' => 2000]);

        $this->get(route('admin.expenses.index', ['period' => 'monthly', 'date' => '2026-04-10']))
            ->assertOk()->assertSee('period=tracker', false)->assertViewHasAll([
                'summary.sales_cents' => 195000, 'summary.expenses_cents' => 38025, 'summary.profit_cents' => 156975,
            ]);

        $this->get(route('admin.expenses.index', ['period' => 'tracker']))
            ->assertOk()->assertSee('Tracker profit')->assertSee('1 sale excluded for missing amounts')->assertViewHasAll([
                'summary.sales_cents' => 600050, 'summary.expenses_cents' => 35025, 'summary.profit_cents' => 565025,
            ]);
    }

    public function test_tracker_breaks_down_the_entire_snapshot_by_calendar_month_even_on_another_expense_page(): void
    {
        $snapshot = [
            ...self::TRACKER_SNAPSHOT, 'from' => '2025-12-30',
            'monthly_sales_cents' => ['2026-04' => 200025, '2026-03' => 0, '2025-12' => 400025],
        ];
        Storage::fake('local')->put('bellyssimo-tracker.json', json_encode($snapshot, JSON_THROW_ON_ERROR));
        $this->app->instance('env', 'local');
        $this->withSession(['admin.authenticated' => true]);
        Order::factory()->create(['status' => 'Completed', 'payment_status' => 'Paid', 'completed_at' => '2026-03-10 03:00:00']);
        Expense::factory()->create(['spent_on' => '2025-12-29', 'amount_cents' => 800]);
        Expense::factory()->create(['spent_on' => '2025-12-30', 'amount_cents' => 110025]);
        Expense::factory()->count(20)->create(['spent_on' => '2026-01-01', 'amount_cents' => 125]);
        Expense::factory()->create(['spent_on' => '2026-04-15', 'amount_cents' => 210025]);
        Expense::factory()->create(['spent_on' => '2026-04-16', 'amount_cents' => 900]);

        $response = $this->get(route('admin.expenses.index', ['period' => 'tracker', 'page' => 2]));

        $response->assertOk()->assertSee('Monthly breakdown')->assertViewHas('summary.profit_cents', 277500);
        $this->assertSame([
            '2025-12' => [400025, 110025, 290000],
            '2026-01' => [0, 2500, -2500],
            '2026-02' => [0, 0, 0],
            '2026-03' => [0, 0, 0],
            '2026-04' => [200025, 210025, -10000],
        ], array_map(static fn (array $month): array => [
            $month['sales_cents'], $month['expenses_cents'], $month['profit_cents'],
        ], $response->viewData('monthlyBreakdown')));

        $regular = $this->get(route('admin.expenses.index', ['period' => 'monthly', 'date' => '2026-03-10']));
        $regular->assertOk()->assertDontSee('Monthly breakdown');
        $this->assertSame([], $regular->viewData()['monthlyBreakdown'] ?? []);
    }

    #[TestWith([[]])]
    #[TestWith([['monthly_sales_cents' => 'invalid']])]
    #[TestWith([['monthly_sales_cents' => ['2026-4' => 600050]]])]
    #[TestWith([['monthly_sales_cents' => ['2026-04' => '600050']]])]
    #[TestWith([['monthly_sales_cents' => ['2026-03' => -50, '2026-04' => 600100]]])]
    #[TestWith([['monthly_sales_cents' => ['2026-04' => 600049]]])]
    #[TestWith([['monthly_sales_cents' => ['2026-02' => 1, '2026-04' => 600049]]])]
    public function test_missing_or_invalid_monthly_sales_leave_the_tracker_summary_available_without_monthly_rows(array $extra): void
    {
        $snapshot = [...self::TRACKER_SNAPSHOT, 'from' => '2026-03-01', ...$extra];
        Storage::fake('local')->put('bellyssimo-tracker.json', json_encode($snapshot, JSON_THROW_ON_ERROR));
        $this->app->instance('env', 'local');
        Expense::factory()->create(['spent_on' => '2026-04-01', 'amount_cents' => 10050]);

        $response = $this->withSession(['admin.authenticated' => true])
            ->get(route('admin.expenses.index', ['period' => 'tracker']));

        $response->assertOk()->assertSee('Tracker profit')->assertDontSee('Monthly breakdown')->assertViewHasAll([
            'summary.sales_cents' => 600050, 'summary.expenses_cents' => 10050, 'summary.profit_cents' => 590000,
        ]);
        $this->assertSame([], $response->viewData()['monthlyBreakdown'] ?? []);
    }

    public function test_production_tracker_ignores_snapshots_and_reports_completed_sales_and_expenses_through_today_in_manila(): void
    {
        $this->travelTo('2026-04-14 16:30:00 UTC');
        Storage::fake('local')->put('bellyssimo-tracker.json', json_encode(self::TRACKER_SNAPSHOT, JSON_THROW_ON_ERROR));
        $this->app->instance('env', 'production');
        $this->withSession(['admin.authenticated' => true]);
        $completed = Order::factory()->state(['status' => 'Completed', 'payment_status' => 'Paid']);
        $completed->create([
            'completed_at' => '2025-12-31 16:00:00', 'order_total' => 2550, 'discount_amount' => 50,
            'payment_status' => Order::BALANCE_DUE, 'amount_paid' => 1000,
        ]);
        $completed->create(['completed_at' => null, 'preferred_date' => '2026-03-04', 'order_total' => 2000]);
        $completed->create(['completed_at' => '2026-04-15 15:59:59', 'order_total' => 2950, 'discount_amount' => 150]);
        $completed->create(['completed_at' => '2026-04-15 16:00:00', 'preferred_date' => '2026-04-15']);
        $completed->create(['completed_at' => null, 'preferred_date' => '2026-04-16']);
        Order::factory()->create([
            'status' => 'Confirmed', 'preferred_date' => '2025-10-12', 'payment_status' => 'Deposit received', 'amount_paid' => 500,
        ]);
        Expense::factory()->create(['spent_on' => '2025-12-21', 'amount_cents' => 10025]);
        Expense::factory()->create(['spent_on' => '2026-04-15', 'amount_cents' => 75050]);
        Expense::factory()->create(['spent_on' => '2026-04-16', 'amount_cents' => 9000]);

        $this->get(route('admin.expenses.index'))->assertOk()->assertSee('period=tracker', false);
        $response = $this->get(route('admin.expenses.index', ['period' => 'tracker']));

        $response->assertOk()->assertSee('Monthly breakdown')->assertSee('₱6,449.25')
            ->assertDontSee('snapshot of Bellyssimo Tracker')->assertDontSee('In Google Sheets')
            ->assertViewHasAll([
                'summary.sales_cents' => 730000, 'summary.expenses_cents' => 85075, 'summary.profit_cents' => 644925,
                'summary.completed_count' => 3, 'summary.balance_cents' => 150000,
            ]);
        $this->assertSame('2025-12-21', $response->viewData('start')->toDateString());
        $this->assertSame('2026-04-15', $response->viewData('end')->toDateString());
        $this->assertSame([
            '2025-12' => [0, 10025, -10025],
            '2026-01' => [250000, 0, 250000],
            '2026-02' => [0, 0, 0],
            '2026-03' => [200000, 0, 200000],
            '2026-04' => [280000, 75050, 204950],
        ], array_map(static fn (array $month): array => [
            $month['sales_cents'], $month['expenses_cents'], $month['profit_cents'],
        ], $response->viewData('monthlyBreakdown')));
    }

    public function test_tracker_recalculates_profit_and_first_month_after_an_order_is_edited_or_reopened(): void
    {
        $this->travelTo('2026-03-05 04:00:00 UTC');
        Storage::fake('local');
        $this->withSession(['admin.authenticated' => true]);
        $order = Order::factory()->create([
            'status' => 'Completed', 'completed_at' => '2026-01-31 15:59:59',
            'order_total' => 2000, 'payment_status' => Order::BALANCE_DUE, 'amount_paid' => 500,
        ]);
        Expense::factory()->create(['spent_on' => '2026-02-10', 'amount_cents' => 9000]);
        $url = route('admin.expenses.index', ['period' => 'tracker']);

        $this->get($url)->assertOk()->assertViewHasAll([
            'summary.profit_cents' => 191000, 'monthlyBreakdown.2026-01.sales_cents' => 200000,
        ]);
        $order->update(['discount_amount' => 200]);
        $this->get($url)->assertOk()->assertViewHasAll([
            'summary.profit_cents' => 171000, 'summary.balance_cents' => 130000, 'monthlyBreakdown.2026-01.sales_cents' => 180000,
        ]);

        $order->update(['status' => 'Confirmed', 'completed_at' => null, 'payment_status' => 'Deposit received']);
        $response = $this->get($url)->assertOk()->assertViewHasAll([
            'summary.completed_count' => 0, 'summary.balance_cents' => 0, 'summary.profit_cents' => -9000,
        ]);
        $this->assertSame(['2026-02', '2026-03'], array_keys($response->viewData('monthlyBreakdown')));
    }

    #[TestWith([null])]
    #[TestWith([[...self::TRACKER_SNAPSHOT, 'from' => '2026-02-30']])]
    #[TestWith([[...self::TRACKER_SNAPSHOT, 'sales_count' => 0]])]
    #[TestWith([[...self::TRACKER_SNAPSHOT, 'sales_cents' => -1]])]
    #[TestWith([[...self::TRACKER_SNAPSHOT, 'unpriced_count' => -1]])]
    #[TestWith([[...self::TRACKER_SNAPSHOT, 'last_sale' => '2026-04-16']])]
    public function test_local_tracker_falls_back_to_completed_orders_without_a_valid_snapshot(?array $snapshot): void
    {
        $this->travelTo('2026-04-15 04:00:00 UTC');
        $disk = Storage::fake('local');
        if ($snapshot !== null) {
            $disk->put('bellyssimo-tracker.json', json_encode($snapshot, JSON_THROW_ON_ERROR));
        }
        $this->app->instance('env', 'local');
        $this->withSession(['admin.authenticated' => true]);
        Order::factory()->create([
            'status' => 'Completed', 'payment_status' => 'Paid', 'preferred_date' => '2026-04-10',
            'completed_at' => null, 'order_total' => 2550,
        ]);

        $this->get(route('admin.expenses.index'))->assertOk()->assertSee('period=tracker', false);
        $this->get(route('admin.expenses.index', ['period' => 'tracker']))
            ->assertOk()->assertSee('Monthly breakdown')->assertDontSee('snapshot of Bellyssimo Tracker')
            ->assertViewHas('summary.completed_count', 1)->assertViewHas('summary.sales_cents', 255000)
            ->assertViewHas('monthlyBreakdown.2026-04.profit_cents', 255000);
    }
}
