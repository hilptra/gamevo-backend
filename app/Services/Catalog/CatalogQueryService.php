<?php

namespace App\Services\Catalog;

use App\Enums\ProductType;
use App\Http\Resources\CatalogTaxonomyResource;
use App\Models\Genre;
use App\Models\Platform;
use App\Models\Tag;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;

class CatalogQueryService
{
    /**
     * Apply optional catalog filters to an active games query.
     *
     * @param  array<string, mixed>  $filters
     */
    public function applyGameFilters(Builder $query, array $filters): void
    {
        if (is_string($filters['q'] ?? null)) {
            $this->applyCaseInsensitiveNameSearch($query, $filters['q']);
        }

        foreach (['platform' => 'platforms', 'genre' => 'genres', 'tag' => 'tags'] as $param => $relation) {
            $slug = $filters[$param] ?? null;

            if (! is_string($slug) || $slug === '') {
                continue;
            }

            $query->whereHas($relation, function (Builder $relationQuery) use ($slug): void {
                $relationQuery->where('is_active', true)
                    ->where('slug', $slug);
            });
        }
    }

    /**
     * Apply optional search, product_type, and deterministic sort to products query.
     *
     * @param  Builder<*>|Relation<*, *, *>  $query
     * @param  array<string, mixed>  $filters
     */
    public function applyProductFilters(Builder|Relation $query, array $filters): void
    {
        if (is_string($filters['q'] ?? null)) {
            $this->applyCaseInsensitiveNameSearch($query, $filters['q']);
        }

        $productType = $filters['product_type'] ?? null;
        if (is_string($productType) && $productType !== '') {
            $query->where('product_type', $productType);
        }

        match ($filters['sort'] ?? 'default') {
            'price_asc' => $query->orderBy('price')->orderBy('sort_order')->orderBy('id'),
            'price_desc' => $query->orderByDesc('price')->orderBy('sort_order')->orderBy('id'),
            default => $query->orderBy('sort_order')->orderBy('id'),
        };
    }

    /**
     * Return active taxonomy filter constraint for eager-loaded game relations.
     *
     * @return \Closure(Relation<*, *, *>): void
     */
    public function activeTaxonomyConstraint(): \Closure
    {
        return static function (Relation $query): void {
            $query->where('is_active', true)
                ->orderBy('sort_order')
                ->orderBy('id');
        };
    }

    /**
     * Load active catalog filter options from database and ProductType enum.
     *
     * @return array<string, mixed>
     */
    public function getActiveFilterOptions(): array
    {
        $platforms = Platform::query()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $genres = Genre::query()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $tags = Tag::query()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        return [
            'platforms' => CatalogTaxonomyResource::collection($platforms)->resolve(),
            'genres' => CatalogTaxonomyResource::collection($genres)->resolve(),
            'tags' => CatalogTaxonomyResource::collection($tags)->resolve(),
            'product_types' => array_map(
                static fn (ProductType $type): array => [
                    'value' => $type->value,
                    'label' => $type->label(),
                ],
                ProductType::cases()
            ),
        ];
    }

    /**
     * Case-insensitive substring search portable across SQLite and PostgreSQL.
     * Uses explicit '!' escape so '%', '_', and '\' are always matched literally.
     *
     * @param  Builder<*>|Relation<*, *, *>  $query
     */
    public function applyCaseInsensitiveNameSearch(Builder|Relation $query, string $rawSearch): void
    {
        $trimmed = trim($rawSearch);

        if ($trimmed === '') {
            return;
        }

        $escaped = str_replace(
            ['!', '%', '_'],
            ['!!', '!%', '!_'],
            mb_strtolower($trimmed, 'UTF-8')
        );

        $column = $query->qualifyColumn('name');

        $query->whereRaw("LOWER({$column}) LIKE ? ESCAPE '!'", ["%{$escaped}%"]);
    }
}
