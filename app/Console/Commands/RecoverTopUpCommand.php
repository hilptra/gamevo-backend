<?php

namespace App\Console\Commands;

use App\Services\TopUp\TopUpRecoveryService;
use Illuminate\Console\Command;

class RecoverTopUpCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'topups:recover
        {--order= : Order number (order_number) yang proses top-up-nya akan dipulihkan}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Pemulihan proses top-up untuk satu order yang pembayarannya sudah PAID secara aman dan idempotent';

    public function handle(TopUpRecoveryService $recoveryService): int
    {
        $rawOrder = $this->option('order');

        if ($rawOrder === null) {
            $this->error('Harap tentukan --order=<order_number>. Pemulihan massal tidak diizinkan secara default.');

            return self::FAILURE;
        }

        $orderNumber = trim((string) $rawOrder);
        if ($orderNumber === '') {
            $this->error('Nilai --order tidak boleh kosong.');

            return self::FAILURE;
        }

        $result = $recoveryService->recover($orderNumber);

        $this->table(
            ['Field', 'Nilai'],
            [
                ['Order Number', (string) ($result['order_number'] ?? '-')],
                ['Order ID', $result['order_id'] !== null ? (string) $result['order_id'] : '-'],
                ['Payment Status', (string) ($result['payment_status'] ?? '-')],
                ['Status Sebelumnya', $this->formatStatusPair($result['previous_order_status'], $result['previous_top_up_status'])],
                ['Status Akhir', $this->formatStatusPair($result['final_order_status'], $result['final_top_up_status'])],
                ['Idempotency Key', (string) ($result['idempotency_key'] ?? '-')],
                ['Attempt Count', $result['attempt_count'] !== null ? (string) $result['attempt_count'] : '-'],
                ['Reconciliation Required', $result['reconciliation_required'] === null ? '-' : ($result['reconciliation_required'] ? 'true' : 'false')],
                ['Diterima Untuk Retry', $result['accepted'] ? 'ya' : 'tidak'],
                ['Hasil', $result['outcome']],
                ['Keterangan', $result['reason']],
            ]
        );

        if ($result['outcome'] === 'recovered') {
            $this->info('Pemulihan top-up berhasil: '.$result['reason']);

            return self::SUCCESS;
        }

        if ($result['accepted']) {
            $this->warn('Pemulihan top-up dijalankan, namun belum selesai: '.$result['reason']);

            return self::FAILURE;
        }

        $this->error('Pemulihan top-up ditolak: '.$result['reason']);

        return self::FAILURE;
    }

    private function formatStatusPair(?string $orderStatus, ?string $topUpStatus): string
    {
        if ($orderStatus === null && $topUpStatus === null) {
            return '-';
        }

        return sprintf(
            'order: %s | topup: %s',
            $orderStatus ?? '-',
            $topUpStatus ?? '-'
        );
    }
}
