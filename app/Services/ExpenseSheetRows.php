<?php

namespace App\Services;

use App\Models\Expense;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ExpenseSheetRows
{
    /**
     * @param  list<array{row:int, input:array<string, string>, error:?string}>  $parsed
     * @return list<array{row:int, source_category:string, category:string, spent_on:string, description:string, amount_cents:?int, unit_price_cents:?int, quantity:?string, notes:?string, error:?string}>
     */
    public function prepare(array $parsed): array
    {
        $rules = ExpenseData::rules(preview: true);
        $previews = [];
        foreach ($parsed as $row) {
            $input = $row['input'];
            $source = $input['source_category'] ?? $input['category'];
            $input['category'] = $this->category($input['category']);
            $preview = [
                'row' => $row['row'],
                'source_category' => $source,
                'category' => $input['category'],
                'spent_on' => $input['spent_on'],
                'description' => $input['description'],
                'amount_cents' => null,
                'unit_price_cents' => null,
                'quantity' => $input['quantity'] === '' ? null : $input['quantity'],
                'notes' => $input['notes'],
                'error' => $row['error'],
            ];

            if (mb_strlen($source) > 255) {
                $preview['error'] = 'Shorten the original category to 255 characters.';
            }
            if ($preview['error'] === null) {
                try {
                    $validated = Validator::make($input, $rules, [], ['spent_on' => 'expense date'])->validate();
                    $preview = [...$preview, ...ExpenseData::fromValidated($validated)];
                } catch (ValidationException $exception) {
                    $preview['error'] = $exception->validator->errors()->first();
                }
            }

            $previews[] = $preview;
        }

        return $previews;
    }

    private function category(string $source): string
    {
        $label = Str::lower(Str::squish($source));
        foreach (Expense::CATEGORIES as $category) {
            if ($label === Str::lower($category)) {
                return $category;
            }
        }

        return match ($label) {
            'meat', 'market', 'spices', 'meat & spices', 'coke' => 'Ingredients',
            'foil', 'aluminum tray', 'tray', 'pisi' => 'Packaging',
            'lpg refill', 'gas' => 'Utilities',
            'delivery', 'delivery fee', 'fuel expense' => 'Transportation',
            'ads', 'fb ads' => 'Marketing',
            'oven', 'lpg gauge', 'lpg tank', 'brush', 'roasting tray', 'kitchen ware' => 'Equipment',
            'oven cleaner', 'domain fee', 'order expense' => 'Miscellaneous',
            default => '',
        };
    }
}
