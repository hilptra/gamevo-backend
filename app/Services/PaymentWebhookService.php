<?php

namespace App\Services;

use App\Enums\PaymentStatus;
use App\Exceptions\PaymentGatewayException;
use App\Jobs\ProcessTopUp;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentWebhookLog;
use App\Models\TopUpTransaction;
use App\Services\Midtrans\MidtransSandboxConfig;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class PaymentWebhookService
{
    public function __construct(
        private ?MidtransSandboxConfig $sandboxConfig = null,
    ) {}

    public function hasRequiredFields(array $payload): bool
    {
        foreach (['order_id', 'status_code', 'signature_key', 'transaction_status'] as $field) {
            if (! isset($payload[$field]) || ! is_string($payload[$field]) || trim($payload[$field]) === '') {
                return false;
            }
        }

        if (! isset($payload['gross_amount'])) {
            return false;
        }

        $grossAmount = $payload['gross_amount'];

        if (! is_string($grossAmount) && ! is_int($grossAmount) && ! is_float($grossAmount)) {
            return false;
        }

        return is_numeric($grossAmount)
            && preg_match('/^\d+(?:\.\d+)?$/', trim((string) $grossAmount)) === 1;
    }

    public function isValidSignature(array $payload): bool
    {
        if (! $this->hasRequiredFields($payload)) {
            return false;
        }

        try {
            $signatureSecret = ($this->sandboxConfig ??= new MidtransSandboxConfig)->validatedSandboxSignatureSecret();
        } catch (PaymentGatewayException) {
            return false;
        }

        $expectedSignature = hash(
            'sha512',
            $payload['order_id'].
            $payload['status_code'].
            $payload['gross_amount'].
            $signatureSecret
        );

        return hash_equals($expectedSignature, (string) $payload['signature_key']);
    }

    /**
     * Process a verified Midtrans webhook notification idempotently.
     *
     * @return string Outcome key: processed|duplicate|payment_not_found|amount_mismatch|invalid_status|invalid_transition|late_settlement_requires_review|order_id_mismatch|invalid_currency|reference_mismatch
     */
    public function process(array $payload, PaymentWebhookLog $log): string
    {
        $result = $this->applyStatusPayload($payload, $log, false);

        return $result['outcome'];
    }

    /**
     * Shared atomic and idempotent processor for Midtrans status payloads (webhook or Get Status API).
     *
     * @param  array<string, mixed>  $payload
     * @return array{
     *     outcome: string,
     *     payment_id: int|null,
     *     order_id: int|null,
     *     order_number: string|null,
     *     midtrans_order_id: string|null,
     *     previous_payment_status: string|null,
     *     final_payment_status: string|null,
     *     previous_order_status: string|null,
     *     final_order_status: string|null,
     *     provider_status: string|null,
     *     reason: string|null
     * }
     */
    public function applyStatusPayload(
        array $payload,
        ?PaymentWebhookLog $log = null,
        bool $requireIdrCurrency = false,
        ?string $expectedMidtransOrderId = null
    ): array {
        $midtransOrderId = isset($payload['order_id']) && is_scalar($payload['order_id'])
            ? trim((string) $payload['order_id'])
            : '';

        if ($midtransOrderId === '') {
            return $this->buildResult(
                outcome: 'order_id_mismatch',
                reason: 'Order ID pada respons Midtrans tidak tersedia atau tidak valid.'
            );
        }

        if ($expectedMidtransOrderId !== null && $midtransOrderId !== $expectedMidtransOrderId) {
            Log::warning('Midtrans status order_id mismatch', [
                'expected_midtrans_order_id' => $expectedMidtransOrderId,
                'received_midtrans_order_id' => $midtransOrderId,
            ]);

            return $this->buildResult(
                outcome: 'order_id_mismatch',
                midtransOrderId: $midtransOrderId,
                reason: 'Order ID pada respons Midtrans tidak sesuai dengan payment lokal.'
            );
        }

        $currencyProvided = array_key_exists('currency', $payload);

        if ($requireIdrCurrency || $currencyProvided) {
            $currency = isset($payload['currency']) && is_string($payload['currency'])
                ? strtoupper(trim($payload['currency']))
                : '';

            if ($currency !== 'IDR') {
                Log::warning('Midtrans status currency is invalid or not IDR', [
                    'midtrans_order_id' => $midtransOrderId,
                    'currency' => is_scalar($payload['currency'] ?? null)
                        ? (string) $payload['currency']
                        : get_debug_type($payload['currency'] ?? null),
                ]);

                return $this->buildResult(
                    outcome: 'invalid_currency',
                    midtransOrderId: $midtransOrderId,
                    reason: 'Currency transaksi tidak valid atau bukan IDR.'
                );
            }
        }

        $lookupPayment = Payment::query()
            ->select(['id', 'order_id', 'midtrans_order_id'])
            ->where('midtrans_order_id', $midtransOrderId)
            ->first();

        if (! $lookupPayment || $lookupPayment->order_id === null) {
            Log::warning('Midtrans webhook received for unknown payment', [
                'midtrans_order_id' => $midtransOrderId,
                'webhook_log_id' => $log?->id,
            ]);

            return $this->buildResult(
                outcome: 'payment_not_found',
                midtransOrderId: $midtransOrderId,
                reason: 'Payment tidak ditemukan di database lokal.'
            );
        }

        $expectedOrderId = (int) $lookupPayment->order_id;
        $expectedPaymentId = (int) $lookupPayment->id;

        return DB::transaction(function () use ($payload, $log, $midtransOrderId, $expectedOrderId, $expectedPaymentId): array {
            /** @var Order|null $order */
            $order = Order::whereKey($expectedOrderId)
                ->lockForUpdate()
                ->first();

            if (! $order) {
                Log::warning('Midtrans webhook order not found during locking', [
                    'expected_order_id' => $expectedOrderId,
                    'expected_payment_id' => $expectedPaymentId,
                    'midtrans_order_id' => $midtransOrderId,
                    'webhook_log_id' => $log?->id,
                ]);

                return $this->buildResult(
                    outcome: 'payment_not_found',
                    midtransOrderId: $midtransOrderId,
                    reason: 'Order terkait payment tidak ditemukan di database lokal.'
                );
            }

            /** @var Payment|null $payment */
            $payment = Payment::whereKey($expectedPaymentId)
                ->lockForUpdate()
                ->first();

            if (! $payment) {
                Log::warning('Midtrans webhook payment not found during locking', [
                    'expected_order_id' => $expectedOrderId,
                    'expected_payment_id' => $expectedPaymentId,
                    'midtrans_order_id' => $midtransOrderId,
                    'webhook_log_id' => $log?->id,
                ]);

                return $this->buildResult(
                    outcome: 'payment_not_found',
                    order: $order,
                    midtransOrderId: $midtransOrderId,
                    reason: 'Payment tidak ditemukan di database lokal.'
                );
            }

            if (
                (int) $payment->order_id !== (int) $order->id
                || (int) $payment->order_id !== $expectedOrderId
                || (string) $payment->midtrans_order_id !== $midtransOrderId
            ) {
                Log::warning('Midtrans webhook payment-order relation mismatch detected after locking', [
                    'expected_order_id' => $expectedOrderId,
                    'actual_order_id' => $payment->order_id,
                    'expected_midtrans_order_id' => $midtransOrderId,
                    'actual_midtrans_order_id' => $payment->midtrans_order_id,
                    'payment_id' => $payment->id,
                    'webhook_log_id' => $log?->id,
                ]);

                return $this->buildResult(
                    outcome: 'order_id_mismatch',
                    payment: $payment,
                    order: $order,
                    previousPaymentStatus: $payment->status->value,
                    previousOrderStatus: $order->status,
                    reason: 'Relasi order atau midtrans_order_id pada payment berubah dan tidak konsisten.'
                );
            }

            $previousPaymentStatus = $payment->status->value;
            $previousOrderStatus = $order->status;

            $receivedAmount = isset($payload['gross_amount']) && is_scalar($payload['gross_amount'])
                ? (string) $payload['gross_amount']
                : '';

            if ($receivedAmount === '' || ! $this->amountsMatch($receivedAmount, (string) $payment->amount)) {
                Log::warning('Midtrans webhook gross_amount mismatch', [
                    'payment_id' => $payment->id,
                    'expected_amount' => $payment->amount,
                    'received_amount' => $receivedAmount,
                    'webhook_log_id' => $log?->id,
                ]);

                return $this->buildResult(
                    outcome: 'amount_mismatch',
                    payment: $payment,
                    order: $order,
                    previousPaymentStatus: $previousPaymentStatus,
                    previousOrderStatus: $previousOrderStatus,
                    reason: 'Nominal gross_amount tidak sesuai dengan nominal payment lokal.'
                );
            }

            $transactionStatus = isset($payload['transaction_status']) && is_scalar($payload['transaction_status'])
                ? trim((string) $payload['transaction_status'])
                : '';
            $fraudStatus = isset($payload['fraud_status']) && is_scalar($payload['fraud_status']) && trim((string) $payload['fraud_status']) !== ''
                ? trim((string) $payload['fraud_status'])
                : null;

            $targetStatus = PaymentStatus::fromMidtrans($transactionStatus, $fraudStatus);
            if ($targetStatus === null) {
                Log::warning('Midtrans webhook contains unsupported status combination', [
                    'payment_id' => $payment->id,
                    'transaction_status' => $transactionStatus,
                    'fraud_status' => $fraudStatus,
                    'webhook_log_id' => $log?->id,
                ]);

                return $this->buildResult(
                    outcome: 'invalid_status',
                    payment: $payment,
                    order: $order,
                    previousPaymentStatus: $previousPaymentStatus,
                    previousOrderStatus: $previousOrderStatus,
                    providerStatus: $transactionStatus !== '' ? $transactionStatus : null,
                    reason: 'Status transaksi atau fraud_status Midtrans tidak dikenali.'
                );
            }

            $incomingTransactionId = isset($payload['transaction_id']) && is_scalar($payload['transaction_id']) && trim((string) $payload['transaction_id']) !== ''
                ? trim((string) $payload['transaction_id'])
                : null;

            if (
                $payment->midtrans_transaction_id !== null
                && $incomingTransactionId !== null
                && $payment->midtrans_transaction_id !== $incomingTransactionId
            ) {
                Log::warning('Midtrans transaction_id mismatch', [
                    'payment_id' => $payment->id,
                    'expected_transaction_id' => $payment->midtrans_transaction_id,
                    'received_transaction_id' => $incomingTransactionId,
                    'webhook_log_id' => $log?->id,
                ]);

                return $this->buildResult(
                    outcome: 'reference_mismatch',
                    payment: $payment,
                    order: $order,
                    previousPaymentStatus: $previousPaymentStatus,
                    previousOrderStatus: $previousOrderStatus,
                    providerStatus: $transactionStatus,
                    reason: 'Referensi transaction_id Midtrans tidak sesuai dengan catatan payment lokal.'
                );
            }

            $incomingPaymentType = isset($payload['payment_type']) && is_scalar($payload['payment_type']) && trim((string) $payload['payment_type']) !== ''
                ? trim((string) $payload['payment_type'])
                : null;

            if ($payment->status === $targetStatus) {
                if ($targetStatus === PaymentStatus::PAID && ! in_array($order->status, ['paid', 'processing', 'success'], true)) {
                    Log::warning('Settlement received for PAID payment while order remains non-paid; manual review required', [
                        'payment_id' => $payment->id,
                        'order_id' => $order->id,
                        'order_status' => $order->status,
                        'webhook_log_id' => $log?->id,
                    ]);

                    $this->markWebhookLogProcessed($log);

                    return $this->buildResult(
                        outcome: 'late_settlement_requires_review',
                        payment: $payment,
                        order: $order,
                        previousPaymentStatus: $previousPaymentStatus,
                        previousOrderStatus: $previousOrderStatus,
                        providerStatus: $transactionStatus,
                        reason: 'Payment sudah berstatus paid, tetapi order masih berstatus non-paid dan membutuhkan penanganan manual.'
                    );
                }

                if ($targetStatus === PaymentStatus::PENDING) {
                    $payment = $this->syncPendingMetadata(
                        payment: $payment,
                        transactionStatus: $transactionStatus,
                        incomingTransactionId: $incomingTransactionId,
                        incomingPaymentType: $incomingPaymentType,
                    );
                }

                $this->markWebhookLogProcessed($log);

                return $this->buildResult(
                    outcome: 'duplicate',
                    payment: $payment,
                    order: $order,
                    previousPaymentStatus: $previousPaymentStatus,
                    previousOrderStatus: $previousOrderStatus,
                    providerStatus: $transactionStatus,
                    reason: $targetStatus === PaymentStatus::PENDING
                        ? 'Pembayaran masih berstatus pending di Midtrans.'
                        : 'Status pembayaran sudah sinkron (idempotent).'
                );
            }

            if (! $payment->status->canTransitionTo($targetStatus)) {
                $isLateSettlement = $targetStatus === PaymentStatus::PAID && $payment->status->isTerminal();

                if ($isLateSettlement && in_array($payment->status, [PaymentStatus::CANCELLED, PaymentStatus::EXPIRED, PaymentStatus::FAILED], true)) {
                    $updates = [];

                    if ($payment->provider_status !== Payment::PROVIDER_STATUS_LATE_SETTLEMENT) {
                        $updates['provider_status'] = Payment::PROVIDER_STATUS_LATE_SETTLEMENT;
                    }

                    if ($payment->midtrans_transaction_id === null && $incomingTransactionId !== null) {
                        $updates['midtrans_transaction_id'] = $incomingTransactionId;
                    }

                    if ($payment->payment_method === null && $incomingPaymentType !== null) {
                        $updates['payment_method'] = $incomingPaymentType;
                    }

                    if ($updates !== []) {
                        $payment->update($updates);
                        $payment = $payment->fresh();
                    }

                    Log::warning('Late settlement reported on terminal cancelled/expired/failed payment; persisted manual reconciliation marker', [
                        'order_id' => $order->id,
                        'payment_id' => $payment->id,
                        'midtrans_order_id' => $payment->midtrans_order_id,
                        'midtrans_transaction_id' => $payment->midtrans_transaction_id,
                        'payment_status' => $payment->status->value,
                        'order_status' => $order->status,
                        'webhook_log_id' => $log?->id,
                    ]);

                    $this->markWebhookLogProcessed($log);

                    return $this->buildResult(
                        outcome: 'late_settlement_requires_review',
                        payment: $payment,
                        order: $order,
                        previousPaymentStatus: $previousPaymentStatus,
                        previousOrderStatus: $previousOrderStatus,
                        providerStatus: $payment->provider_status,
                        reason: 'Late settlement pada payment berstatus terminal membutuhkan penanganan manual.'
                    );
                }

                Log::info('Midtrans webhook transition ignored', [
                    'payment_id' => $payment->id,
                    'current_status' => $payment->status->value,
                    'target_status' => $targetStatus->value,
                    'late_settlement' => $isLateSettlement,
                    'webhook_log_id' => $log?->id,
                ]);

                $this->markWebhookLogProcessed($log);

                return $this->buildResult(
                    outcome: $isLateSettlement ? 'late_settlement_requires_review' : 'invalid_transition',
                    payment: $payment,
                    order: $order,
                    previousPaymentStatus: $previousPaymentStatus,
                    previousOrderStatus: $previousOrderStatus,
                    providerStatus: $transactionStatus,
                    reason: $isLateSettlement
                        ? 'Late settlement pada payment berstatus terminal membutuhkan penanganan manual.'
                        : 'Transisi status tidak diizinkan oleh state machine.'
                );
            }

            $wasPaid = $payment->status === PaymentStatus::PAID;

            $payment->update([
                'status' => $targetStatus,
                'provider_status' => $transactionStatus,
                'fraud_status' => $fraudStatus,
                'midtrans_transaction_id' => $incomingTransactionId ?? $payment->midtrans_transaction_id,
                'payment_method' => $incomingPaymentType ?? $payment->payment_method,
                'paid_at' => $targetStatus === PaymentStatus::PAID
                    ? ($payment->paid_at ?? now())
                    : $payment->paid_at,
            ]);

            $outcome = 'processed';
            $reason = 'Status pembayaran berhasil diperbarui.';

            if ($targetStatus === PaymentStatus::PAID && ! $wasPaid) {
                if ($order->status === 'pending') {
                    $order->update(['status' => 'paid']);
                    ProcessTopUp::dispatch($order)->afterCommit();
                } elseif (! in_array($order->status, ['paid', 'processing', 'success'], true)) {
                    Log::warning('Late settlement detected on non-pending order; manual handling required', [
                        'payment_id' => $payment->id,
                        'order_id' => $order->id,
                        'order_status' => $order->status,
                        'webhook_log_id' => $log?->id,
                    ]);

                    $outcome = 'late_settlement_requires_review';
                    $reason = 'Payment tercatat paid, tetapi order sudah berstatus non-pending dan membutuhkan penanganan manual.';
                }
            } elseif ($targetStatus === PaymentStatus::EXPIRED && $order->status === 'pending') {
                if ($order->isExpired()) {
                    $order->update([
                        'status' => 'expired',
                        'cancelled_at' => $order->cancelled_at ?? now(),
                        'cancellation_reason' => $order->cancellation_reason ?? Order::CANCELLATION_REASON_PAYMENT_EXPIRED,
                    ]);
                } elseif ($order->expires_at === null) {
                    $order->update(['status' => 'expired']);
                }
            } elseif (in_array($targetStatus, [PaymentStatus::FAILED, PaymentStatus::CANCELLED], true) && $order->status === 'pending') {
                $order->update(['status' => 'failed']);
            } elseif ($targetStatus === PaymentStatus::REFUNDED) {
                /** @var TopUpTransaction|null $topUpTransaction */
                $topUpTransaction = TopUpTransaction::where('order_id', $order->id)
                    ->lockForUpdate()
                    ->first();

                $fulfillmentStarted = in_array($order->status, ['processing', 'success'], true)
                    || ($topUpTransaction !== null && (
                        $topUpTransaction->status !== 'pending'
                        || $topUpTransaction->submitted_at !== null
                        || $topUpTransaction->attempt_count > 0
                        || $topUpTransaction->reconciliation_required
                    ));

                if ($fulfillmentStarted) {
                    if ($topUpTransaction !== null && $topUpTransaction->status !== 'success' && ! $topUpTransaction->reconciliation_required) {
                        $topUpTransaction->update(['reconciliation_required' => true]);
                    }

                    Log::warning('Payment refunded after top-up fulfillment already started or completed; manual review required', [
                        'payment_id' => $payment->id,
                        'order_id' => $order->id,
                        'order_number' => $order->order_number,
                        'order_status' => $order->status,
                        'top_up_transaction_id' => $topUpTransaction?->id,
                        'top_up_status' => $topUpTransaction?->status,
                        'webhook_log_id' => $log?->id,
                    ]);

                    $outcome = 'refund_requires_review';
                    $reason = 'Payment tercatat refunded, tetapi fulfillment top-up sudah berjalan atau selesai dan membutuhkan pemeriksaan manual.';
                } elseif (in_array($order->status, ['pending', 'paid'], true)) {
                    $order->update(['status' => 'failed']);
                }
            }

            $this->markWebhookLogProcessed($log);

            return $this->buildResult(
                outcome: $outcome,
                payment: $payment->fresh(),
                order: $order->fresh(),
                previousPaymentStatus: $previousPaymentStatus,
                previousOrderStatus: $previousOrderStatus,
                providerStatus: $transactionStatus,
                reason: $reason
            );
        });
    }

    private function syncPendingMetadata(
        Payment $payment,
        string $transactionStatus,
        ?string $incomingTransactionId,
        ?string $incomingPaymentType
    ): Payment {
        $updates = [];

        if ($transactionStatus !== '' && $payment->provider_status !== $transactionStatus) {
            $updates['provider_status'] = $transactionStatus;
        }

        if ($payment->midtrans_transaction_id === null && $incomingTransactionId !== null) {
            $updates['midtrans_transaction_id'] = $incomingTransactionId;
        }

        if ($payment->payment_method === null && $incomingPaymentType !== null) {
            $updates['payment_method'] = $incomingPaymentType;
        }

        if ($updates === []) {
            return $payment;
        }

        $payment->update($updates);

        return $payment->fresh();
    }

    private function markWebhookLogProcessed(?PaymentWebhookLog $log): void
    {
        if ($log !== null) {
            $log->update(['processed' => true, 'processed_at' => now()]);
        }
    }

    /**
     * @return array{
     *     outcome: string,
     *     payment_id: int|null,
     *     order_id: int|null,
     *     order_number: string|null,
     *     midtrans_order_id: string|null,
     *     previous_payment_status: string|null,
     *     final_payment_status: string|null,
     *     previous_order_status: string|null,
     *     final_order_status: string|null,
     *     provider_status: string|null,
     *     reason: string|null
     * }
     */
    private function buildResult(
        string $outcome,
        ?Payment $payment = null,
        ?Order $order = null,
        ?string $midtransOrderId = null,
        ?string $previousPaymentStatus = null,
        ?string $previousOrderStatus = null,
        ?string $providerStatus = null,
        ?string $reason = null
    ): array {
        return [
            'outcome' => $outcome,
            'payment_id' => $payment?->id,
            'order_id' => $order?->id ?? $payment?->order_id,
            'order_number' => $order?->order_number,
            'midtrans_order_id' => $payment?->midtrans_order_id ?? $midtransOrderId,
            'previous_payment_status' => $previousPaymentStatus ?? $payment?->status->value,
            'final_payment_status' => $payment?->status->value,
            'previous_order_status' => $previousOrderStatus ?? $order?->status,
            'final_order_status' => $order?->status,
            'provider_status' => $providerStatus,
            'reason' => $reason,
        ];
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
