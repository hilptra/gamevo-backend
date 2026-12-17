<?php

namespace App\Http\Resources\Admin;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AdminProviderMappingResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'product_id' => $this->product_id,
            'product' => $this->whenLoaded('product', fn () => [
                'id' => $this->product->id,
                'name' => $this->product->name,
                'price' => $this->product->price,
                'is_active' => (bool) $this->product->is_active,
                'game' => $this->product->relationLoaded('game') && $this->product->game ? [
                    'id' => $this->product->game->id,
                    'name' => $this->product->game->name,
                    'slug' => $this->product->game->slug,
                ] : null,
            ]),
            'provider' => $this->provider,
            'provider_product_code' => $this->provider_product_code,
            'provider_game_code' => $this->provider_game_code,
            'provider_currency' => $this->provider_currency,
            'provider_cost' => $this->provider_cost,
            'account_rules' => $this->account_rules,
            'priority' => (int) $this->priority,
            'is_active' => (bool) $this->is_active,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
