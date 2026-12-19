<?php

namespace App\Http\Requests;

use App\Models\Game;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class ValidateGameAccountRequest extends FormRequest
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
            'game_account_id' => ['required', 'string', 'max:100'],
            'game_server_id' => ['nullable', 'string', 'max:100'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $game = $this->route('game');
            if ($game instanceof Game && ! $game->is_active) {
                return;
            }

            if ($game instanceof Game && $game->requires_server_id && blank($this->game_server_id)) {
                $validator->errors()->add('game_server_id', 'Server ID wajib diisi untuk game ini!');
            }
        });
    }
}
