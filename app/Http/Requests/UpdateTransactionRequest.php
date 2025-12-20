<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateTransactionRequest extends FormRequest
{
    public function authorize()
    {
        // Adjust authorization as needed (e.g. check user ownership)
        return true;
    }

    public function rules()
    {
        return [
            // Allow partial updates: fields are optional but validated when present
            'amount' => ['sometimes', 'numeric', 'min:0.01'],
            'type' => ['sometimes', 'in:income,expense'],
            'category_id' => ['sometimes', 'exists:categories,id'],
            'wallet_id' => ['nullable', 'exists:wallets,id'],
            'note' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'date' => ['sometimes', 'date'],
        ];
    }

    public function messages()
    {
        return [
            'type.in' => 'The type must be either "income" or "expense".',
        ];
    }
}