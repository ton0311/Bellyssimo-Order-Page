<?php

namespace App\Http\Controllers;

use App\Models\Expense;
use App\Models\Order;
use App\Services\ExpenseReport;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class AdminExpenseReportController extends Controller
{
    public function __invoke(Request $request, ExpenseReport $report): View|RedirectResponse
    {
        if (! $report->ready()) {
            return view('admin.expense-setup');
        }
        $dateRules = ['bail', 'date_format:Y-m-d', 'after_or_equal:1000-01-01'];
        $validator = Validator::make($request->query(), [
            'period' => ['sometimes', 'required', 'string', 'in:daily,weekly,monthly,yearly,custom,tracker'],
            'date' => ['nullable', ...$dateRules],
            'from' => ['exclude_unless:period,custom', 'required', ...$dateRules],
            'to' => ['exclude_unless:period,custom', 'required', ...$dateRules, 'after_or_equal:from'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ])->stopOnFirstFailure();
        if ($validator->fails()) {
            throw (new ValidationException($validator))->redirectTo(route('admin.expenses.index'));
        }

        $filters = $validator->validated();
        $today = CarbonImmutable::today('Asia/Manila');
        $period = $filters['period'] ?? 'monthly';
        $tracker = $period === 'tracker' ? $report->localTrackerSnapshot() : null;
        $live = $period === 'tracker' && ! $tracker ? $report->orderTracker($today) : null;
        $fixedRange = in_array($period, ['custom', 'tracker'], true);
        $date = isset($filters['date']) ? CarbonImmutable::parse($filters['date'], 'Asia/Manila') : $today;
        [$start, $end] = match ($period) {
            'daily' => [$date, $date],
            'weekly' => [$date->startOfWeek(CarbonInterface::MONDAY), $date->endOfWeek(CarbonInterface::SUNDAY)],
            'monthly' => [$date->startOfMonth(), $date->endOfMonth()],
            'yearly' => [$date->startOfYear(), $date->endOfYear()],
            'tracker' => $live ? [$live['start'], $today] : [
                CarbonImmutable::parse($tracker['from'], 'Asia/Manila'),
                CarbonImmutable::parse($tracker['to'], 'Asia/Manila'),
            ],
            'custom' => [
                CarbonImmutable::parse($filters['from'], 'Asia/Manila'),
                CarbonImmutable::parse($filters['to'], 'Asia/Manila'),
            ],
        };

        $entries = $report->expensesBetween($start, $end);
        $expenses = (clone $entries)->orderByDesc('spent_on')->orderByDesc('id')
            ->paginate(20)->appends($filters);
        if ($expenses->currentPage() > $expenses->lastPage()) {
            return redirect($expenses->url($expenses->lastPage()));
        }

        $breakdown = $entries->toBase()
            ->selectRaw('category, SUM(amount_cents) AS total_cents')
            ->groupBy('category')
            ->havingRaw('SUM(amount_cents) > 0')
            ->orderByDesc('total_cents')
            ->orderBy('category')
            ->pluck('total_cents', 'category')
            ->map(fn (int|string $total): int => (int) $total)
            ->all();

        $monthlySales = $live['monthly_sales_cents'] ?? $tracker['monthly_sales_cents'] ?? null;
        $spent = array_sum($breakdown);
        $summary = match (true) {
            $live !== null => [
                ...$report->profitSummary(array_sum($monthlySales), $spent, precision: 2),
                'balance_cents' => $live['balance_cents'],
                'completed_count' => $live['completed_count'],
                'historical_count' => $live['historical_count'],
                'historical_cents' => $live['historical_cents'],
            ],
            $tracker !== null => [
                ...$report->profitSummary($tracker['sales_cents'], $spent, precision: 2),
                'historical_count' => 0,
                'historical_cents' => 0,
            ],
            default => $report->summary($start, $end, $spent),
        };

        return view('admin.expenses', [
            'allOrdersCount' => Order::query()->count(),
            'today' => $today,
            'period' => $period,
            'date' => $date,
            'start' => $start,
            'end' => $end,
            'previous' => $fixedRange ? null : $start->subDay()->toDateString(),
            'next' => $fixedRange ? null : $end->addDay()->toDateString(),
            'tracker' => $tracker,
            'monthlyBreakdown' => $monthlySales === null ? [] : $report->trackerMonths($start, $end, $monthlySales),
            'categories' => Expense::CATEGORIES,
            'breakdown' => $breakdown,
            'summary' => $summary,
            'expenses' => $expenses,
        ]);
    }
}
