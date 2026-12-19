<?php

namespace App\Services\TopUp\Iak;

use App\Enums\IakCatalogMatchStatus;
use App\Enums\ProductType;
use App\Models\Product;
use Illuminate\Support\Collection;

class IakCatalogMatcher
{
    /**
     * Games with verified IAK account format AND compatible internal ValidateGameAccountRequest / IakTopUpProvider adapter.
     *
     * @var array<string, array{format: string, requires_server_id: bool}>
     */
    private const VERIFIED_COMPATIBLE_ACCOUNT_FORMATS = [
        'mobile-legends' => ['format' => '{userid}|{zoneid}', 'requires_server_id' => true],
        'call-of-duty-mobile' => ['format' => '{userid}', 'requires_server_id' => false],
    ];

    /**
     * Canonical game aliases for strict brand identity matching.
     *
     * @var array<string, list<string>>
     */
    private const GAME_ALIASES = [
        'mobile-legends' => ['mobile legends', 'mobile legends bang bang', 'mlbb'],
        'free-fire' => ['free fire', 'garena free fire'],
        'pubg-mobile' => ['pubg mobile'],
        'call-of-duty-mobile' => ['call of duty mobile', 'cod mobile', 'codm'],
        'honor-of-kings' => ['honor of kings'],
        'arena-of-valor' => ['arena of valor', 'aov'],
        'wild-rift' => ['league of legends wild rift', 'lol wild rift', 'wild rift'],
        'genshin-impact' => ['genshin impact'],
        'honkai-star-rail' => ['honkai star rail'],
        'zenless-zone-zero' => ['zenless zone zero'],
        'wuthering-waves' => ['wuthering waves'],
        'ragnarok-m' => ['ragnarok m', 'ragnarok m eternal love'],
        'roblox' => ['roblox'],
        'valorant' => ['valorant'],
        'steam-wallet' => ['steam wallet', 'steam'],
        'minecraft' => ['minecraft'],
        'clash-of-clans' => ['clash of clans'],
        'clash-royale' => ['clash royale'],
        'brawl-stars' => ['brawl stars'],
        'sausage-man' => ['sausage man'],
    ];

    /**
     * @param  Collection<int, Product>  $products
     * @param  array<string, array{format: string, requires_server_id: bool}>|null  $verifiedAccountFormats
     */
    public function match(
        Collection $products,
        ?IakPriceListResult $priceList,
        ?array $verifiedAccountFormats = null,
    ): IakCatalogMatchReport {
        $verifiedAccountFormats ??= self::VERIFIED_COMPATIBLE_ACCOUNT_FORMATS;

        if ($priceList === null) {
            return $this->buildUnavailableReport($products);
        }

        // Katalog tanpa item valid tidak membuktikan SKU tidak ada; jangan simpulkan NO_MATCH.
        if ($priceList->items === []) {
            return $this->buildUnavailableReport($products, 'catalog_empty', $priceList->invalidCount);
        }

        $collidedCodes = $this->detectSkuCollisions($priceList);
        $duplicateInternalKeys = $this->detectDuplicateInternalDenominations($products);

        $activeItems = array_values(array_filter(
            $priceList->items,
            static fn (IakPriceListItem $item): bool => $item->status === 'active'
        ));

        $rawMatchesByProduct = [];
        $skuToProductIds = [];

        foreach ($products as $product) {
            $candidates = $this->findMatchingItemsForProduct($product, $activeItems);
            $rawMatchesByProduct[$product->id] = $candidates;

            foreach ($candidates as $item) {
                $normalizedCode = strtolower(trim($item->productCode));
                $skuToProductIds[$normalizedCode][$product->id] = true;
            }
        }

        $candidates = [];
        $summary = [
            IakCatalogMatchStatus::VERIFIED_MATCH->value => 0,
            IakCatalogMatchStatus::POSSIBLE_MATCH->value => 0,
            IakCatalogMatchStatus::AMBIGUOUS->value => 0,
            IakCatalogMatchStatus::NO_MATCH->value => 0,
            IakCatalogMatchStatus::NOT_VERIFIED->value => 0,
        ];

        foreach ($products as $product) {
            $candidate = $this->evaluateProduct(
                product: $product,
                matchedItems: $rawMatchesByProduct[$product->id] ?? [],
                collidedCodes: $collidedCodes,
                skuToProductIds: $skuToProductIds,
                duplicateInternalKeys: $duplicateInternalKeys,
                verifiedAccountFormats: $verifiedAccountFormats,
            );

            $summary[$candidate->matchStatus->value]++;
            $candidates[] = $candidate;
        }

        return new IakCatalogMatchReport(
            catalogAvailable: true,
            statusCode: 'CATALOG_AVAILABLE',
            totalProducts: $products->count(),
            summaryCounts: $summary,
            collisionCount: count($collidedCodes),
            invalidCatalogEntries: $priceList->invalidCount,
            collisions: array_keys($collidedCodes),
            candidates: $candidates,
        );
    }

