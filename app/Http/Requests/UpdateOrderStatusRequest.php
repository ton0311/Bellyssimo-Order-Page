<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateOrderStatusRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $statuses = ['Pending confirmation', 'Confirmed', 'Completed', 'Declined', 'Cancelled'];
        $rules = [
            'status' => ['required', 'string', Rule::in($statuses)],
            'correction' => ['sometimes', 'boolean'],
            'expected_amount_paid' => ['sometimes', 'required', 'integer', 'min:0'],
            'expected_discount_amount' => ['sometimes', 'required', 'integer', 'min:0'],
            'expected_order_total' => ['sometimes', 'required', 'integer', 'min:0'],
        ];

        if ($this->boolean('correction')) {
            return $rules + [
                'expected_status' => ['required', 'string', Rule::in($statuses)],
                'amount_paid' => ['missing'],
                'balance_action' => ['missing'],
                'discount_amount' => ['missing'],
                'payment_status' => ['missing'],
            ];
        }

        return $rules + [
            'expected_status' => ['sometimes', 'required', Rule::in(['Pending confirmation', 'Confirmed'])],
            'amount_paid' => ['sometimes', 'required', 'prohibited_unless:status,Completed', 'integer', 'min:0'],
            'balance_action' => ['sometimes', 'required', 'prohibited_unless:status,Completed', Rule::in(['keep_due', 'discount'])],
        ];
    }
}
