<?php

namespace App\Services;

use App\Models\Expense;
use App\Models\Order;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;

class ExpenseReport
{
    public function ready(): bool
    {
        return Schema::hasColumn('expenses', 'source_category');
    }

    /** @return array{from: string, to: string, last_sale: string, sales_cents: int, sales_count: int, unpriced_count: int, monthly_sales_cents?: array<string, int>}|null */
    public function localTrackerSnapshot(): ?array
    {
        if (! app()->environment('local')) {
            return null;
        }

        $snapshot = Storage::disk('local')->json('bellyssimo-tracker.json');
        if (! is_array($snapshot)) {
            return null;
        }

        $validator = Validator::make($snapshot, [
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'last_sale' => ['required', 'date_format:Y-m-d', 'after_or_equal:from', 'before_or_equal:to'],
            'sales_cents' => ['required', 'integer:strict', 'min:1'],
            'sales_count' => ['required', 'integer:strict', 'min:1'],
            'unpriced_count' => ['required', 'integer:strict', 'min:0'],
        ]);

        if ($validator->fails()) {
            return null;
        }

        $tracker = $validator->validated();
        $sales = $snapshot['monthly_sales_cents'] ?? null;
        if (! is_array($sales)) {
            return $tracker;
        }

        $first = substr($tracker['from'], 0, 7);
        $last = substr($tracker['to'], 0, 7);
        $lastSale = substr($tracker['last_sale'], 0, 7);
        foreach ($sales as $month => $cents) {
            if (! is_string($month) || ! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D', $month)
                || $month < $first || $month > $last || ! is_int($cents) || $cents < 0
                || ($month > $lastSale && $cents > 0)) {
                return $tracker;
            }
        }

        if (($sales[$lastSale] ?? 0) > 0 && array_sum($sales) === $tracker['sales_cents']) {
            $tracker['monthly_sales_cents'] = $sales;
        }

        return $tracker;
    }

    /**
     * @param  array<string, int>  $monthlySales  Sales in cents by Philippine calendar month.
     * @return array<string, array{start: CarbonImmutable, end: CarbonImmutable, sales_cents: int, expenses_cents: int, profit_cents: int, margin_percent: float|null}>
     */
    public function trackerMonths(CarbonImmutable $start, CarbonImmutable $end, array $monthlySales): array
    {
        $expenses = $this->expensesBetween($start, $end)->toBase()
            ->selectRaw('SUBSTR(spent_on, 1, 7) AS expense_month, SUM(amount_cents) AS total_cents')
            ->groupBy('expense_month')
            ->pluck('total_cents', 'expense_month');

        $months = [];
        for ($month = $start->startOfMonth(); $month <= $end; $month = $month->addMonth()) {
            $key = $month->format('Y-m');
            $months[$key] = [
                'start' => max($start, $month),
                'end' => min($end, $month->endOfMonth()),
                ...$this->profitSummary($monthlySales[$key] ?? 0, (int) ($expenses[$key] ?? 0)),
            ];
        }

        return $months;
    }

    /** @return Builder<Expense> */
    public function expensesBetween(CarbonImmutable $start, CarbonImmutable $end): Builder
    {
        return Expense::query()
            ->where('spent_on', '>=', $start->toDateString())
            ->where('spent_on', '<', $end->addDay()->toDateString());
    }

    /**
     * Dates are inclusive Philippine calendar dates. The expense page can reuse
     * its category totals instead of querying the same expenses twice.
     *
     * @return array{sales_cents: int, expenses_cents: int, profit_cents: int, balance_cents: int, completed_count: int, historical_count: int, historical_cents: int, margin_percent: float|null}
     */
    public function summary(CarbonImmutable $start, CarbonImmutable $end, ?int $expensesCents = null): array
    {
        $orders = $this->completedSales($start, $end)->first();
        $history = $this->historicalSales($start, $end)?->first();
        $historicalCents = (int) ($history->historical_cents ?? 0);
        $expensesCents ??= (int) $this->expensesBetween($start, $end)->sum('amount_cents');

        return [
            ...$this->profitSummary((int) $orders->sales * 100 + $historicalCents, $expensesCents),
            'balance_cents' => (int) $orders->balance * 100,
            'completed_count' => (int) $orders->completed_count,
            'historical_count' => (int) ($history->historical_count ?? 0),
            'historical_cents' => $historicalCents,
        ];
    }

