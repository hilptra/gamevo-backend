<?php

namespace App\Http\Resources;

use App\Enums\ProductType;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ProductResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $productType = $this->product_type instanceof ProductType
            ? $this->product_type->value
            : ($this->product_type ?? ProductType::CURRENCY->value);

        return [
            'id' => $this->id,
            'game_id' => $this->game_id,
            'name' => $this->name,
            'price' => $this->price,
            'product_type' => $productType,
        ];
    }
}
