<?php

namespace App\Services\TopUp\Iak;

use RuntimeException;

/**
 * Menulis snapshot Price List IAK Sandbox (hasil normalisasi) ke storage/app/iak-catalogs/.
 *
 * Mekanisme publish:
 *  1. Seluruh isi ditulis ke file sementara (exclusive-create) di direktori yang sama.
 *  2. File sementara dipublikasikan ke nama final dengan hard link (`link()`), yang gagal jika
 *     nama final sudah ada sehingga snapshot lama tidak pernah tertimpa (no-overwrite, atomic
 *     pada filesystem yang mendukung hard link).
 *  3. Jika hard link tidak didukung, fallback ke exclusive-create (`fopen(..., 'xb')`) pada nama
 *     final. Fallback ini tetap tidak menimpa file lama, tetapi TIDAK atomic: file parsial bisa
 *     terlihat singkat selama penulisan, dan dihapus bila penulisan gagal.
 *
 * Nama file dibuat server; tidak ada input path atau filename dari luar.
 */
class IakPriceListSnapshotExporter
{
    /** Batas ukuran snapshot; harus identik dengan batas baca IakCatalogMatchCommand. */
    public const MAX_SNAPSHOT_BYTES = 5242880;

    private const SNAPSHOT_DIRECTORY = 'iak-catalogs';

    private const MAX_PUBLISH_ATTEMPTS = 5;

    private const MAX_INVALID_REASON_LENGTH = 200;

    private const MAX_PRODUCT_CODE_LENGTH = 100;

    /**
     * @return array{filename: string, path: string}
     */
    public function export(IakPriceListResult $result, string $statusFilter): array
    {
        $safeStatus = $this->filenameStatus($statusFilter);

        if ($result->items === []) {
            throw new RuntimeException(
                'Katalog Price List IAK kosong atau tidak memiliki item valid; snapshot tidak dibuat.'
            );
        }

        $encoded = json_encode(
            $this->buildSanitizedPayload($result, $safeStatus === 'non-active' ? 'non active' : $safeStatus),
            JSON_UNESCAPED_SLASHES
        );

        if (! is_string($encoded)) {
            throw new RuntimeException('Gagal mengodekan snapshot katalog IAK ke format JSON.');
        }

        if (strlen($encoded) > self::MAX_SNAPSHOT_BYTES) {
            throw new RuntimeException(
                'Snapshot katalog IAK melebihi batas 5 MB yang dapat dibaca iak:catalog-match; snapshot tidak dibuat.'
            );
        }

        $directory = $this->resolveTargetDirectory();
        $timestamp = now()->format('Ymd-His');
        $tempPath = null;

        try {
            $tempPath = $this->writeTemporaryFile($directory, $encoded);

            for ($attempt = 0; $attempt < self::MAX_PUBLISH_ATTEMPTS; $attempt++) {
                $suffix = $attempt === 0 ? '' : '-'.bin2hex(random_bytes(3));
                $filename = "iak-sandbox-{$safeStatus}-{$timestamp}{$suffix}.json";
                $finalPath = $directory.DIRECTORY_SEPARATOR.$filename;

                if ($this->publishWithoutOverwrite($tempPath, $finalPath, $encoded)) {
                    return ['filename' => $filename, 'path' => $finalPath];
                }
            }
        } finally {
            if ($tempPath !== null && file_exists($tempPath)) {
                @unlink($tempPath);
            }
        }

        throw new RuntimeException('Gagal membuat nama file snapshot katalog IAK yang unik.');
    }

    /**
     * Direktori induk (storage/app). Dapat di-override untuk pengujian terisolasi.
     */
    protected function appStoragePath(): string
    {
        return storage_path('app');
    }

    /**
     * Exclusive-create: gagal jika file sudah ada.
     *
     * @return resource|false
     */
    protected function openExclusive(string $path)
    {
        return @fopen($path, 'xb');
    }

    /**
     * Menulis seluruh data (menangani short write) lalu flush.
     *
     * @param  resource  $handle
     */
    protected function writeStream($handle, string $data): bool
    {
        $total = strlen($data);
        $offset = 0;

        while ($offset < $total) {
            $chunk = @fwrite($handle, substr($data, $offset));
            if ($chunk === false || $chunk === 0) {
                return false;
            }
            $offset += $chunk;
        }

        return @fflush($handle);
    }

    private function filenameStatus(string $statusFilter): string
    {
        return match (strtolower(trim($statusFilter))) {
            'all' => 'all',
            'active' => 'active',
            'non active', 'non-active' => 'non-active',
            default => throw new RuntimeException('Status filter snapshot katalog IAK tidak valid.'),
        };
    }

