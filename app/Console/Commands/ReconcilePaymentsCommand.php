<?php

namespace App\Console\Commands;

use App\Services\PaymentReconciliationService;
use Illuminate\Console\Command;

class ReconcilePaymentsCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'payments:reconcile
        {--payment= : ID payment lokal yang akan direkonsiliasi}
        {--order= : Midtrans Order ID (midtrans_order_id) yang akan direkonsiliasi}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Rekonsiliasi status satu pembayaran lokal terhadap Midtrans Get Status API';

    public function handle(PaymentReconciliationService $reconciliationService): int
    {
        $rawPayment = $this->option('payment');
        $rawOrder = $this->option('order');

        if ($rawPayment === null && $rawOrder === null) {
            $this->error('Harap tentukan --payment=<id> atau --order=<midtrans_order_id>. Rekonsiliasi massal tidak diizinkan secara default.');

            return self::FAILURE;
        }

        $paymentId = null;
        if ($rawPayment !== null) {
            $trimmedPayment = trim((string) $rawPayment);
            if (! preg_match('/^[1-9]\d*$/', $trimmedPayment)) {
                $this->error('Nilai --payment harus berupa bilangan bulat positif.');

                return self::FAILURE;
            }

            $paymentId = (int) $trimmedPayment;
        }

        $midtransOrderId = null;
        if ($rawOrder !== null) {
            $trimmedOrder = trim((string) $rawOrder);
            if ($trimmedOrder === '') {
                $this->error('Nilai --order tidak boleh kosong.');

                return self::FAILURE;
            }

            $midtransOrderId = $trimmedOrder;
        }

        $result = $reconciliationService->reconcile($paymentId, $midtransOrderId);

        $this->table(
            ['Field', 'Nilai'],
            [
                ['Payment ID', (string) ($result['payment_id'] ?? '-')],
                ['Order Number', (string) ($result['order_number'] ?? '-')],
                ['Midtrans Order ID', (string) ($result['midtrans_order_id'] ?? '-')],
                ['Status Sebelumnya', $this->formatStatusPair($result['previous_payment_status'], $result['previous_order_status'])],
                ['Status Midtrans', (string) ($result['provider_status'] ?? '-')],
                ['Status Akhir', $this->formatStatusPair($result['final_payment_status'], $result['final_order_status'])],
                ['Hasil', $result['outcome']],
                ['Keterangan', (string) ($result['reason'] ?? '-')],
            ]
        );

        if (in_array($result['outcome'], ['processed', 'duplicate', 'already_reconciled'], true)) {
            $this->info('Rekonsiliasi selesai: '.($result['reason'] ?? $result['outcome']));

            return self::SUCCESS;
        }

        $this->warn('Rekonsiliasi membutuhkan perhatian atau gagal: '.($result['reason'] ?? $result['outcome']));

        return self::FAILURE;
    }

    private function formatStatusPair(?string $paymentStatus, ?string $orderStatus): string
    {
        if ($paymentStatus === null && $orderStatus === null) {
            return '-';
        }

        return sprintf(
            'payment: %s | order: %s',
            $paymentStatus ?? '-',
            $orderStatus ?? '-'
        );
    }
}
