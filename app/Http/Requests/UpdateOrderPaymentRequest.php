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
        $operation = $this->input('operation');
        $presence = $operation === null ? ['sometimes', 'required'] : ['required'];
        $snapshotAmount = [...$presence, 'integer', 'min:0'];

        return [
            'operation' => ['sometimes', 'required', 'in:record_payment,edit_payment,set_discount,correct_received'],
            'expected_status' => [...$presence, 'in:Pending confirmation,Confirmed,Completed,Cancelled,Declined'],
            'expected_amount_paid' => $snapshotAmount,
            'expected_discount_amount' => $snapshotAmount,
            'expected_order_total' => $snapshotAmount,
            ...match ($operation) {
                'record_payment', 'edit_payment' => [
                    'amount' => ['required', 'integer', $operation === 'edit_payment' ? 'min:0' : 'min:1', 'max:2147483647'],
                    'payment_method' => ['required', 'in:Cash,GCash'],
                    'paid_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.now('Asia/Manila')->toDateString()],
                    'request_id' => ['required', 'uuid'],
                    'receipt_id' => ['required_if:operation,edit_payment', 'prohibited_unless:operation,edit_payment', 'integer', 'min:1'],
                    'expected_revision' => ['required_if:operation,edit_payment', 'prohibited_unless:operation,edit_payment', 'integer', 'min:1'],
                ],
                'set_discount' => ['discount_amount' => ['required', 'integer', 'min:0']],
                'correct_received' => ['amount_paid' => ['required', 'integer', 'min:0']],
                default => [
                    'amount_paid' => ['required', 'integer', 'min:0'],
                    'balance_action' => ['sometimes', 'required', 'in:keep_due,discount'],
                ],
            },
        ];
    }
}