    private function resolveTargetDirectory(): string
    {
        $appReal = realpath($this->appStoragePath());
        if ($appReal === false || ! is_dir($appReal)) {
            throw new RuntimeException('Direktori storage/app tidak tersedia.');
        }

        $target = $appReal.DIRECTORY_SEPARATOR.self::SNAPSHOT_DIRECTORY;

        if (is_link($target)) {
            throw new RuntimeException('Direktori snapshot katalog IAK tidak boleh berupa symlink.');
        }

        if (! file_exists($target) && ! @mkdir($target, 0700) && ! is_dir($target)) {
            throw new RuntimeException('Gagal membuat direktori snapshot katalog IAK (periksa izin tulis).');
        }

        $realTarget = realpath($target);
        if ($realTarget === false || ! is_dir($realTarget) || dirname($realTarget) !== $appReal) {
            throw new RuntimeException('Direktori snapshot katalog IAK berada di luar storage/app.');
        }

        return $realTarget;
    }

    private function writeTemporaryFile(string $directory, string $encoded): string
    {
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $tempPath = $directory.DIRECTORY_SEPARATOR.'.iak-snapshot-'.bin2hex(random_bytes(8)).'.tmp';
            $handle = $this->openExclusive($tempPath);

            if ($handle === false) {
                if (file_exists($tempPath)) {
                    continue; // nama sementara bentrok, coba nama lain
                }

                // Bukan collision: izin tulis atau disk bermasalah, jangan di-retry.
                throw new RuntimeException(
                    'Gagal membuat file sementara snapshot katalog IAK (periksa izin tulis atau ruang disk).'
                );
            }

            $this->writeAndClose($handle, $tempPath, $encoded);
            @chmod($tempPath, 0600);

            return $tempPath;
        }

        throw new RuntimeException('Gagal membuat file sementara snapshot katalog IAK yang unik.');
    }

    /**
     * @return bool true jika terpublikasi, false jika nama final sudah dipakai (collision)
     */
    private function publishWithoutOverwrite(string $tempPath, string $finalPath, string $encoded): bool
    {
        if (file_exists($finalPath)) {
            return false;
        }

        if (@link($tempPath, $finalPath)) {
            return true;
        }

        if (file_exists($finalPath)) {
            return false;
        }

        // Fallback non-atomic (hard link tidak didukung): exclusive-create pada nama final.
        $handle = $this->openExclusive($finalPath);
        if ($handle === false) {
            if (file_exists($finalPath)) {
                return false;
            }

            throw new RuntimeException(
                'Gagal membuat file snapshot katalog IAK (periksa izin tulis atau ruang disk).'
            );
        }

        $this->writeAndClose($handle, $finalPath, $encoded);
        @chmod($finalPath, 0600);

        return true;
    }

    /**
     * Menulis lalu menutup handle SEBELUM cleanup; file parsial dihapus bila gagal.
     *
     * @param  resource  $handle
     */
    private function writeAndClose($handle, string $path, string $data): void
    {
        try {
            $written = $this->writeStream($handle, $data);
        } catch (\Throwable) {
            $written = false;
        }

        $closed = is_resource($handle) ? @fclose($handle) : true;

        if (! $written || ! $closed) {
            @unlink($path);

            throw new RuntimeException('Gagal menulis snapshot katalog IAK secara lengkap; file parsial dihapus.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function buildSanitizedPayload(IakPriceListResult $result, string $statusFilter): array
    {
        $pricelist = array_map(static fn (IakPriceListItem $item): array => [
            'product_code' => $item->productCode,
            'product_description' => $item->productDescription,
            'product_nominal' => $item->productNominal,
            'product_details' => $item->productDetails,
            'product_price' => $item->productPrice,
            'product_type' => $item->productType,
            'product_category' => $item->productCategory,
            'active_period' => $item->activePeriod,
            'status' => $item->status,
            'icon_url' => $item->iconUrl,
        ], $result->items);

        return [
            'metadata' => [
                'source' => 'iak_sandbox',
                'status_filter' => $statusFilter,
                'exported_at' => now()->toIso8601String(),
                'received_count' => $result->receivedCount,
                'valid_count' => $result->validCount,
                'invalid_count' => $result->invalidCount,
                'duplicate_count' => $result->duplicateCount,
                'active_count' => $result->activeCount,
                'non_active_count' => $result->nonActiveCount,
            ],
            'data' => [
                'pricelist' => $pricelist,
            ],
            'invalid_items' => $this->sanitizeInvalidItems($result->invalidItems),
        ];
    }

    /**
     * Hanya index, product_code, dan reason (dibatasi); tidak pernah raw payload.
     *
     * @param  array<int, mixed>  $invalidItems
     * @return list<array{index: int, product_code: ?string, reason: string}>
     */
    private function sanitizeInvalidItems(array $invalidItems): array
    {
        $sanitized = [];

        foreach ($invalidItems as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $code = $entry['product_code'] ?? null;
            $code = is_string($code) && trim($code) !== ''
                ? substr(trim($code), 0, self::MAX_PRODUCT_CODE_LENGTH)
                : null;

            $reason = is_string($entry['reason'] ?? null) ? trim($entry['reason']) : '';

            $sanitized[] = [
                'index' => is_int($entry['index'] ?? null) && $entry['index'] >= 0 ? $entry['index'] : 0,
                'product_code' => $code,
                'reason' => $reason !== '' ? substr($reason, 0, self::MAX_INVALID_REASON_LENGTH) : 'invalid',
            ];
        }

        return $sanitized;
    }
}
