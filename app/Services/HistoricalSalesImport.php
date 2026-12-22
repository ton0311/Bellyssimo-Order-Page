<?php

namespace App\Services;

use App\Models\Order;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class HistoricalSalesImport
{
    private const FIELDS = ['source_row', 'sold_on', 'product', 'quantity', 'amount_cents', 'fingerprint'];

    public function __construct(private readonly ExpenseSheetParser $parser) {}

    /** @return array<int, array<string, mixed>> */
    public function preview(string $sheet): array
    {
        if (! mb_check_encoding($sheet, 'UTF-8') || str_contains($sheet, "\0")) {
            throw ValidationException::withMessages(['sheet' => 'Choose a UTF-8 CSV file.']);
        }

        $today = now('Asia/Manila')->toDateString();
        $rows = [];
        $occurrences = [];
        foreach ($this->parser->records($sheet) as $index => $cells) {
            $number = $index + 1;
            if ($index === 0) {
                $header = array_map('strtolower', $cells);
                if (array_slice($header, 0, 6) !== ['date', 'customer', 'product', 'qty', 'unit price', 'total sales']
                    || ! in_array(array_slice($header, 6), [[], ['notes']], true)) {
                    throw ValidationException::withMessages(['sheet' => 'Use the Sales tab with Date, Customer, Product, Qty, Unit Price and Total Sales in that order.']);
                }

                continue;
            }
            if (! array_filter($cells, fn (string $cell): bool => $cell !== '')) {
                continue;
            }
            if (count($rows) >= 500) {
                throw ValidationException::withMessages(['sheet' => 'Preview up to 500 sales at a time.']);
            }

            [$date, $customer, $product, $quantity, $unit, $total] = array_pad($cells, 6, '');
            $day = $this->parser->date($date, 'mdy');
            $cents = $this->cents($total);
            $unitCents = $this->cents($unit);
            $error = match (true) {
                count($cells) > count($header) => 'Check the columns',
                ! $day || $day < '1000-01-01' || $day > $today => 'Check the sale date',
                blank($customer) || blank($product) || mb_strlen($product) > 100 => 'Check customer and product',
                ! preg_match('/^[1-9][0-9]{0,4}$/D', $quantity) || ! $unitCents || ! $cents => 'Missing or invalid quantity or price',
                $unitCents * (int) $quantity !== $cents => 'Total differs from quantity × price',
                default => null,
            };

            $rows[$number] = [
                'source_row' => $number, 'sold_on' => $day ?? $date, 'customer' => $customer,
                'product' => $product, 'quantity' => (int) $quantity, 'amount_cents' => $cents,
                'state' => 'invalid', 'reason' => $error,
            ];
            if ($error !== null) {
                continue;
            }

            // Distinguish identical units sold separately, even after sorting the sheet.
            $key = json_encode([$day, Str::lower(Str::squish($customer)), Str::lower(Str::squish($product)), (int) $quantity, $cents], JSON_THROW_ON_ERROR);
            $ordinal = $occurrences[$key] = ($occurrences[$key] ?? 0) + 1;
            $rows[$number]['fingerprint'] = hash('sha256', $key.'|'.$ordinal);
            $rows[$number]['state'] = $ordinal > 1 ? 'review' : 'ready';
            $rows[$number]['reason'] = $ordinal > 1 ? 'Repeated sale in sheet' : null;
        }
        if (! $rows) {
            throw ValidationException::withMessages(['sheet' => 'Include a header and at least one sale.']);
        }

        return $this->checkExisting($rows);
    }

    private function cents(string $value): ?int
    {
        if (! preg_match('/^(?:PHP\h*|₱\h*)?([0-9]{1,7}|[0-9]{1,3}(?:,[0-9]{3}){1,2})(?:\.([0-9]{1,2}))?$/iuD', $value, $parts)) {
            return null;
        }
        $amount = (int) str_replace(',', '', $parts[1]) * 100 + (int) str_pad($parts[2] ?? '', 2, '0');

        return $amount <= 999999999 ? $amount : null;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, array<string, mixed>>
     */
    private function checkExisting(array $rows): array
    {
        $dates = array_unique(array_column(array_filter($rows, fn (array $row): bool => isset($row['fingerprint'])), 'sold_on'));
        $orders = Order::query()->whereIn(DB::raw('DATE(preferred_date)'), $dates)
            ->whereNotIn('status', ['Declined', 'Cancelled'])
            ->get(['preferred_date', 'customer_name'])
            ->groupBy(fn (Order $order): string => $order->preferred_date->toDateString());
        $recorded = Schema::hasTable('historical_sales')
            ? DB::table('historical_sales')->whereIn('sold_on', $dates)->pluck('sold_on', 'fingerprint')->all()
            : [];
        $importedDates = array_flip($recorded);

        foreach ($rows as $number => $row) {
            if (! isset($row['fingerprint'])) {
                continue;
            }
            $date = $row['sold_on'];
            if (isset($recorded[$row['fingerprint']])) {
                $rows[$number]['state'] = 'duplicate';
                $rows[$number]['reason'] = 'Already imported';
            } elseif ($orders->has($date) || isset($importedDates[$date])) {
                $rows[$number]['state'] = 'review';
                $rows[$number]['reason'] = $orders->has($date)
                    ? 'Order on this date for '.$orders[$date]->pluck('customer_name')->unique()->join(', ')
                    : 'Other sales imported on this date';
            }
        }

        return $rows;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @param  list<int|string>  $selected
     */
    public function store(array $rows, array $selected): int
    {
        return Cache::lock('historical-sales-import', 120)->block(5, function () use ($rows, $selected): int {
            $review = $this->checkExisting(Arr::only($rows, $selected));
            $sales = [];
            $now = now();
            foreach ($selected as $number) {
                $row = $review[$number] ?? null;
                if (! $row || ! in_array($row['state'], ['ready', 'review'], true) || $row['state'] !== $rows[$number]['state']) {
                    throw ValidationException::withMessages(['selected' => 'A sale is invalid, already recorded or needs another review. Preview the sheet again. No sales were saved.']);
                }
                $sales[] = [...Arr::only($row, self::FIELDS), 'created_at' => $now, 'updated_at' => $now];
            }

            // Shared hosting deploys the files first. Only install this specific table.
            if (! Schema::hasTable('historical_sales')) {
                app('migrator')->run([database_path('migrations/2026_12_22_142201_create_historical_sales_table.php')]);
            }
            DB::transaction(function () use ($sales): void {
                foreach (array_chunk($sales, 100) as $batch) {
                    DB::table('historical_sales')->insert($batch);
                }
            });

            return array_sum(array_column($sales, 'amount_cents'));
        });
    }
}
