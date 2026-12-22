<?php

namespace App\Services;

use App\Models\Expense;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ExpenseData
{
    /** @return array<string, array<mixed>> */
    public static function rules(bool $preview = false): array
    {
        $price = ['bail', 'decimal:0,2', 'min:0.01', 'max:9999999.99'];

        return [
            'spent_on' => ['bail', 'required', 'date_format:Y-m-d', 'after_or_equal:1000-01-01'],
            'category' => [$preview ? 'nullable' : 'required', 'string', Rule::in(Expense::CATEGORIES)],
            'description' => [$preview ? 'nullable' : 'required', 'string', 'max:255'],
            'mode' => ['required', 'string', Rule::in(['total', 'itemized'])],
            'amount' => $preview
                ? ['required_if:mode,total', 'nullable', ...$price]
                : ['exclude_unless:mode,total', 'required', ...$price],
            'quantity' => ['exclude_unless:mode,itemized', 'bail', 'required', 'decimal:0,3', 'min:0.001', 'max:999999.999'],
            'unit_price' => ['exclude_unless:mode,itemized', 'required', ...$price],
            'notes' => ['nullable', 'string', 'max:1000'],
        ];
    }

    /**
     * @param  array{spent_on:string, category:string, description:string, mode:string, amount?:string|int|float|null, quantity?:string|int|float, unit_price?:string|int|float, notes?:?string}  $data
     * @return array{spent_on:string, category:string, description:string, amount_cents:int, quantity:?string, unit_price_cents:?int, notes:?string}
     */
    public static function fromValidated(array $data): array
    {
        $itemized = $data['mode'] === 'itemized';
        $quantity = $itemized ? (string) $data['quantity'] : null;
        $price = BigDecimal::of((string) $data[$itemized ? 'unit_price' : 'amount']);
        $priceCents = $price->multipliedBy(100);
        $totalCents = $priceCents->multipliedBy($quantity ?? 1)->toScale(0, RoundingMode::HalfUp)->toInt();

        if ($totalCents < 1 || $totalCents > 999_999_999) {
            throw ValidationException::withMessages([
                'unit_price' => 'The expense total must be between ₱0.01 and ₱9,999,999.99.',
            ]);
        }

        if ($itemized && filled($data['amount'] ?? null)) {
            $statedCents = BigDecimal::of((string) $data['amount'])->multipliedBy(100);
            if (! $statedCents->isEqualTo($totalCents)) {
                throw ValidationException::withMessages([
                    'amount' => 'The amount does not match the quantity multiplied by the unit price.',
                ]);
            }
        }

        return [
            'spent_on' => $data['spent_on'],
            'category' => $data['category'],
            'description' => $data['description'],
            'amount_cents' => $totalCents,
            'quantity' => $quantity,
            'unit_price_cents' => $itemized ? $priceCents->toInt() : null,
            'notes' => $data['notes'] ?? null,
        ];
    }
}
