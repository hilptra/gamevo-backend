<?php

namespace App\Http\Requests\Admin;

use App\Enums\ProductType;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class IndexAdminProductRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('is_active') && is_string($this->input('is_active'))) {
            $normalized = match (strtolower(trim($this->input('is_active')))) {
                'true' => '1',
                'false' => '0',
                default => $this->input('is_active'),
            };

            $this->merge(['is_active' => $normalized]);
        }
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'q' => ['nullable', 'string', 'max:100'],
            'game_id' => ['nullable', 'integer', 'min:1', 'exists:games,id'],
            'product_type' => ['nullable', Rule::enum(ProductType::class)],
            'is_active' => ['nullable', 'boolean'],
            'sort' => ['nullable', Rule::in(['default', 'price_asc', 'price_desc'])],
            'per_page' => ['nullable', 'integer', 'min:1'],
            'page' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
