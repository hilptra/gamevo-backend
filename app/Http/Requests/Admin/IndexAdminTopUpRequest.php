<?php

namespace App\Http\Requests\Admin;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class IndexAdminTopUpRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('reconciliation_required') && is_string($this->input('reconciliation_required'))) {
            $normalized = match (strtolower(trim($this->input('reconciliation_required')))) {
                'true' => '1',
                'false' => '0',
                default => $this->input('reconciliation_required'),
            };

            $this->merge(['reconciliation_required' => $normalized]);
        }
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(['pending', 'in_flight', 'reconciling', 'success', 'failed'])],
            'provider' => ['nullable', 'string', 'max:64'],
            'reconciliation_required' => ['nullable', 'boolean'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'per_page' => ['nullable', 'integer', 'min:1'],
            'page' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
