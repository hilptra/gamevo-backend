<?php

namespace App\Console\Commands;

use App\Services\OrderService;
use Illuminate\Console\Command;

class ExpireUnpaidOrdersCommand extends Command
{
    protected $signature = 'orders:expire-unpaid
                            {--batch-size= : Maximum overdue orders fetched per database batch}';

    protected $description = 'Safely expire overdue unpaid orders after verifying payment and fulfillment state under lock';

    public function handle(OrderService $orderService): int
    {
        $rawBatchSize = $this->option('batch-size');
        $batchSize = null;

        if ($rawBatchSize !== null && $rawBatchSize !== '') {
            if (! is_numeric($rawBatchSize) || (int) $rawBatchSize <= 0) {
                $this->error('Opsi --batch-size harus berupa bilangan bulat positif.');

                return self::FAILURE;
            }

            $batchSize = (int) $rawBatchSize;
        }

        $result = $orderService->expireUnpaidOrders($batchSize);

        $this->info(sprintf(
            'Order expiration scan complete. scanned=%d expired=%d skipped=%d',
            $result['scanned'],
            $result['expired'],
            $result['skipped']
        ));

        return self::SUCCESS;
    }
}
