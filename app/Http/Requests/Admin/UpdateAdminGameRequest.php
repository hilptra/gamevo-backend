<?php

namespace App\Http\Requests\Admin;

use App\Models\Game;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateAdminGameRequest extends FormRequest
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
        /** @var Game|null $game */
        $game = $this->route('game');

        return [
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'slug' => [
                'sometimes',
                'required',
                'string',
                'max:255',
                'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/',
                Rule::unique('games', 'slug')->ignore($game?->id),
            ],
            'thumbnail' => [
                'sometimes',
                'nullable',
                'string',
                'max:255',
                StoreAdminGameRequest::thumbnailFormatRule(),
            ],
            'requires_server_id' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
            'platform_ids' => ['sometimes', 'array'],
            'platform_ids.*' => ['integer', 'distinct', 'exists:platforms,id'],
            'genre_ids' => ['sometimes', 'array'],
            'genre_ids.*' => ['integer', 'distinct', 'exists:genres,id'],
            'tag_ids' => ['sometimes', 'array'],
            'tag_ids.*' => ['integer', 'distinct', 'exists:tags,id'],
        ];
    }
}
