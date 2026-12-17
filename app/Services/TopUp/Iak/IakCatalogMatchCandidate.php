<?php

namespace App\Services\TopUp\Iak;

use App\Enums\IakCatalogMatchStatus;

final class IakCatalogMatchCandidate
{
    /**
     * @param  list<string>  $evidence
     * @param  list<string>  $unresolvedIssues
     */
    public function __construct(
        public readonly int $internalProductId,
        public readonly string $gameName,
        public readonly string $gameSlug,
        public readonly string $internalProductName,
        public readonly string $internalProductType,
        public readonly string $internalPrice,
        public readonly ?IakPriceListItem $matchedItem,
        public readonly IakCatalogMatchStatus $matchStatus,
        public readonly array $evidence = [],
        public readonly array $unresolvedIssues = [],
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'internal_product_id' => $this->internalProductId,
            'game' => $this->gameName,
            'game_slug' => $this->gameSlug,
            'internal_product_name' => $this->internalProductName,
            'internal_product_type' => $this->internalProductType,
            'internal_price' => $this->internalPrice,
            'iak_product_code' => $this->matchedItem?->productCode,
            'iak_description' => $this->matchedItem?->productDescription,
            'iak_nominal' => $this->matchedItem?->productNominal,
            'iak_price' => $this->matchedItem?->productPrice,
            'iak_type' => $this->matchedItem?->productType,
            'iak_category' => $this->matchedItem?->productCategory,
            'iak_status' => $this->matchedItem?->status,
            'match_status' => $this->matchStatus->value,
            'evidence' => $this->evidence,
            'unresolved_issues' => $this->unresolvedIssues,
        ];
    }
}