    /**
     * @param  Collection<int, Product>  $products
     */
    private function buildUnavailableReport(
        Collection $products,
        string $issue = 'catalog_not_available',
        int $invalidEntries = 0,
    ): IakCatalogMatchReport {
        $candidates = [];

        foreach ($products as $product) {
            $gameName = $product->game?->name ?? 'Unknown Game';
            $gameSlug = $product->game?->slug ?? 'unknown';
            $productType = $product->product_type instanceof ProductType
                ? $product->product_type->value
                : (string) ($product->product_type ?? ProductType::CURRENCY->value);

            $candidates[] = new IakCatalogMatchCandidate(
                internalProductId: $product->id,
                gameName: $gameName,
                gameSlug: $gameSlug,
                internalProductName: $product->name,
                internalProductType: $productType,
                internalPrice: (string) $product->price,
                matchedItem: null,
                matchStatus: IakCatalogMatchStatus::NOT_VERIFIED,
                evidence: [],
                unresolvedIssues: [$issue],
            );
        }

        return new IakCatalogMatchReport(
            catalogAvailable: false,
            statusCode: 'CATALOG_NOT_AVAILABLE',
            totalProducts: $products->count(),
            summaryCounts: [
                IakCatalogMatchStatus::VERIFIED_MATCH->value => 0,
                IakCatalogMatchStatus::POSSIBLE_MATCH->value => 0,
                IakCatalogMatchStatus::AMBIGUOUS->value => 0,
                IakCatalogMatchStatus::NO_MATCH->value => 0,
                IakCatalogMatchStatus::NOT_VERIFIED->value => $products->count(),
            ],
            collisionCount: 0,
            invalidCatalogEntries: $invalidEntries,
            collisions: [],
            candidates: $candidates,
        );
    }

    /**
     * @return array<string, bool>
     */
    private function detectSkuCollisions(IakPriceListResult $priceList): array
    {
        $counts = [];

        foreach ($priceList->items as $item) {
            $key = strtolower(trim($item->productCode));
            $counts[$key] = ($counts[$key] ?? 0) + 1;
        }

        foreach ($priceList->invalidItems as $invalidItem) {
            $rawCode = $invalidItem['product_code'] ?? null;
            if (! is_string($rawCode) || trim($rawCode) === '') {
                continue;
            }

            $key = strtolower(trim($rawCode));
            $counts[$key] = ($counts[$key] ?? 0) + 1;
        }

        return array_filter($counts, static fn (int $count): bool => $count > 1);
    }

    /**
     * @param  Collection<int, Product>  $products
     * @return array<string, bool>
     */
    private function detectDuplicateInternalDenominations(Collection $products): array
    {
        $counts = [];

        foreach ($products as $product) {
            $key = $this->internalDenominationKey($product);
            if ($key === null) {
                continue;
            }

            $counts[$key] = ($counts[$key] ?? 0) + 1;
        }

        return array_filter($counts, static fn (int $count): bool => $count > 1);
    }

    private function internalDenominationKey(Product $product): ?string
    {
        $semanticType = $this->classifyInternalSemanticType($product);
        $denomination = $this->extractDenomination($product->name);

        if ($denomination === null) {
            return $product->game_id.'|'.$semanticType.'|'.strtolower(trim($product->name));
        }

        return $product->game_id.'|'.$semanticType.'|'.$denomination['amount'].'|'.$denomination['unit'];
    }

    /**
     * @param  list<IakPriceListItem>  $activeItems
     * @return list<IakPriceListItem>
     */
    private function findMatchingItemsForProduct(Product $product, array $activeItems): array
    {
        $game = $product->game;
        if (! $game) {
            return [];
        }

        $internalSemantic = $this->classifyInternalSemanticType($product);
        $internalDenom = $this->extractDenomination($product->name);
        $matched = [];

        foreach ($activeItems as $item) {
            if (! $this->matchesGame($game->slug, $game->name, $item->productDescription)) {
                continue;
            }

            $providerSemantic = $this->classifyProviderSemanticType($item);
            if ($internalSemantic !== $providerSemantic) {
                continue;
            }

            if ($internalSemantic === 'currency' || $internalSemantic === 'voucher') {
                $providerDenom = $this->extractDenomination($item->productNominal.' '.$item->productDetails);
                if ($internalDenom === null || $providerDenom === null) {
                    continue;
                }

                if ($internalDenom['amount'] !== $providerDenom['amount'] || $internalDenom['unit'] !== $providerDenom['unit']) {
                    continue;
                }
            } else {
                if (! $this->matchesSpecialProductName($product->name, $item)) {
                    continue;
                }
            }

            $matched[] = $item;
        }

        return $matched;
    }

