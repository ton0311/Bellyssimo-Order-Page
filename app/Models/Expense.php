<?php

namespace App\Models;

use Database\Factories\ExpenseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Expense extends Model
{
    /** @use HasFactory<ExpenseFactory> */
    use HasFactory;

    public const CATEGORIES = [
        'Ingredients',
        'Packaging',
        'Utilities',
        'Labor',
        'Transportation',
        'Marketing',
        'Equipment',
        'Miscellaneous',
    ];

    /** @var list<string> */
    protected $fillable = [
        'spent_on',
        'category',
        'description',
        'amount_cents',
        'quantity',
        'unit_price_cents',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'spent_on' => 'date:Y-m-d',
            'amount_cents' => 'integer',
            'quantity' => 'decimal:3',
            'unit_price_cents' => 'integer',
        ];
    }
}
