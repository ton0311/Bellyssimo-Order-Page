<?php

namespace Tests\Feature;

use App\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class AdminHistoricalSaleImportTest extends TestCase
{
    use RefreshDatabase;

    private const HEADER = "Date,Customer,Product,Qty,Unit Price,Total Sales,Notes\n";

    private const SALES = <<<'CSV'
07/06/2025,Buyer A,5kg,1,"₱2,950","2,950.00",
2025-07-06,BUYER A,5kg,1,2950,2950,
2025-10-04,Buyer B,5kg,,,,
2025-10-23,Buyer C,3kg,1,2000,2000,
2025-10-23,Buyer D,4kg,2,2550,5100,
2025-10-24,"Buyer, E",4kg,1,2550.50,2550.50,
CSV;

    private function preview(string $rows = self::SALES): TestResponse
    {
        return $this->withSession(['admin.authenticated' => true])
            ->post(route('admin.historical-sales.preview'), [
                'sheet' => UploadedFile::fake()->createWithContent('Sales.csv', self::HEADER.$rows),
            ])->assertOk();
    }

    public function test_all_sales_routes_require_admin_access(): void
    {
        $this->get(route('admin.historical-sales.index'))->assertRedirect(route('admin.login'));
        $this->postJson(route('admin.historical-sales.preview'))->assertUnauthorized();
        $this->postJson(route('admin.historical-sales.store'))->assertUnauthorized();
        $this->withSession(['admin.authenticated' => true])->get(route('admin.historical-sales.index'))
            ->assertOk()->assertSee('Preview sales');
    }

    public function test_import_preserves_approved_repeats_and_skips_website_matches_without_creating_orders_or_mailing(): void
    {
        Order::factory()->create([
            'customer_name' => 'Buyer C', 'preferred_date' => '2025-10-23', 'status' => 'Completed',
            'completed_at' => '2025-10-24 10:00:00', 'order_total' => 2050,
        ]);
        Mail::fake();
        Queue::fake();
        $preview = $this->preview()->assertSee('Include row 3')->assertSee('2 of 6 selected');
        $this->assertSame(['ready', 'review', 'invalid', 'review', 'review', 'ready'], array_column($preview->viewData('rows'), 'state'));
        $this->assertDatabaseCount('historical_sales', 0);
        $token = $preview->viewData('token');
        $this->assertStringNotContainsString('Buyer', json_encode(Cache::get('sales-preview:'.$token)));
        $payload = ['token' => $token, 'selected' => ['2', '3', '6', '7'], 'amount_cents' => 1];
        $this->post(route('admin.historical-sales.store'), $payload)
            ->assertRedirect(route('admin.expenses.index', ['period' => 'tracker']))
            ->assertSessionHas('historical_import', 'Imported 4 past sales totaling ₱13,550.50.');
        $this->assertDatabaseCount('historical_sales', 4);
        $this->assertDatabaseHas('historical_sales', ['source_row' => 6, 'quantity' => 2, 'amount_cents' => 510000]);
        $this->assertDatabaseMissing('historical_sales', ['source_row' => 5]);
        $this->assertDatabaseCount('orders', 1);
        Mail::assertNothingOutgoing();
        Queue::assertNothingPushed();
        $this->post(route('admin.historical-sales.store'), $payload)->assertSessionHasErrors('sheet');
        $repeat = $this->preview();
        $this->assertSame(['duplicate', 'duplicate', 'invalid', 'review', 'duplicate', 'duplicate'], array_column($repeat->viewData('rows'), 'state'));
        $this->post(route('admin.historical-sales.store'), ['token' => $repeat->viewData('token'), 'selected' => [3, 5]])
            ->assertSessionHasErrors('selected');
        $this->assertDatabaseCount('historical_sales', 4);
    }

    public function test_bad_sales_and_changes_since_review_are_rejected_as_a_batch(): void
    {
        $preview = $this->preview(<<<'CSV'
2025-02-29,First,5kg,1,2000,2000,
2025-03-10,Second,5kg,2,2000,2000,
2025-03-10,Third,4kg,1,2550,2550,
2025-03-10,Fourth,4kg,1,-50,-50,
2999-12-10,Future,4kg,1,2550,2550,
CSV);
        $this->assertSame(['invalid', 'invalid', 'ready', 'invalid', 'invalid'], array_column($preview->viewData('rows'), 'state'));
        $token = $preview->viewData('token');
        $this->post(route('admin.historical-sales.store'), ['token' => $token, 'selected' => [4, 4]])->assertSessionHasErrors('selected.0');
        foreach ([[4, 2], [4, 90]] as $selected) {
            $this->post(route('admin.historical-sales.store'), compact('token', 'selected'))->assertSessionHasErrors('selected');
        }
        Order::factory()->create(['preferred_date' => '2025-03-10', 'status' => 'Confirmed']);
        $this->post(route('admin.historical-sales.store'), ['token' => $token, 'selected' => [4]])->assertSessionHasErrors('selected');
        $this->assertDatabaseCount('historical_sales', 0);
    }

    public function test_shared_host_installs_only_the_history_table_on_confirmed_import(): void
    {
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        Schema::drop('historical_sales');
        DB::table('migrations')->where('migration', '2026_12_22_142201_create_historical_sales_table')->delete();
        $this->withSession(['admin.authenticated' => true])->get(route('admin.expenses.index', ['period' => 'tracker']))
            ->assertOk()->assertSee('Import past sales');
        $preview = $this->preview();
        $this->assertFalse(Schema::hasTable('historical_sales'));
        $this->post(route('admin.historical-sales.store'), ['token' => $preview->viewData('token'), 'selected' => [2]])
            ->assertSessionHasNoErrors()->assertRedirect(route('admin.expenses.index', ['period' => 'tracker']));
        $this->assertDatabaseCount('historical_sales', 1);
        $this->assertDatabaseHas('migrations', ['migration' => '2026_12_22_142201_create_historical_sales_table']);
    }
}
