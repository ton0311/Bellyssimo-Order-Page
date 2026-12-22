<?php

namespace App\Http\Controllers;

use App\Models\Expense;
use App\Services\ExpenseSheetParser;
use App\Services\ExpenseSheetRows;
use App\Services\GoogleSheetDownload;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AdminExpenseImportController extends Controller
{
    private const INPUT_RULES = [
        'sheet' => ['required', 'string', 'max:1048576'],
        'date_order' => ['sometimes', 'string', 'in:mdy,dmy'],
    ];

    public function __construct(
        private readonly ExpenseSheetParser $parser,
        private readonly ExpenseSheetRows $rows,
    ) {}

    public function preview(Request $request, GoogleSheetDownload $download): JsonResponse
    {
        $data = $request->validate(self::INPUT_RULES);
        $sheet = $data['sheet'];
        if (preg_match('~^https?://~i', ltrim($sheet))) {
            $sheet = $download->read(trim($sheet));
        }
        $parsed = $this->parser->parse($sheet, $data['date_order'] ?? 'mdy');

        return response()->json([
            'sheet' => $sheet,
            'rows' => $this->checkDuplicates($this->rows->prepare($parsed)),
        ])->header('Cache-Control', 'no-store');
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            ...self::INPUT_RULES,
            'selected' => ['required', 'array', 'min:1', 'max:1000'],
            'selected.*' => ['required', 'string', Rule::in(Expense::CATEGORIES)],
            'descriptions' => ['sometimes', 'array', 'max:1000'],
            'descriptions.*' => ['required', 'string', 'max:255'],
        ]);

        // Revalidate the exact sheet reviewed by the admin, including any totals.
        $parsed = $this->parser->parse($data['sheet'], $data['date_order'] ?? 'mdy');
        foreach ($parsed as $index => $entry) {
            if ($entry['input']['description'] === '' && isset($data['selected'][$entry['row']])) {
                $description = $data['descriptions'][$entry['row']] ?? '';
                if (blank($description)) {
                    throw ValidationException::withMessages(['descriptions' => 'Enter a description for row '.$entry['row'].'.']);
                }
                $parsed[$index]['input']['description'] = $description;
            }
        }
        $rows = $this->rows->prepare($parsed);

        $result = DB::transaction(function () use ($rows, $data): array {
            $review = array_column($this->checkDuplicates($rows, true), null, 'row');
            $expenses = [];
            $now = now();
            foreach ($data['selected'] as $number => $category) {
                $row = $review[$number] ?? null;
                if (! $row || $row['error'] || $row['duplicate']) {
                    throw ValidationException::withMessages([
                        'selected' => 'A selected expense is invalid or already recorded. Preview the sheet again. No rows were saved.',
                    ]);
                }
                $expenses[] = [
                    ...Arr::only($row, ['spent_on', 'description', 'amount_cents', 'quantity', 'unit_price_cents', 'notes']),
                    'category' => $category,
                    'source_category' => $row['source_category'] === '' ? null : $row['source_category'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
            foreach (array_chunk($expenses, 90) as $batch) {
                Expense::query()->insert($batch);
            }

            return ['imported' => count($expenses), 'spent_on' => max(array_column($expenses, 'spent_on'))];
        }, 3);

        return response()->json($result, 201);
    }

    /**
     * Flag repeats both in the sheet and in the ledger. Changing the suggested
     * category or notes between previews must not double-count a purchase.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function checkDuplicates(array $rows, bool $lock = false): array
    {
        $dates = array_column(array_filter($rows, fn (array $row): bool => $row['error'] === null), 'spent_on');
        $key = static fn (string $date, int $cents, string $description): string => $date.'|'.$cents.'|'.Str::lower(Str::squish($description));
        $seen = [];
        if ($dates) {
            $query = Expense::query()->select(['spent_on', 'amount_cents', 'description'])
                ->where('spent_on', '>=', min($dates))
                ->where('spent_on', '<', CarbonImmutable::parse(max($dates))->addDay()->toDateString());
            if ($lock) {
                $query->lockForUpdate();
            }
            foreach ($query->cursor() as $expense) {
                $seen[$key($expense->spent_on->toDateString(), $expense->amount_cents, $expense->description)] = true;
            }
        }

        foreach ($rows as $index => $row) {
            $rows[$index]['duplicate'] = false;
            if ($row['error'] !== null || $row['description'] === '') {
                continue;
            }
            $fingerprint = $key($row['spent_on'], $row['amount_cents'], $row['description']);
            $rows[$index]['duplicate'] = isset($seen[$fingerprint]);
            $seen[$fingerprint] = true;
        }

        return $rows;
    }
}
