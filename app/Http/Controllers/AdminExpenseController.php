<?php

namespace App\Http\Controllers;

use App\Http\Requests\SaveExpenseRequest;
use App\Models\Expense;
use App\Services\ExpenseReport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

class AdminExpenseController extends Controller
{
    public function setup(ExpenseReport $report): RedirectResponse
    {
        abort_if($report->ready(), 404);

        // Shared hosting may deploy the PHP files before the database migrations.
        // Only the two additive expense migrations can run from this action.
        $installed = Cache::lock('expense-setup', 120)->get(function () use ($report): bool {
            $migrator = app('migrator');
            $create = '2026_12_22_105558_create_expenses_table';
            $source = '2026_12_22_112126_add_source_category_to_expenses_table';
            $ran = $migrator->getRepository()->getRan();
            abort_if(Schema::hasTable('expenses') !== in_array($create, $ran, true), 409);
            $migrator->run([
                database_path("migrations/{$create}.php"),
                database_path("migrations/{$source}.php"),
            ]);

            return $report->ready();
        });
        abort_unless($installed, 503);

        return redirect()->route('admin.expenses.index', ['period' => 'tracker']);
    }

    public function store(SaveExpenseRequest $request): JsonResponse
    {
        $expense = Expense::query()->create($request->expenseData());

        return response()->json([
            'message' => 'Expense added.',
            'expense' => $expense,
        ], 201);
    }

    public function update(SaveExpenseRequest $request, Expense $expense): JsonResponse
    {
        $expense->update($request->expenseData());

        return response()->json([
            'message' => 'Expense updated.',
            'expense' => $expense,
        ]);
    }

    public function destroy(Expense $expense): JsonResponse
    {
        $expense->delete();

        return response()->json(['message' => 'Expense deleted.']);
    }
}
