<?php

namespace App\Http\Requests\Admin;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreAdminGameRequest extends FormRequest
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
            'name' => ['required', 'string', 'max:255'],
            'slug' => [
                'nullable',
                'string',
                'max:255',
                'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/',
                Rule::unique('games', 'slug'),
            ],
            'thumbnail' => [
                'nullable',
                'string',
                'max:255',
                self::thumbnailFormatRule(),
            ],
            'requires_server_id' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
            'platform_ids' => ['nullable', 'array'],
            'platform_ids.*' => ['integer', 'distinct', 'exists:platforms,id'],
            'genre_ids' => ['nullable', 'array'],
            'genre_ids.*' => ['integer', 'distinct', 'exists:genres,id'],
            'tag_ids' => ['nullable', 'array'],
            'tag_ids.*' => ['integer', 'distinct', 'exists:tags,id'],
        ];
    }

    public static function thumbnailFormatRule(): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_string($value)) {
                return;
            }

            $trimmed = trim($value);

            if ($trimmed === '') {
                return;
            }

            if (
                preg_match('/[\x00-\x1F\x7F]/', $trimmed) === 1
                || str_contains($trimmed, '\\')
                || str_contains($trimmed, '..')
            ) {
                $fail('Format thumbnail tidak valid.');

                return;
            }

            if (str_starts_with($trimmed, '/')) {
                if (str_starts_with($trimmed, '//') || ! str_starts_with($trimmed, '/images/')) {
                    $fail('Thumbnail lokal harus diawali dengan /images/.');
                }

                return;
            }

            $scheme = parse_url($trimmed, PHP_URL_SCHEME);
            if (! is_string($scheme) || ! in_array(strtolower($scheme), ['http', 'https'], true)) {
                $fail('Thumbnail harus berupa path /images/... atau URL HTTP/HTTPS yang valid.');

                return;
            }

            if (filter_var($trimmed, FILTER_VALIDATE_URL) === false) {
                $fail('URL thumbnail tidak valid.');
            }
        };
    }
}