    /**
     * @param  list<IakPriceListItem>  $matchedItems
     * @param  array<string, bool>  $collidedCodes
     * @param  array<string, array<int, bool>>  $skuToProductIds
     * @param  array<string, bool>  $duplicateInternalKeys
     * @param  array<string, array{format: string, requires_server_id: bool}>  $verifiedAccountFormats
     */
    private function evaluateProduct(
        Product $product,
        array $matchedItems,
        array $collidedCodes,
        array $skuToProductIds,
        array $duplicateInternalKeys,
        array $verifiedAccountFormats,
    ): IakCatalogMatchCandidate {
        $game = $product->game;
        $gameName = $game?->name ?? 'Unknown Game';
        $gameSlug = $game?->slug ?? 'unknown';
        $internalType = $product->product_type instanceof ProductType
            ? $product->product_type->value
            : (string) ($product->product_type ?? ProductType::CURRENCY->value);
        $semanticType = $this->classifyInternalSemanticType($product);

        if (! $game) {
            return new IakCatalogMatchCandidate(
                internalProductId: $product->id,
                gameName: $gameName,
                gameSlug: $gameSlug,
                internalProductName: $product->name,
                internalProductType: $internalType,
                internalPrice: (string) $product->price,
                matchedItem: null,
                matchStatus: IakCatalogMatchStatus::NO_MATCH,
                evidence: [],
                unresolvedIssues: ['missing_game_identity'],
            );
        }

        if ($matchedItems === []) {
            $issues = ['no_active_iak_sku_match'];
            if ($gameSlug === 'steam-wallet') {
                $issues[] = 'voucher_delivery_not_implemented';
            }

            return new IakCatalogMatchCandidate(
                internalProductId: $product->id,
                gameName: $gameName,
                gameSlug: $gameSlug,
                internalProductName: $product->name,
                internalProductType: $internalType,
                internalPrice: (string) $product->price,
                matchedItem: null,
                matchStatus: IakCatalogMatchStatus::NO_MATCH,
                evidence: [],
                unresolvedIssues: $issues,
            );
        }

        if (count($matchedItems) > 1) {
            return new IakCatalogMatchCandidate(
                internalProductId: $product->id,
                gameName: $gameName,
                gameSlug: $gameSlug,
                internalProductName: $product->name,
                internalProductType: $internalType,
                internalPrice: (string) $product->price,
                matchedItem: null,
                matchStatus: IakCatalogMatchStatus::AMBIGUOUS,
                evidence: ['multiple_skus_matched:count='.count($matchedItems)],
                unresolvedIssues: ['multiple_iak_skus_match_single_product'],
            );
        }

        $item = $matchedItems[0];
        $normalizedCode = strtolower(trim($item->productCode));
        $evidence = [
            "game_matched:{$gameSlug}",
            "semantic_type:{$semanticType}",
            "sku:{$item->productCode}",
        ];
        $unresolved = [];

        if (isset($collidedCodes[$normalizedCode])) {
            $unresolved[] = 'sku_code_collision';
        }

        if (count($skuToProductIds[$normalizedCode] ?? []) > 1) {
            $unresolved[] = 'one_sku_matches_multiple_internal_products';
        }

        $denomKey = $this->internalDenominationKey($product);
        if ($denomKey !== null && isset($duplicateInternalKeys[$denomKey])) {
            $unresolved[] = 'duplicate_internal_denomination';
        }

        if ($unresolved !== []) {
            return new IakCatalogMatchCandidate(
                internalProductId: $product->id,
                gameName: $gameName,
                gameSlug: $gameSlug,
                internalProductName: $product->name,
                internalProductType: $internalType,
                internalPrice: (string) $product->price,
                matchedItem: $item,
                matchStatus: IakCatalogMatchStatus::AMBIGUOUS,
                evidence: $evidence,
                unresolvedIssues: $unresolved,
            );
        }

        if ($semanticType === 'voucher' || $gameSlug === 'steam-wallet') {
            $unresolved[] = 'voucher_delivery_not_implemented';
        }

        if (in_array($semanticType, ['membership', 'subscription', 'pass'], true) && $internalType === ProductType::CURRENCY->value) {
            $unresolved[] = 'internal_product_type_is_currency_for_special_product';
        }

        if ($gameSlug === 'wild-rift') {
            $unresolved[] = 'account_format_mismatch_requires_riot_tag';
        } elseif (isset($verifiedAccountFormats[$gameSlug])) {
            $expected = $verifiedAccountFormats[$gameSlug];
            if ((bool) $game->requires_server_id !== $expected['requires_server_id']) {
                $unresolved[] = 'account_format_requires_server_id_mismatch';
            } else {
                $evidence[] = "account_format_verified:{$expected['format']}";
            }
        } else {
            $unresolved[] = 'account_format_unverified';
        }

        $status = $unresolved === []
            ? IakCatalogMatchStatus::VERIFIED_MATCH
            : IakCatalogMatchStatus::POSSIBLE_MATCH;

        return new IakCatalogMatchCandidate(
            internalProductId: $product->id,
            gameName: $gameName,
            gameSlug: $gameSlug,
            internalProductName: $product->name,
            internalProductType: $internalType,
            internalPrice: (string) $product->price,
            matchedItem: $item,
            matchStatus: $status,
            evidence: $evidence,
            unresolvedIssues: $unresolved,
        );
    }

