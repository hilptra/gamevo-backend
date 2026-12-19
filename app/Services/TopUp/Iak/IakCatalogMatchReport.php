<?php

namespace App\Services\TopUp\Iak;

use App\Enums\IakCatalogMatchStatus;

final class IakCatalogMatchReport
{
    /**
     * @param  array<string, int>  $summaryCounts
     * @param  list<string>  $collisions
     * @param  list<IakCatalogMatchCandidate>  $candidates
     */
    public function __construct(
        public readonly bool $catalogAvailable,
        public readonly string $statusCode,
        public readonly int $totalProducts,
        public readonly array $summaryCounts,
        public readonly int $collisionCount,
        public readonly int $invalidCatalogEntries,
        public readonly array $collisions,
        public readonly array $candidates,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'catalog_available' => $this->catalogAvailable,
            'status_code' => $this->statusCode,
            'summary' => [
                'total_products' => $this->totalProducts,
                IakCatalogMatchStatus::VERIFIED_MATCH->value => $this->summaryCounts[IakCatalogMatchStatus::VERIFIED_MATCH->value] ?? 0,
                IakCatalogMatchStatus::POSSIBLE_MATCH->value => $this->summaryCounts[IakCatalogMatchStatus::POSSIBLE_MATCH->value] ?? 0,
                IakCatalogMatchStatus::AMBIGUOUS->value => $this->summaryCounts[IakCatalogMatchStatus::AMBIGUOUS->value] ?? 0,
                IakCatalogMatchStatus::NO_MATCH->value => $this->summaryCounts[IakCatalogMatchStatus::NO_MATCH->value] ?? 0,
                IakCatalogMatchStatus::NOT_VERIFIED->value => $this->summaryCounts[IakCatalogMatchStatus::NOT_VERIFIED->value] ?? 0,
                'sku_collisions' => $this->collisionCount,
                'invalid_catalog_entries' => $this->invalidCatalogEntries,
            ],
            'collisions' => $this->collisions,
            'candidates' => array_map(
                static fn (IakCatalogMatchCandidate $candidate): array => $candidate->toArray(),
                $this->candidates
            ),
        ];
    }
}
