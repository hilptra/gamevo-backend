<?php

namespace App\Http\Resources\Admin;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AdminGameResource extends JsonResource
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
            'requires_server_id' => (bool) $this->requires_server_id,
            'is_active' => (bool) $this->is_active,
            'products_count' => $this->whenCounted('products', (int) ($this->products_count ?? 0), 0),
            'platform_ids' => $this->whenLoaded('platforms', fn () => $this->platforms->pluck('id')->values()),
            'genre_ids' => $this->whenLoaded('genres', fn () => $this->genres->pluck('id')->values()),
            'tag_ids' => $this->whenLoaded('tags', fn () => $this->tags->pluck('id')->values()),
            'platforms' => $this->whenLoaded('platforms', fn () => $this->mapTaxonomy($this->platforms)),
            'genres' => $this->whenLoaded('genres', fn () => $this->mapTaxonomy($this->genres)),
            'tags' => $this->whenLoaded('tags', fn () => $this->mapTaxonomy($this->tags)),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @param  iterable<int, mixed>  $items
     * @return list<array<string, mixed>>
     */
    private function mapTaxonomy(iterable $items): array
    {
        $mapped = [];

        foreach ($items as $item) {
            $mapped[] = [
                'id' => $item->id,
                'name' => $item->name,
                'slug' => $item->slug,
                'is_active' => (bool) $item->is_active,
            ];
        }

        return $mapped;
    }
}