    private function matchesGame(string $gameSlug, string $gameName, string $providerDescription): bool
    {
        $normalizedProvider = $this->normalizeBrandString($providerDescription);
        if ($normalizedProvider === '') {
            return false;
        }

        $aliases = self::GAME_ALIASES[$gameSlug] ?? [$this->normalizeBrandString($gameName)];

        foreach ($aliases as $alias) {
            if ($normalizedProvider === $alias) {
                return true;
            }
        }

        return false;
    }

    private function normalizeBrandString(string $value): string
    {
        $lower = strtolower($value);
        $alnum = preg_replace('/[^a-z0-9]+/', ' ', $lower) ?? '';

        return trim(preg_replace('/\s+/', ' ', $alnum) ?? '');
    }

    public function classifyInternalSemanticType(Product $product): string
    {
        $name = strtolower($product->name);
        $gameSlug = $product->game?->slug ?? '';

        if ($gameSlug === 'steam-wallet' || str_contains($name, 'steam wallet')) {
            return 'voucher';
        }

        if (str_contains($name, 'subscription') || str_contains($name, 'welkin moon')) {
            return 'subscription';
        }

        if (str_contains($name, 'membership')) {
            return 'membership';
        }

        if (str_contains($name, 'pass') || str_contains($name, 'weekly card')) {
            return 'pass';
        }

        if ($this->extractDenomination($product->name) !== null) {
            return 'currency';
        }

        return 'unknown';
    }

    public function classifyProviderSemanticType(IakPriceListItem $item): string
    {
        $combined = strtolower(trim(implode(' ', [
            $item->productType,
            $item->productCategory ?? '',
            $item->productDescription,
            $item->productNominal,
            $item->productDetails,
        ])));

        if (
            strtolower(trim($item->productType)) === 'voucher'
            || str_contains($combined, 'steam wallet')
            || str_contains($combined, 'voucher code')
            || preg_match('/\bpin\b/i', $combined) === 1
        ) {
            return 'voucher';
        }

        if (str_contains($combined, 'subscription') || str_contains($combined, 'welkin moon')) {
            return 'subscription';
        }

        if (str_contains($combined, 'membership')) {
            return 'membership';
        }

        if (str_contains($combined, 'pass') || str_contains($combined, 'weekly card')) {
            return 'pass';
        }

        if ($this->extractDenomination($item->productNominal.' '.$item->productDetails) !== null) {
            return 'currency';
        }

        return 'unknown';
    }

    /**
     * Extract primary denomination and normalized unit (e.g., "300+30 Genesis Crystals" => 300 + genesis crystals).
     *
     * @return array{amount: string, unit: string}|null
     */
    private function extractDenomination(string $text): ?array
    {
        $normalized = strtolower(trim($text));

        if (preg_match('/\brp\.?\s*([\d.]+)/i', $normalized, $matches) === 1) {
            $digits = str_replace('.', '', $matches[1]);
            if ($digits !== '' && ctype_digit($digits)) {
                return ['amount' => $digits, 'unit' => 'idr'];
            }
        }

        if (preg_match('/(\d+)(?:\s*\+\s*\d+)?\s*(diamonds?|uc|cp|tokens?|vouchers?|wild\s+cores?|genesis\s+crystals?|oneiric\s+shards?|monochrome|lunites?|robux|vp|minecoins?|gems?|candy)\b/i', $normalized, $matches) === 1) {
            $unit = preg_replace('/\s+/', ' ', strtolower($matches[2])) ?? $matches[2];
            $unit = rtrim($unit, 's');

            return [
                'amount' => $matches[1],
                'unit' => $unit,
            ];
        }

        return null;
    }

    private function matchesSpecialProductName(string $internalName, IakPriceListItem $item): bool
    {
        $normInternal = $this->normalizeBrandString($internalName);
        $normNominal = $this->normalizeBrandString($item->productNominal);
        $normDetails = $this->normalizeBrandString($item->productDetails);

        return $normInternal !== '' && ($normNominal === $normInternal || $normDetails === $normInternal || str_contains($normDetails, $normInternal));
    }
}
