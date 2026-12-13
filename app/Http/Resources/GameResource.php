<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class GameResource extends JsonResource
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
            'name' => $this->name,
            'slug' => $this->slug,
            'thumbnail' => $this->thumbnail,
            'requires_server_id' => $this->requires_server_id,
            'platforms' => $this->whenLoaded('platforms', function () {
                return CatalogTaxonomyResource::collection(
                    $this->platforms->where('is_active', true)->values()
                );
            }),
            'genres' => $this->whenLoaded('genres', function () {
                return CatalogTaxonomyResource::collection(
                    $this->genres->where('is_active', true)->values()
                );
            }),
            'tags' => $this->whenLoaded('tags', function () {
                return CatalogTaxonomyResource::collection(
                    $this->tags->where('is_active', true)->values()
                );
            }),
            'products' => ProductResource::collection($this->whenLoaded('products')),
        ];
    }
}
