<?php

namespace App\Services;

use App\Enums\PaymentStatus;
use App\Jobs\ProcessTopUp;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentWebhookLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class PaymentWebhookService
{
    public function hasRequiredFields(array $payload): bool
    {
        foreach (['order_id', 'status_code', 'gross_amount', 'signature_key', 'transaction_status'] as $field) {
            if (! isset($payload[$field]) || (is_string($payload[$field]) && trim($payload[$field]) === '')) {
                return false;
            }
        }

        return is_numeric($payload['gross_amount']);
    }

    public function isValidSignature(array $payload): bool
    {
        if (! $this->hasRequiredFields($payload)) {
            return false;
        }

        $serverKey = (string) config('services.midtrans.server_key');
        if ($serverKey === '') {
            return false;
        }

        $expectedSignature = hash(
            'sha512',
            $payload['order_id'].
            $payload['status_code'].
            $payload['gross_amount'].
            $serverKey
        );

        return hash_equals($expectedSignature, (string) $payload['signature_key']);
    }

    /**
     * Process a verified Midtrans webhook notification idempotently.
     *
     * @return string Outcome key: processed|duplicate|payment_not_found|amount_mismatch|invalid_status|invalid_transition
     */
    public function process(array $payload, PaymentWebhookLog $log): string
    {
        return DB::transaction(function () use ($payload, $log): string {
            /** @var Payment|null $payment */
            $payment = Payment::where('midtrans_order_id', (string) $payload['order_id'])
                ->lockForUpdate()
                ->first();

            if (! $payment) {
                Log::warning('Midtrans webhook received for unknown payment', [
                    'midtrans_order_id' => $payload['order_id'],
                    'webhook_log_id' => $log->id,
                ]);

                return 'payment_not_found';
            }

            /** @var Order $order */
            $order = Order::whereKey($payment->order_id)
                ->lockForUpdate()
                ->firstOrFail();

            if (! $this->amountsMatch((string) $payload['gross_amount'], (string) $payment->amount)) {
                Log::warning('Midtrans webhook gross_amount mismatch', [
                    'payment_id' => $payment->id,
                    'expected_amount' => $payment->amount,
                    'received_amount' => $payload['gross_amount'],
                    'webhook_log_id' => $log->id,
                ]);

                return 'amount_mismatch';
            }

            $transactionStatus = (string) $payload['transaction_status'];
            $fraudStatus = isset($payload['fraud_status']) ? (string) $payload['fraud_status'] : null;

            $targetStatus = PaymentStatus::fromMidtrans($transactionStatus, $fraudStatus);
            if ($targetStatus === null) {
                Log::warning('Midtrans webhook contains unsupported status combination', [
                    'payment_id' => $payment->id,
                    'transaction_status' => $transactionStatus,
                    'fraud_status' => $fraudStatus,
                    'webhook_log_id' => $log->id,
                ]);

                return 'invalid_status';
            }

            if ($payment->status === $targetStatus) {
                $log->update(['processed' => true, 'processed_at' => now()]);

                return 'duplicate';
            }

            if (! $payment->status->canTransitionTo($targetStatus)) {
                Log::info('Midtrans webhook transition ignored', [
                    'payment_id' => $payment->id,
                    'current_status' => $payment->status->value,
                    'target_status' => $targetStatus->value,
                    'webhook_log_id' => $log->id,
                ]);

                $log->update(['processed' => true, 'processed_at' => now()]);

                return 'invalid_transition';
            }

            $wasPaid = $payment->status === PaymentStatus::PAID;

            $payment->update([
                'status' => $targetStatus,
                'provider_status' => $transactionStatus,
                'fraud_status' => $fraudStatus,
                'midtrans_transaction_id' => $payload['transaction_id'] ?? $payment->midtrans_transaction_id,
                'payment_method' => $payload['payment_type'] ?? $payment->payment_method,
                'paid_at' => $targetStatus === PaymentStatus::PAID
                    ? ($payment->paid_at ?? now())
                    : $payment->paid_at,
            ]);

            if ($targetStatus === PaymentStatus::PAID && ! $wasPaid && $order->status === 'pending') {
                $order->update(['status' => 'paid']);
                ProcessTopUp::dispatch($order)->afterCommit();
            } elseif ($targetStatus === PaymentStatus::EXPIRED && $order->status === 'pending') {
                $order->update(['status' => 'expired']);
            } elseif (in_array($targetStatus, [PaymentStatus::FAILED, PaymentStatus::CANCELLED], true) && $order->status === 'pending') {
                $order->update(['status' => 'failed']);
            }

            $log->update(['processed' => true, 'processed_at' => now()]);

            return 'processed';
        });
    }

    /**
     * Decimal-safe comparison in minor currency units (2 decimal places) without floating-point arithmetic.
     */
    private function amountsMatch(string $received, string $expected): bool
    {
        $normalize = static function (string $value): ?string {
            $trimmed = trim($value);
            if (! preg_match('/^\d+(?:\.\d+)?$/', $trimmed)) {
                return null;
            }

            [$whole, $fraction] = array_pad(explode('.', $trimmed, 2), 2, '');
            $whole = ltrim($whole, '0') ?: '0';
            $fraction = substr(str_pad($fraction, 2, '0'), 0, 2);

            return $whole.'.'.$fraction;
        };

        $normalizedReceived = $normalize($received);
        $normalizedExpected = $normalize($expected);

        if ($normalizedReceived === null || $normalizedExpected === null) {
            return false;
        }

        return $normalizedReceived === $normalizedExpected;
    }
}