    /**
     * Group the same completed orders used in Reports. Convert UTC timestamps
     * before grouping. Legacy preferred dates and imported sale dates are local.
     *
     * @return array{start: CarbonImmutable, monthly_sales_cents: array<string, int>, balance_cents: int, completed_count: int, historical_count: int, historical_cents: int}
     */
    public function orderTracker(CarbonImmutable $today): array
    {
        $orders = $this->completedSales(null, $today);
        $localDay = $orders->getConnection()->getDriverName() === 'sqlite'
            ? "COALESCE(DATE(completed_at, '+8 hours'), preferred_date)"
            : 'COALESCE(DATE(DATE_ADD(completed_at, INTERVAL 8 HOUR)), preferred_date)';
        $months = $orders->selectRaw("SUBSTR({$localDay}, 1, 7) AS sales_month, MIN({$localDay}) AS first_day")
            ->groupBy('sales_month')
            ->get();
        $history = $this->historicalSales(null, $today)
            ?->selectRaw('SUBSTR(sold_on, 1, 7) AS sales_month, MIN(sold_on) AS first_day')
            ->groupBy('sales_month')
            ->get() ?? collect();

        $monthlySales = $months->mapWithKeys(fn (object $month): array => [$month->sales_month => (int) $month->sales * 100])->all();
        foreach ($history as $month) {
            $key = $month->sales_month;
            $monthlySales[$key] = ($monthlySales[$key] ?? 0) + (int) $month->historical_cents;
        }

        $firstExpense = Expense::query()->where('spent_on', '<', $today->addDay()->toDateString())->min('spent_on');
        $first = collect([$firstExpense, $months->min('first_day'), $history->min('first_day')])->filter()->min();

        return [
            'start' => $first ? CarbonImmutable::parse($first, 'Asia/Manila')->startOfDay() : $today->startOfMonth(),
            'monthly_sales_cents' => $monthlySales,
            'balance_cents' => (int) $months->sum('balance') * 100,
            'completed_count' => (int) $months->sum('completed_count'),
            'historical_count' => (int) $history->sum('historical_count'),
            'historical_cents' => (int) $history->sum('historical_cents'),
        ];
    }

    private function historicalSales(?CarbonImmutable $start, CarbonImmutable $end): ?QueryBuilder
    {
        if (! Schema::hasTable('historical_sales')) {
            return null;
        }

        return DB::table('historical_sales')
            ->when($start, fn (QueryBuilder $sales) => $sales->where('sold_on', '>=', $start->toDateString()))
            ->where('sold_on', '<', $end->addDay()->toDateString())
            ->selectRaw('COUNT(*) AS historical_count, SUM(amount_cents) AS historical_cents');
    }

    private function completedSales(?CarbonImmutable $start, CarbonImmutable $end): QueryBuilder
    {
        $start = $start?->startOfDay();
        $until = $end->addDay()->startOfDay();

        return Order::query()
            ->where('status', 'Completed')
            ->where(function (Builder $orders) use ($start, $until): void {
                $orders->where('completed_at', '<', $until->utc())
                    ->when($start, fn (Builder $dated) => $dated->where('completed_at', '>=', $start->utc()))
                    ->orWhere(function (Builder $legacy) use ($start, $until): void {
                        $legacy->whereNull('completed_at')
                            ->when($start, fn (Builder $dated) => $dated->where('preferred_date', '>=', $start->toDateString()))
                            ->where('preferred_date', '<', $until->toDateString());
                    });
            })
            ->toBase()
            ->selectRaw('COUNT(*) AS completed_count')
            ->selectRaw('SUM(order_total - discount_amount) AS sales')
            ->selectRaw(
                'SUM(CASE WHEN payment_status = ? AND order_total > discount_amount + amount_paid THEN order_total - discount_amount - amount_paid ELSE 0 END) AS balance',
                [Order::BALANCE_DUE],
            );
    }

    /** @return array{sales_cents: int, expenses_cents: int, profit_cents: int, margin_percent: float|null} */
    public function profitSummary(int $salesCents, int $expensesCents, int $precision = 1): array
    {
        $profitCents = $salesCents - $expensesCents;

        return [
            'sales_cents' => $salesCents,
            'expenses_cents' => $expensesCents,
            'profit_cents' => $profitCents,
            'margin_percent' => $salesCents > 0 ? round($profitCents / $salesCents * 100, $precision) : null,
        ];
    }
}
