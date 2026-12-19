<?php

namespace App\Services\TopUp\Iak;

final class IakPriceListResult
{
    /**
     * @param  list<IakPriceListItem>  $items
     * @param  list<array{index: int, product_code: ?string, reason: string}>  $invalidItems
     */
    public function __construct(
        public readonly array $items,
        public readonly int $receivedCount,
        public readonly int $validCount,
        public readonly int $invalidCount,
        public readonly int $duplicateCount,
        public readonly int $activeCount,
        public readonly int $nonActiveCount,
        public readonly array $invalidItems = [],
    ) {}

    public function isEmpty(): bool
    {
        return $this->receivedCount === 0;
    }
}
