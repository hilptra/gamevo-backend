<?php

namespace App\Http\Resources\Admin;

use App\Enums\ProductType;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AdminProductResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $productType = $this->product_type instanceof ProductType
            ? $this->product_type
            : ProductType::tryFrom((string) ($this->product_type ?? ProductType::CURRENCY->value));

        $productTypeValue = $productType?->value ?? ProductType::CURRENCY->value;

        return [
            'id' => $this->id,
            'game_id' => $this->game_id,
            'game' => $this->whenLoaded('game', fn () => [
                'id' => $this->game->id,
                'name' => $this->game->name,
                'slug' => $this->game->slug,
                'is_active' => (bool) $this->game->is_active,
            ]),
            'name' => $this->name,
            'price' => $this->price,
            'base_price' => $this->base_price,
            'product_type' => $productTypeValue,
            'product_type_label' => $productType?->label(),
            'sort_order' => (int) $this->sort_order,
            'is_active' => (bool) $this->is_active,
            'orders_count' => $this->whenCounted('orders', (int) ($this->orders_count ?? 0), 0),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
