<?php

namespace App\Console\Commands;

use App\Services\TopUp\Iak\IakClient;
use App\Services\TopUp\Iak\IakPriceListSnapshotExporter;
use Illuminate\Console\Command;
use Throwable;

class IakPriceListCommand extends Command
{
    protected $signature = 'iak:price-list
                            {--status=active : Status produk IAK (active, all, non-active)}
                            {--export : Ekspor snapshot katalog ter-normalisasi ke storage/app/iak-catalogs/}';

    protected $description = 'Ambil dan tampilkan preview read-only katalog Price List IAK Sandbox tanpa mengubah database.';

    public function handle(IakClient $client, IakPriceListSnapshotExporter $exporter): int
    {
        $rawStatus = strtolower(trim((string) ($this->option('status') ?? 'active')));
        $apiStatus = $rawStatus === 'non-active' ? 'non active' : $rawStatus;

        try {
            $result = $client->fetchPriceList($apiStatus);
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if ($result->isEmpty()) {
            $this->info('Katalog Price List IAK Sandbox kosong untuk filter status tersebut.');
        } else {
            $rows = array_map(static fn ($item): array => [
                $item->productCode,
                $item->productDescription,
                $item->productNominal,
                $item->productPrice,
                $item->productType,
                $item->productCategory ?? '-',
                $item->activePeriod ?? '-',
                $item->status,
                $item->iconUrl ?? '-',
            ], $result->items);

            $this->table(
                ['Code', 'Description', 'Nominal', 'Price', 'Type', 'Category', 'Active Period', 'Status', 'Icon URL'],
                $rows
            );
        }

        $this->line(sprintf(
            'Summary — Received: %d | Valid: %d | Invalid: %d | Duplicates: %d | Active: %d | Non-active: %d',
            $result->receivedCount,
            $result->validCount,
            $result->invalidCount,
            $result->duplicateCount,
            $result->activeCount,
            $result->nonActiveCount,
        ));

        if ($result->invalidCount > 0 || $result->duplicateCount > 0) {
            $this->warn('Terdapat item invalid atau duplikat pada respons Price List; item tersebut tidak dimasukkan ke daftar SKU valid.');
        }

        if ($this->option('export')) {
            try {
                $exported = $exporter->export($result, $apiStatus);
            } catch (Throwable $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            }

            $this->info("Snapshot exported: {$exported['filename']}");
            $this->line("Dry-run command: php artisan iak:catalog-match --dry-run --catalog={$exported['filename']} --json");
        }

        return self::SUCCESS;
    }
}
