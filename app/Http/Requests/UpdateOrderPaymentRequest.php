<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class UpdateOrderPaymentRequest extends FormRequest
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
        return [
            'amount_paid' => ['required', 'integer', 'min:0'],
            'expected_status' => ['sometimes', 'required', 'in:Pending confirmation,Confirmed,Completed,Cancelled,Declined'],
            'expected_amount_paid' => ['sometimes', 'required', 'integer', 'min:0'],
            'expected_order_total' => ['sometimes', 'required', 'integer', 'min:0'],
        ];
    }
}
