<?php

namespace Database\Factories;

use App\Models\Expense;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Expense>
 */
class ExpenseFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'spent_on' => now('Asia/Manila')->toDateString(),
            'category' => fake()->randomElement(Expense::CATEGORIES),
            'description' => fake()->words(3, true),
            'amount_cents' => fake()->numberBetween(100, 500_000),
            'notes' => null,
        ];
    }
}
