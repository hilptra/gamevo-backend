<?php

namespace App\Services\TopUp\Iak;

final class IakPriceListItem
{
    public function __construct(
        public readonly string $productCode,
        public readonly string $productDescription,
        public readonly string $productNominal,
        public readonly string $productDetails,
        public readonly string $productPrice,
        public readonly string $productType,
        public readonly ?string $productCategory,
        public readonly ?string $activePeriod,
        public readonly string $status,
        public readonly ?string $iconUrl,
    ) {}
}
