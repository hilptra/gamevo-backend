<?php

namespace App\Console\Commands;

use App\Enums\IakCatalogMatchStatus;
use App\Models\Product;
use App\Services\TopUp\Iak\IakCatalogMatcher;
use App\Services\TopUp\Iak\IakPriceListItem;
use App\Services\TopUp\Iak\IakPriceListResult;
use App\Services\TopUp\Iak\IakPriceListSnapshotExporter;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class IakCatalogMatchCommand extends Command
{
    private const MAX_CATALOG_BYTES = IakPriceListSnapshotExporter::MAX_SNAPSHOT_BYTES; // 5 MB, identik dengan batas exporter

    private const MAX_SNAPSHOT_INVALID_ENTRIES = 50000;

    private const MAX_INVALID_REASON_LENGTH = 200;

    private const MAX_PRODUCT_CODE_LENGTH = 100;

    private const MAX_JSON_DEPTH = 32;

    protected $signature = 'iak:catalog-match
                            {--dry-run : Jalankan dry-run matching tanpa mengubah database}
                            {--catalog= : Nama file JSON katalog di direktori storage/app/iak-catalogs}
                            {--json : Tampilkan output JSON terstruktur}';

    protected $description = 'Dry-run pencocokan katalog IAK Sandbox dengan produk internal tanpa menulis ke database.';

    public function handle(IakCatalogMatcher $matcher): int
    {
        $catalogOption = $this->option('catalog');
        $priceList = null;

        if ($catalogOption !== null && trim((string) $catalogOption) !== '') {
            $loaded = $this->loadSafeLocalCatalog((string) $catalogOption);
            if ($loaded === null) {
                return self::FAILURE;
            }
            $priceList = $loaded;
        }

        $products = Product::query()
            ->with('game')
            ->orderBy('game_id')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $report = $matcher->match($products, $priceList);

        if ($this->option('json')) {
            $this->line((string) json_encode($report->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        $this->line("Status: {$report->statusCode}");

        $rows = array_map(static function ($candidate): array {
            $item = $candidate->matchedItem;

            return [
                $candidate->internalProductId,
                $candidate->gameName,
                $candidate->internalProductName,
                $candidate->internalPrice,
                $item?->productCode ?? '-',
                $item?->productDescription ?? '-',
                $item !== null ? "{$item->productNominal} | {$item->productPrice} | {$item->productType} | {$item->status}" : '-',
                $candidate->matchStatus->value,
                implode(', ', $candidate->evidence) ?: '-',
                implode(', ', $candidate->unresolvedIssues) ?: '-',
            ];
        }, $report->candidates);

        $this->table(
            ['ID', 'Game', 'Product', 'Price', 'Candidate SKU', 'IAK Desc', 'IAK Nominal/Price/Type/Status', 'Match', 'Evidence', 'Unresolved'],
            $rows
        );

        $s = $report->summaryCounts;
        $this->line(sprintf(
            'Summary — Total: %d | VERIFIED_MATCH: %d | POSSIBLE_MATCH: %d | AMBIGUOUS: %d | NO_MATCH: %d | NOT_VERIFIED: %d | Collisions: %d | Invalid Entries: %d',
            $report->totalProducts,
            $s[IakCatalogMatchStatus::VERIFIED_MATCH->value] ?? 0,
            $s[IakCatalogMatchStatus::POSSIBLE_MATCH->value] ?? 0,
            $s[IakCatalogMatchStatus::AMBIGUOUS->value] ?? 0,
            $s[IakCatalogMatchStatus::NO_MATCH->value] ?? 0,
            $s[IakCatalogMatchStatus::NOT_VERIFIED->value] ?? 0,
            $report->collisionCount,
            $report->invalidCatalogEntries,
        ));

        return self::SUCCESS;
    }

    private function loadSafeLocalCatalog(string $relativePath): ?IakPriceListResult
    {
        if (
            str_contains($relativePath, "\0")
            || str_contains($relativePath, '..')
            || Str::startsWith($relativePath, ['/', '\\'])
            || preg_match('/^[A-Za-z]:/', $relativePath) === 1
        ) {
            $this->error('Path katalog tidak valid.');

            return null;
        }

        $baseDir = storage_path('app/iak-catalogs');
        $realBase = realpath($baseDir);
        if ($realBase === false || ! is_dir($realBase)) {
            $this->error('Direktori katalog lokal (storage/app/iak-catalogs) tidak tersedia.');

            return null;
        }

        $candidatePath = $realBase.DIRECTORY_SEPARATOR.ltrim($relativePath, '/\\');
        $realFile = realpath($candidatePath);

        if ($realFile === false || ! is_file($realFile) || ! str_starts_with($realFile, $realBase.DIRECTORY_SEPARATOR)) {
            $this->error('File katalog tidak ditemukan di dalam direktori yang diizinkan.');

            return null;
        }

        $fileSize = @filesize($realFile);
        if ($fileSize === false || $fileSize === 0 || $fileSize > self::MAX_CATALOG_BYTES) {
            $this->error('Ukuran file katalog tidak valid atau melebihi batas 5 MB.');

            return null;
        }

        // Bounded read to prevent TOCTOU memory exhaustion if the file grows after filesize().
        $rawContent = @file_get_contents($realFile, false, null, 0, self::MAX_CATALOG_BYTES + 1);
        if (! is_string($rawContent)) {
            $this->error('Gagal membaca file katalog.');

            return null;
        }

        $actualBytes = strlen($rawContent);
        if ($actualBytes === 0 || $actualBytes > self::MAX_CATALOG_BYTES) {
            $this->error('Ukuran file katalog tidak valid atau melebihi batas 5 MB.');

            return null;
        }

        $decoded = json_decode($rawContent, true, self::MAX_JSON_DEPTH);
        if (json_last_error() !== JSON_ERROR_NONE || ! is_array($decoded)) {
            $this->error('Format JSON katalog tidak valid atau melebihi batas kedalaman.');

            return null;
        }

        $rawItems = null;
        if (isset($decoded['data']['pricelist']) && is_array($decoded['data']['pricelist'])) {
            $rawItems = $decoded['data']['pricelist'];
        } elseif (isset($decoded['pricelist']) && is_array($decoded['pricelist'])) {
            $rawItems = $decoded['pricelist'];
        }

        if ($rawItems === null) {
            $this->error('Struktur pricelist tidak ditemukan pada file katalog.');

            return null;
        }

        $snapshotInvalidItems = $this->parseSnapshotInvalidItems($decoded['invalid_items'] ?? null);
        if ($snapshotInvalidItems === null) {
            $this->error('Struktur invalid_items pada snapshot katalog tidak valid.');

            return null;
        }

        return $this->parseCatalogItems($rawItems, $snapshotInvalidItems);
    }

    /**
     * Validasi ketat entri invalid_items dari snapshot export. Fail-closed: satu entri rusak menolak
     * seluruh snapshot, karena membuang entri dapat menyembunyikan collision SKU.
     *
     * @return list<array{index: int, product_code: ?string, reason: string}>|null
     */
    private function parseSnapshotInvalidItems(mixed $raw): ?array
    {
        if ($raw === null) {
            return [];
        }

        if (! is_array($raw) || count($raw) > self::MAX_SNAPSHOT_INVALID_ENTRIES) {
            return null;
        }

        $entries = [];

        foreach ($raw as $entry) {
            if (! is_array($entry)) {
                return null;
            }

            $index = $entry['index'] ?? null;
            if (! is_int($index) || $index < 0) {
                return null;
            }

            $code = $entry['product_code'] ?? null;
            if ($code !== null) {
                if (! is_string($code) || strlen($code) > self::MAX_PRODUCT_CODE_LENGTH) {
                    return null;
                }
                $code = trim($code);
                $code = $code === '' ? null : $code;
            }

            $reason = $entry['reason'] ?? null;
            if (! is_string($reason) || trim($reason) === '' || strlen($reason) > self::MAX_INVALID_REASON_LENGTH) {
                return null;
            }

            $entries[] = ['index' => $index, 'product_code' => $code, 'reason' => trim($reason)];
        }

        return $entries;
    }

    /**
     * Kept aligned with IakClient::normalizePriceList() so local snapshots never accept items rejected by the official normalizer.
     *
     * @param  array<int|string, mixed>  $rawItems
     * @param  list<array{index: int, product_code: ?string, reason: string}>  $snapshotInvalidItems
     */
    private function parseCatalogItems(array $rawItems, array $snapshotInvalidItems = []): IakPriceListResult
    {
        $items = [];
        $invalidItems = [];
        $seen = [];
        $duplicateCount = 0;
        $activeCount = 0;
        $nonActiveCount = 0;

        foreach (array_values($rawItems) as $index => $raw) {
            if (! is_array($raw)) {
                $invalidItems[] = ['index' => $index, 'product_code' => null, 'reason' => 'Invalid item'];

                continue;
            }

            $rawCode = $raw['product_code'] ?? null;
            $code = is_string($rawCode) || is_int($rawCode) ? trim((string) $rawCode) : '';
            if ($code === '' || strlen($code) > 100) {
                $invalidItems[] = [
                    'index' => $index,
                    'product_code' => $code !== '' ? Str::limit($code, 100, '') : null,
                    'reason' => 'Invalid product_code',
                ];

                continue;
            }

            if (isset($seen[$code])) {
                $duplicateCount++;
                $invalidItems[] = ['index' => $index, 'product_code' => $code, 'reason' => 'Duplicate product_code'];

                continue;
            }

            $desc = is_string($raw['product_description'] ?? null) ? trim($raw['product_description']) : '';
            if ($desc === '') {
                $invalidItems[] = ['index' => $index, 'product_code' => $code, 'reason' => 'Invalid product_description'];

                continue;
            }

            $normalizedPrice = $this->normalizePositiveDecimal($raw['product_price'] ?? null);
            if ($normalizedPrice === null) {
                $invalidItems[] = ['index' => $index, 'product_code' => $code, 'reason' => 'Invalid product_price'];

                continue;
            }

            $status = is_string($raw['status'] ?? null) ? strtolower(trim($raw['status'])) : '';
            if (! in_array($status, ['active', 'non active'], true)) {
                $invalidItems[] = ['index' => $index, 'product_code' => $code, 'reason' => 'Invalid status'];

                continue;
            }

            $seen[$code] = true;
            if ($status === 'active') {
                $activeCount++;
            } else {
                $nonActiveCount++;
            }

            $items[] = new IakPriceListItem(
                productCode: $code,
                productDescription: Str::limit($desc, 255, ''),
                productNominal: is_scalar($raw['product_nominal'] ?? null)
                    ? Str::limit(trim((string) $raw['product_nominal']), 255, '')
                    : '',
                productDetails: is_scalar($raw['product_details'] ?? null)
                    ? Str::limit(trim((string) $raw['product_details']), 255, '')
                    : '',
                productPrice: $normalizedPrice,
                productType: is_scalar($raw['product_type'] ?? null)
                    ? Str::limit(strtolower(trim((string) $raw['product_type'])), 64, '')
                    : '',
                productCategory: is_scalar($raw['product_category'] ?? null) && trim((string) $raw['product_category']) !== ''
                    ? Str::limit(trim((string) $raw['product_category']), 100, '')
                    : null,
                activePeriod: is_scalar($raw['active_period'] ?? null) && trim((string) $raw['active_period']) !== ''
                    ? Str::limit(trim((string) $raw['active_period']), 32, '')
                    : null,
                status: $status,
                iconUrl: null,
            );
        }

        foreach ($snapshotInvalidItems as $snapshotInvalid) {
            if (stripos($snapshotInvalid['reason'], 'dup') !== false) {
                $duplicateCount++;
            }
        }

        $invalidItems = array_merge($invalidItems, $snapshotInvalidItems);

        return new IakPriceListResult(
            items: $items,
            receivedCount: count($rawItems) + count($snapshotInvalidItems),
            validCount: count($items),
            invalidCount: count($invalidItems),
            duplicateCount: $duplicateCount,
            activeCount: $activeCount,
            nonActiveCount: $nonActiveCount,
            invalidItems: $invalidItems,
        );
    }

    private function normalizePositiveDecimal(mixed $value): ?string
    {
        if (is_bool($value) || (! is_int($value) && ! is_float($value) && ! is_string($value))) {
            return null;
        }

        $raw = trim((string) $value);
        if ($raw === '' || preg_match('/^\d+(?:\.\d{1,4})?$/', $raw) !== 1) {
            return null;
        }

        if ((float) $raw <= 0) {
            return null;
        }

        if (! str_contains($raw, '.')) {
            return $raw.'.00';
        }

        [$intPart, $decPart] = explode('.', $raw, 2);
        $decPadded = substr(str_pad($decPart, 2, '0'), 0, 2);

        return $intPart.'.'.$decPadded;
    }
}
