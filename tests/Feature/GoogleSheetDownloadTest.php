<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class GoogleSheetDownloadTest extends TestCase
{
    use RefreshDatabase;

    private const DOCUMENT = 'https://docs.google.com/spreadsheets/d/example_sheet-12345';

    private const EXPORT = self::DOCUMENT.'/export?format=csv';

    private const CSV = "Date,Category,Description,Amount\n2026-04-03,Meat,Pork belly,740";

    private const PRIVATE_SHEET_HELP = 'This tab could not be read by link. Keep the sheet private and paste the cells including the header, or choose its CSV file.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withSession(['admin.authenticated' => true]);
        Http::preventStrayRequests();
    }

    #[TestWith([self::DOCUMENT.'/edit?usp=sharing&gid=483#range=B4', '&gid=483'])]
    #[TestWith([self::DOCUMENT.'/edit?usp=sharing#gid=0', '&gid=0'])]
    #[TestWith([self::DOCUMENT.'/edit?gid=21#gid=72', '&gid=72'])]
    #[TestWith(['https://docs.google.com/spreadsheets/u/2/d/example_sheet-12345/view#gid=672916', '&gid=672916'])]
    #[TestWith([self::DOCUMENT.'/edit?usp=sharing', ''])]
    public function test_preview_requests_the_csv_export_of_only_the_selected_tab(string $link, string $tab): void
    {
        $export = self::EXPORT.$tab;
        Http::fake([$export => Http::response(self::CSV, 200, ['Content-Type' => 'text/csv; charset=UTF-8'])]);

        $this->postJson(route('admin.expenses.import.preview'), ['sheet' => $link])
            ->assertOk()->assertJsonPaths(['sheet' => self::CSV, 'rows.0.amount_cents' => 74000]);

        Http::assertSentInOrder([$export]);
        $this->assertDatabaseCount('expenses', 0);
    }

    public function test_google_redirect_previews_the_sheet_and_confirmation_keeps_the_original_row_numbers_without_refetching(): void
    {
        $download = 'https://doc-02-sheets.googleusercontent.com/export?tab=4';
        $csv = "\n".self::CSV."\n2026-04-04,Foil,Boxes,80";
        Http::fake([
            self::EXPORT => Http::response('', 302, ['Location' => $download]),
            $download => Http::response($csv, 200, ['Content-Type' => 'text/csv']),
        ]);

        $preview = $this->postJson(route('admin.expenses.import.preview'), ['sheet' => self::DOCUMENT.'/edit'])
            ->assertOk()->assertJsonPaths(['sheet' => $csv, 'rows.0.row' => 3, 'rows.1.row' => 4]);
        $this->assertDatabaseCount('expenses', 0);

        $this->postJson(route('admin.expenses.import.store'), [
            'sheet' => $preview->json('sheet'),
            'selected' => [$preview->json('rows.0.row') => 'Ingredients'],
        ])->assertCreated()->assertJsonPaths(['imported' => 1, 'spent_on' => '2026-04-03']);

        Http::assertSentInOrder([self::EXPORT, $download]);
        $this->assertDatabaseCount('expenses', 1);
        $this->assertDatabaseHas('expenses', ['description' => 'Pork belly', 'amount_cents' => 74000]);
    }

    #[TestWith(['https://example.com/spreadsheets/d/example_sheet-12345/edit'])]
    #[TestWith(['http://docs.google.com/spreadsheets/d/example_sheet-12345/edit'])]
    #[TestWith(['https://docs.google.com/document/d/example_sheet-12345/edit'])]
    #[TestWith([self::DOCUMENT.'/edit#gid=not-a-number'])]
    public function test_unsupported_links_return_422_before_any_download(string $link): void
    {
        Http::fake([]);

        $this->postJson(route('admin.expenses.import.preview'), ['sheet' => $link])
            ->assertUnprocessable()->assertJsonValidationErrors('sheet');

        Http::assertNothingSent();
    }

    #[TestWith(['https://accounts.google.com/ServiceLogin'])]
    #[TestWith(['http://doc-02-sheets.googleusercontent.com/export'])]
    #[TestWith(['https://doc-02-sheets.googleusercontent.com.example.com/export'])]
    public function test_unsupported_redirects_return_422_and_offer_private_paste_without_following_the_link(string $location): void
    {
        Http::fake([self::EXPORT => Http::response('', 302, ['Location' => $location])]);

        $this->postJson(route('admin.expenses.import.preview'), ['sheet' => self::DOCUMENT])
            ->assertUnprocessable()->assertJsonValidationErrors(['sheet' => self::PRIVATE_SHEET_HELP]);

        Http::assertSentInOrder([self::EXPORT]);
    }

    #[TestWith([200, 'text/html'])]
    #[TestWith([403, 'text/csv'])]
    public function test_non_csv_or_forbidden_responses_return_422_with_private_paste_instructions(int $status, string $contentType): void
    {
        Http::fake([self::EXPORT => Http::response(self::CSV, $status, ['Content-Type' => $contentType])]);

        $this->postJson(route('admin.expenses.import.preview'), ['sheet' => self::DOCUMENT])
            ->assertUnprocessable()->assertJsonValidationErrors(['sheet' => self::PRIVATE_SHEET_HELP]);

        Http::assertSentInOrder([self::EXPORT]);
    }

    public function test_csv_over_one_megabyte_returns_422_instead_of_a_partial_preview(): void
    {
        $csv = self::CSV."\n".str_repeat(' ', 1_048_576);
        Http::fake([self::EXPORT => Http::response($csv, 200, ['Content-Type' => 'text/csv'])]);

        $this->postJson(route('admin.expenses.import.preview'), ['sheet' => self::DOCUMENT])
            ->assertUnprocessable()->assertJsonValidationErrors(['sheet' => 'Copy a smaller range of rows, up to 1 MB at a time.']);

        Http::assertSentInOrder([self::EXPORT]);
    }

    public function test_confirming_a_url_instead_of_the_previewed_cells_returns_422_without_downloading(): void
    {
        Http::fake([]);

        $this->postJson(route('admin.expenses.import.store'), [
            'sheet' => self::DOCUMENT.'/edit', 'selected' => [2 => 'Ingredients'],
        ])->assertUnprocessable()->assertJsonValidationErrors('sheet');

        Http::assertNothingSent();
        $this->assertDatabaseCount('expenses', 0);
    }
}
