<?php

namespace App\Http\Requests;

use App\Models\Product;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class StoreOrderRequest extends FormRequest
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
            'game_id' => ['nullable', 'integer', 'min:1', 'exists:games,id'],
            'product_id' => ['required', 'integer', 'min:1', 'exists:products,id'],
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

            $product = Product::with('game')->find($this->product_id);

            if (! $product || ! $product->is_active) {
                $validator->errors()->add('product_id', 'Produk tidak tersedia atau nonaktif.');

                return;
            }

            if (! $product->game || ! $product->game->is_active) {
                $validator->errors()->add('product_id', 'Game tidak tersedia atau nonaktif.');

                return;
            }

            if ($this->filled('game_id') && (int) $this->game_id !== $product->game_id) {
                $validator->errors()->add('product_id', 'Produk tidak sesuai dengan game yang dipilih.');

                return;
            }

            if ($product->game->requires_server_id && blank($this->game_server_id)) {
                $validator->errors()->add('game_server_id', 'Server ID wajib diisi untuk game ini!');
            }
        });
    }
}
