<?php

namespace App\Http\Requests\Admin;

use App\Enums\PaymentStatus;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class IndexAdminOrderRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('needs_reconciliation') && is_string($this->input('needs_reconciliation'))) {
            $normalized = match (strtolower(trim($this->input('needs_reconciliation')))) {
                'true' => '1',
                'false' => '0',
                default => $this->input('needs_reconciliation'),
            };

            $this->merge(['needs_reconciliation' => $normalized]);
        }
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(['pending', 'paid', 'processing', 'success', 'failed', 'expired', 'cancelled'])],
            'payment_status' => ['nullable', Rule::enum(PaymentStatus::class)],
            'top_up_status' => ['nullable', Rule::in(['pending', 'in_flight', 'reconciling', 'success', 'failed'])],
            'needs_reconciliation' => ['nullable', 'boolean'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'per_page' => ['nullable', 'integer', 'min:1'],
            'page' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
