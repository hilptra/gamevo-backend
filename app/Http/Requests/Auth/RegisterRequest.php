<?php

namespace App\Http\Requests\Auth;

use App\Models\User;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class RegisterRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $rawInput = $this->all();

        if (array_key_exists('email', $rawInput) && is_string($rawInput['email'])) {
            $this->merge([
                'email' => User::normalizeEmail($rawInput['email']),
            ]);
        }
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->has('email') || ! is_string($this->input('email'))) {
                return;
            }

            $canonicalEmail = User::normalizeEmail($this->input('email'));

            if (User::whereRaw('LOWER(TRIM(email)) = ?', [$canonicalEmail])->exists()) {
                $validator->errors()->add('email', __('validation.unique', ['attribute' => 'email']));
            }
        });
    }
}
