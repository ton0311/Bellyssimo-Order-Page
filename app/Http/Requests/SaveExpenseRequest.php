<?php

namespace App\Http\Requests;

use App\Services\ExpenseData;
use Illuminate\Foundation\Http\FormRequest;

class SaveExpenseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<mixed>> */
    public function rules(): array
    {
        return ExpenseData::rules();
    }

    /**
     * @return array{spent_on:string, category:string, description:string, amount_cents:int, quantity:?string, unit_price_cents:?int, notes:?string}
     */
    public function expenseData(): array
    {
        return ExpenseData::fromValidated($this->validated());
    }
}
