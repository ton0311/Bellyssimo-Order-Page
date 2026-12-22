<?php

namespace Tests\Feature;

use App\Models\Expense;
use App\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class AdminExpenseImportTest extends TestCase
{
    use RefreshDatabase;

    private const SHEET = "Date\tCategory\t Description\tAmount\tNotes\n"
        ."4/16/2026\tMeat\tPork belly\t₱2,650.00\tMarket stall 12\n"
        ."4/15/2026\tProject A\tTrays\t52.25\tFor pickup\n"
        ."4/17/2026\tAds\tFacebook\t90\tPromotion\n"
        ."4/10/2026\t\tGas\t100\tNo category\n"
        ."4/31/2026\tFoil\tBoxes\t42\tBad date\n"
        ."4/16/2026\tMiscellaneous\t  PORK BELLY  \t2650\tRepeated line";

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    public function test_reviewed_categories_keep_the_original_labels_and_repeat_imports_are_flagged(): void
    {
        $this->withSession(['admin.authenticated' => true]);
        $sheet = "Date,Category,Description,Amount,Source Category\n2026-05-01,Transportation,Fuel,120.50,Gas";
        $this->postJson(route('admin.expenses.import.preview'), compact('sheet'))
            ->assertOk()->assertJsonPaths(['rows.0.category' => 'Transportation', 'rows.0.source_category' => 'Gas']);
        $this->postJson(route('admin.expenses.import.store'), [
            'sheet' => $sheet, 'selected' => [2 => 'Transportation'],
        ])->assertCreated();
        $this->assertDatabaseHas('expenses', ['category' => 'Transportation', 'source_category' => 'Gas', 'amount_cents' => 12050]);
        $this->postJson(route('admin.expenses.import.preview'), compact('sheet'))
            ->assertOk()->assertJsonPath('rows.0.duplicate', true);
    }

    public function test_guests_receive_401_for_both_preview_and_import(): void
    {
        $request = ['sheet' => self::SHEET, 'selected' => [2 => 'Ingredients']];

        $this->postJson(route('admin.expenses.import.preview'), $request)->assertUnauthorized();
        $this->postJson(route('admin.expenses.import.store'), $request)->assertUnauthorized();

        $this->assertDatabaseCount('expenses', 0);
    }

    public function test_preview_maps_pasted_sheet_rows_and_flags_issues_without_saving_anything(): void
    {
        $this->withSession(['admin.authenticated' => true]);

        $response = $this->postJson(route('admin.expenses.import.preview'), ['sheet' => self::SHEET]);

        $response->assertOk()->assertJsonCount(6, 'rows')->assertJsonPaths([
            'sheet' => self::SHEET,
            'rows.0.row' => 2, 'rows.0.spent_on' => '2026-04-16',
            'rows.0.source_category' => 'Meat', 'rows.0.category' => 'Ingredients',
            'rows.0.description' => 'Pork belly', 'rows.0.amount_cents' => 265000,
            'rows.0.notes' => 'Market stall 12', 'rows.0.duplicate' => false, 'rows.0.error' => null,
            'rows.1.source_category' => 'Project A', 'rows.1.category' => '', 'rows.1.error' => null,
            'rows.2.category' => 'Marketing', 'rows.3.category' => '', 'rows.3.error' => null,
            'rows.5.row' => 7, 'rows.5.duplicate' => true,
        ])->assertJsonPath('rows.4.error', fn ($error): bool => is_string($error) && $error !== '');
        $this->assertDatabaseCount('expenses', 0);
    }

    public function test_only_selected_rows_and_assigned_categories_affect_expenses_and_profit(): void
    {
        $this->withSession(['admin.authenticated' => true]);
        Order::factory()->create([
            'status' => 'Completed', 'completed_at' => '2026-04-16 05:00:00', 'payment_status' => 'Paid',
            'order_total' => 3000, 'discount_amount' => 50,
        ]);

        $this->postJson(route('admin.expenses.import.store'), [
            'sheet' => self::SHEET, 'selected' => [2 => 'Ingredients', 3 => 'Packaging'],
        ])->assertCreated()->assertJsonPaths(['imported' => 2, 'spent_on' => '2026-04-16']);

        $this->assertDatabaseCount('expenses', 2);
        $this->assertDatabaseHas('expenses', [
            'category' => 'Ingredients', 'source_category' => 'Meat', 'description' => 'Pork belly', 'amount_cents' => 265000,
            'quantity' => null, 'unit_price_cents' => null, 'notes' => 'Market stall 12',
        ]);
        $this->assertDatabaseHas('expenses', [
            'category' => 'Packaging', 'source_category' => 'Project A', 'description' => 'Trays', 'amount_cents' => 5225, 'notes' => 'For pickup',
        ]);
        $this->get(route('admin.expenses.index', ['date' => '2026-04-15']))->assertOk()->assertViewHasAll([
            'summary.sales_cents' => 295000, 'summary.expenses_cents' => 270225, 'summary.profit_cents' => 24775,
        ]);
    }

    public function test_a_missing_description_can_be_completed_in_review_but_an_existing_one_cannot_be_overridden(): void
    {
        $this->withSession(['admin.authenticated' => true]);
        $sheet = "Date,Category,Description,Amount\n4/13/2026,,,50\n4/13/2026,Meat,Pork,120";
        $input = ['sheet' => $sheet, 'selected' => [2 => 'Labor', 3 => 'Ingredients']];

        $this->postJson(route('admin.expenses.import.preview'), ['sheet' => $sheet])
            ->assertOk()->assertJsonPaths(['rows.0.description' => '', 'rows.0.amount_cents' => 5000, 'rows.0.error' => null]);
        $this->postJson(route('admin.expenses.import.store'), $input)
            ->assertUnprocessable()->assertJsonValidationErrors('descriptions');
        $this->assertDatabaseCount('expenses', 0);

        $this->postJson(route('admin.expenses.import.store'), [
            ...$input, 'descriptions' => [2 => 'Kitchen help', 3 => 'Different item'],
        ])->assertCreated()->assertJsonPath('imported', 2);
        $this->assertDatabaseHas('expenses', ['description' => 'Kitchen help', 'category' => 'Labor', 'amount_cents' => 5000]);
        $this->assertDatabaseHas('expenses', ['description' => 'Pork', 'amount_cents' => 12000]);
    }

    public function test_csv_import_respects_day_first_dates_and_recalculates_itemized_totals_to_centavos(): void
    {
        $this->withSession(['admin.authenticated' => true]);
        $input = ['date_order' => 'dmy', 'sheet' => <<<'CSV'
            Date,Category,Description,Qty,Unit Price,Total,Notes
            03/04/2026,Meat,"Pork, trimmed",1.125,310.12,348.89,"Market, stall 5"
            2026-04-01,Foil,Wraps,4,15.75,,Rolls
            CSV];

        $this->postJson(route('admin.expenses.import.preview'), $input)->assertOk()->assertJsonPaths([
            'rows.0.spent_on' => '2026-04-03', 'rows.0.unit_price_cents' => 31012, 'rows.0.amount_cents' => 34889,
            'rows.1.category' => 'Packaging', 'rows.1.amount_cents' => 6300,
        ]);
        $this->postJson(route('admin.expenses.import.store'), [
            ...$input, 'selected' => [2 => 'Ingredients', 3 => 'Packaging'],
        ])->assertCreated()->assertJsonPaths(['imported' => 2, 'spent_on' => '2026-04-03']);

        $this->assertDatabaseHas('expenses', [
            'description' => 'Pork, trimmed', 'notes' => 'Market, stall 5', 'quantity' => 1.125,
            'unit_price_cents' => 31012, 'amount_cents' => 34889,
        ]);
        $this->assertDatabaseHas('expenses', [
            'description' => 'Wraps', 'quantity' => 4, 'unit_price_cents' => 1575, 'amount_cents' => 6300,
        ]);
    }

    public function test_existing_expenses_match_by_date_description_and_amount_and_can_be_left_unselected(): void
    {
        $this->withSession(['admin.authenticated' => true]);
        $existing = Expense::factory()->create([
            'spent_on' => '2026-04-12', 'description' => 'Foil', 'category' => 'Miscellaneous', 'amount_cents' => 3200,
        ]);
        $sheet = <<<'CSV'
            Date,Category,Description,Amount
            2026-04-12,Packaging,  FOIL  ,32
            2026-04-12,Packaging,Foil,32.01
            2026-04-13,Packaging,Foil,32
            CSV;

        $this->postJson(route('admin.expenses.import.preview'), ['sheet' => $sheet])->assertOk()->assertJsonPaths([
            'rows.0.duplicate' => true, 'rows.1.duplicate' => false, 'rows.2.duplicate' => false,
        ]);
        $this->postJson(route('admin.expenses.import.store'), [
            'sheet' => $sheet, 'selected' => [3 => 'Packaging', 4 => 'Packaging'],
        ])->assertCreated()->assertJsonPath('imported', 2);

        $this->assertDatabaseCount('expenses', 3);
        $this->assertDatabaseHas($existing, ['category' => 'Miscellaneous', 'description' => 'Foil']);
    }

    public function test_repeated_confirmation_returns_422_without_saving_other_new_rows_in_the_batch(): void
    {
        $this->withSession(['admin.authenticated' => true]);
        $request = ['sheet' => self::SHEET, 'selected' => [3 => 'Packaging']];
        $this->postJson(route('admin.expenses.import.store'), $request)->assertCreated();

        $this->postJson(route('admin.expenses.import.store'), $request)->assertUnprocessable();
        $this->postJson(route('admin.expenses.import.store'), [
            'sheet' => self::SHEET, 'selected' => [2 => 'Ingredients', 3 => 'Utilities'],
        ])->assertUnprocessable();

        $this->assertDatabaseCount('expenses', 1);
        $this->assertDatabaseHas('expenses', ['description' => 'Trays', 'category' => 'Packaging']);
    }

    public function test_conflicting_itemized_total_is_flagged_and_rejected_on_confirmation(): void
    {
        $this->withSession(['admin.authenticated' => true]);
        $sheet = "Date,Category,Description,Qty,Unit Price,Total\n2026-04-03,Packaging,Boxes,2,20,41";

        $this->postJson(route('admin.expenses.import.preview'), ['sheet' => $sheet])->assertOk()
            ->assertJsonPath('rows.0.error', 'The amount does not match the quantity multiplied by the unit price.');
        $this->postJson(route('admin.expenses.import.store'), [
            'sheet' => $sheet, 'selected' => [2 => 'Packaging'],
        ])->assertUnprocessable();

        $this->assertDatabaseCount('expenses', 0);
    }

    #[TestWith([[]])]
    #[TestWith([[2 => 'Ingredients', 3 => 'Unknown']])]
    #[TestWith([[2 => 'Ingredients', 6 => 'Packaging']])]
    #[TestWith([[2 => 'Ingredients', 7 => 'Ingredients']])]
    #[TestWith([[7 => 'Ingredients']])]
    #[TestWith([[2 => 'Ingredients', 99 => 'Packaging']])]
    public function test_invalid_selections_return_422_without_partial_imports(array $selected): void
    {
        $this->withSession(['admin.authenticated' => true])
            ->postJson(route('admin.expenses.import.store'), ['sheet' => self::SHEET, 'selected' => $selected])
            ->assertUnprocessable()->assertJsonStructure(['errors']);

        $this->assertDatabaseCount('expenses', 0);
    }

    #[TestWith([[], 'sheet'])]
    #[TestWith([['sheet' => 'Description,Amount'], 'sheet'])]
    #[TestWith([['sheet' => self::SHEET, 'date_order' => 'ymd'], 'date_order'])]
    public function test_malformed_sheet_inputs_return_422_on_both_endpoints(array $input, string $field): void
    {
        $this->withSession(['admin.authenticated' => true]);

        $this->postJson(route('admin.expenses.import.preview'), $input)
            ->assertUnprocessable()->assertJsonValidationErrors($field);
        $this->postJson(route('admin.expenses.import.store'), [...$input, 'selected' => [2 => 'Packaging']])
            ->assertUnprocessable()->assertJsonValidationErrors($field);

        $this->assertDatabaseCount('expenses', 0);
    }
}
