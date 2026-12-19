<?php

namespace App\Http\Requests\Admin;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreAdminProviderMappingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'product_id' => ['required', 'integer', 'min:1', 'exists:products,id'],
            'provider' => [
                'required',
                'string',
                'max:64',
                'regex:/^[a-z0-9][a-z0-9_-]*$/i',
                Rule::unique('product_provider_mappings', 'provider')
                    ->where(fn ($query) => $query->where('product_id', $this->input('product_id'))),
            ],
            'provider_product_code' => ['required', 'string', 'max:100'],
            'provider_game_code' => ['nullable', 'string', 'max:64'],
            'provider_currency' => ['sometimes', 'required', 'string', 'size:3', 'regex:/^[A-Za-z]{3}$/'],
            'provider_cost' => ['nullable', 'numeric', 'min:0', 'max:9999999999.99', 'decimal:0,2'],
            'account_rules' => ['nullable', 'array'],
            'priority' => ['sometimes', 'integer', 'min:1', 'max:65535'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $merged = [];

        if (is_string($this->input('provider'))) {
            $merged['provider'] = strtolower(trim($this->input('provider')));
        }

        if (is_string($this->input('provider_product_code'))) {
            $merged['provider_product_code'] = trim($this->input('provider_product_code'));
        }

        if ($this->has('provider_game_code') && is_string($this->input('provider_game_code'))) {
            $trimmedGameCode = trim($this->input('provider_game_code'));
            $merged['provider_game_code'] = $trimmedGameCode !== '' ? $trimmedGameCode : null;
        }

        if ($this->has('provider_currency') && is_string($this->input('provider_currency'))) {
            $merged['provider_currency'] = strtoupper(trim($this->input('provider_currency')));
        }

        if ($merged !== []) {
            $this->merge($merged);
        }
    }
}
