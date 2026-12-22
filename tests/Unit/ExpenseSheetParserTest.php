<?php

namespace Tests\Unit;

use App\Services\ExpenseSheetParser;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class ExpenseSheetParserTest extends TestCase
{
    public function test_pasted_rows_preserve_empty_cells_zeroes_and_original_sheet_numbers(): void
    {
        $text = "\u{FEFF}Date\tCategory\t Description\tAmount\tNotes\r\n"
            ."4/15/2026\t meat & fish \tPork belly\t₱1,240.50\t0\r\n"
            ."\t\t \t\t\r\n"
            ."\tPackaging\tBoxes\t0\t";

        $rows = (new ExpenseSheetParser)->parse($text);

        $this->assertCount(2, $rows);
        $this->assertSame([
            'row' => 2,
            'input' => [
                'spent_on' => '2026-04-15', 'category' => 'meat & fish', 'description' => 'Pork belly',
                'mode' => 'total', 'amount' => '1240.50', 'quantity' => '', 'unit_price' => '', 'notes' => '0',
            ],
            'error' => null,
        ], $rows[0]);
        $this->assertSame(4, $rows[1]['row']);
        $this->assertSame('Packaging', $rows[1]['input']['category']);
        $this->assertSame('0', $rows[1]['input']['amount']);
        $this->assertSame('', $rows[1]['input']['notes']);
        $this->assertNotNull($rows[1]['error']);
    }

    public function test_csv_preserves_quoted_multiline_text_and_both_the_unit_price_and_supplied_total(): void
    {
        $sheet = <<<'CSV'
        ITEM,Category,Expense Date,Qty,UNIT PRICE,Total,Notes,Vendor
        "Spicy, ""large""",Ingredients,"April 15, 2026",1.250,"PHP 1,020.80","1,276.00","Market
        Stall 5",Supplier
        Trays,Packaging,2026-03-01,,,₱150,,Shop
        CSV;

        $rows = (new ExpenseSheetParser)->parse(str_replace("\n", "\r\n", $sheet));

        $this->assertSame([
            'spent_on' => '2026-04-15', 'category' => 'Ingredients', 'description' => 'Spicy, "large"',
            'mode' => 'itemized', 'amount' => '1276.00', 'quantity' => '1.250', 'unit_price' => '1020.80',
            'notes' => "Market\nStall 5",
        ], $rows[0]['input']);
        $this->assertSame([null, null], array_column($rows, 'error'));
        $this->assertSame(3, $rows[1]['row']);
        $this->assertSame('total', $rows[1]['input']['mode']);
        $this->assertSame('150', $rows[1]['input']['amount']);
    }

    public function test_tab_separated_quantity_and_unit_price_work_without_a_total_column(): void
    {
        $sheet = "Spent on\tCategory\tDescription\tQuantity\tUnit price\n"
            ."15 Apr 2026\tPacking\t\"Box\twith lid\"\t1,000\tphp\u{a0}2.99";

        $row = (new ExpenseSheetParser)->parse($sheet)[0];

        $this->assertNull($row['error']);
        $this->assertSame('2026-04-15', $row['input']['spent_on']);
        $this->assertSame("Box\twith lid", $row['input']['description']);
        $this->assertSame('1000', $row['input']['quantity']);
        $this->assertSame('2.99', $row['input']['unit_price']);
        $this->assertSame('', $row['input']['amount']);
    }

    public function test_omitted_trailing_notes_and_extra_blank_cells_are_safe_but_extra_data_is_flagged(): void
    {
        $sheet = "Date\tCategory\tItem\tAmount\tNotes\n"
            ."4/15/2026\tPackaging\tFoil\t125\n"
            ."4/16/2026\tPackaging\tBoxes\t100\tStock\t\t\n"
            ."4/17/2026\tPackaging\tTrays\t80\tStock\t0";

        $rows = (new ExpenseSheetParser)->parse($sheet);

        $this->assertNull($rows[0]['error']);
        $this->assertSame('', $rows[0]['input']['notes']);
        $this->assertNull($rows[1]['error']);
        $this->assertSame('Stock', $rows[1]['input']['notes']);
        $this->assertNotNull($rows[2]['error']);
    }

    public function test_itemized_rows_with_an_incomplete_price_do_not_become_flat_expenses(): void
    {
        $sheet = "Date,Category,Item,Amount,Quantity,Unit price\n"
            ."4/15/2026,Packaging,Trays,50,2\n"
            ."4/15/2026,Packaging,Boxes,50,,25.00\n"
            ."4/15/2026,Packaging,Boxes,50,1.0001,25.00\n"
            .'4/15/2026,Packaging,Foil,50';

        $rows = (new ExpenseSheetParser)->parse($sheet);

        $this->assertNotNull($rows[0]['error']);
        $this->assertNotNull($rows[1]['error']);
        $this->assertNotNull($rows[2]['error']);
        $this->assertNull($rows[3]['error']);
        $this->assertSame('total', $rows[3]['input']['mode']);
    }

    #[TestWith(['03/04/2026', 'mdy', '2026-03-04'])]
    #[TestWith(['03/04/2026', 'dmy', '2026-04-03'])]
    #[TestWith(['2024-02-29', 'dmy', '2024-02-29'])]
    public function test_dates_follow_the_selected_order(string $date, string $order, string $expected): void
    {
        $sheet = "Date,Category,Description,Amount\n$date,Utilities,Gas,10";

        $row = (new ExpenseSheetParser)->parse($sheet, $order)[0];

        $this->assertNull($row['error']);
        $this->assertSame($expected, $row['input']['spent_on']);
    }

    #[TestWith(['2/29/2026,Food,Meat,100'])]
    #[TestWith(['15/4/2026,Food,Meat,100'])]
    #[TestWith(['2026-04-31,Food,Meat,100'])]
    #[TestWith(['February 30 2026,Food,Meat,100'])]
    #[TestWith(['4/5/26,Food,Meat,100'])]
    #[TestWith(['4/15/2026,Food,Meat,"12,00"'])]
    #[TestWith(['4/15/2026,Food,Meat,1.234'])]
    #[TestWith(['4/15/2026,Food,Meat,1e3'])]
    #[TestWith(['4/15/2026,Food,Meat,=A1'])]
    #[TestWith(['4/15/2026,Food,Meat,1,234'])]
    #[TestWith(['0'])]
    public function test_invalid_rows_remain_in_the_preview_with_an_error(string $row): void
    {
        $sheet = "Date,Category,Description,Amount\n$row\n2026-04-15,Utilities,Gas,90";

        $rows = (new ExpenseSheetParser)->parse($sheet);

        $this->assertNotNull($rows[0]['error']);
        $this->assertSame(3, $rows[1]['row']);
        $this->assertNull($rows[1]['error']);
    }

    #[TestWith([''])]
    #[TestWith(["Date,Category,Item,Amount\n,,,"])]
    #[TestWith(["Date,Category,Item,Qty\n4/15/2026,Food,Pork,2"])]
    #[TestWith(["Date,Item,Amount\n4/15/2026,Pork,100"])]
    #[TestWith(["Date,Category,Item,Amount,Total\n4/15/2026,Food,Pork,100,10"])]
    #[TestWith(["Date,Category,Item,Amount\n4/15/2026,Food,\"Pork,100"])]
    #[TestWith(["Date,Category,Item,Amount\n4/15/2026,Food,\"Pork\"extra,100"])]
    #[TestWith(["Date,Category,Item,Amount\n4/15/2026,Food,Po\"rk,100"])]
    public function test_rejects_invalid_headers_empty_sheets_and_malformed_quotes(string $sheet): void
    {
        try {
            (new ExpenseSheetParser)->parse($sheet);
            $this->fail('A sheet validation error was expected.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('sheet', $error->errors());
        }
    }

    public function test_allows_one_thousand_entries_and_rejects_more_without_truncating(): void
    {
        $entry = "4/15/2026,Food,Pork,100\n";
        $sheet = "Date,Category,Item,Amount\n".str_repeat($entry, 1000);
        $parser = new ExpenseSheetParser;

        $this->assertCount(1000, $parser->parse($sheet));
        $this->expectException(ValidationException::class);
        $parser->parse($sheet.$entry);
    }
}
