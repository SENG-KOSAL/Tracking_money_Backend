<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateCategoryRequest extends FormRequest
{
    public function authorize()
    {
        // Allow both authenticated and unauthenticated users
        return true;
    }

    public function rules()
    {
        $userId = $this->user()?->id;
        $categoryId = $this->route('category') ?? $this->route('id');

        return [
            'name' => [
                'sometimes',
                'required',
                'string',
                'max:255',
                // Unique per-user, ignoring current category id
                Rule::unique('categories')->where(function ($query) use ($userId) {
                    return $query->where('user_id', $userId);
                })->ignore($categoryId),
            ],
            'icon' => ['sometimes', 'nullable', 'string', 'max:255'],
            'color' => ['sometimes', 'nullable', 'string', 'size:7'],
            'parent_id' => ['sometimes', 'nullable', 'exists:categories,id'],
        ];
    }

    public function messages()
    {
        return [
            'name.unique' => 'You already have a category with this name.',
        ];
    }
}