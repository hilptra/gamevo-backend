<?php

namespace App\Services\TopUp;

use App\Enums\PaymentStatus;
use App\Exceptions\InvalidTopUpProviderException;
use App\Models\Order;
use App\Models\Payment;
use App\Models\TopUpTransaction;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class TopUpRecoveryService
{
    public function __construct(
        private readonly TopUpProviderManager $providerManager,
    ) {}

    /**
     * Safely recover or retry top-up fulfillment for a single PAID order by order_number.
     *
     * @return array{
     *     outcome: string,
     *     accepted: bool,
     *     order_id: int|null,
     *     order_number: string|null,
     *     payment_status: string|null,
     *     previous_order_status: string|null,
     *     final_order_status: string|null,
     *     previous_top_up_status: string|null,
     *     final_top_up_status: string|null,
     *     idempotency_key: string|null,
     *     attempt_count: int|null,
     *     reconciliation_required: bool|null,
     *     reason: string
     * }
     */
    public function recover(string $orderNumber): array
    {
        $normalizedOrderNumber = trim($orderNumber);

        if ($normalizedOrderNumber === '') {
            return $this->buildResult(
                outcome: 'invalid_order_number',
                accepted: false,
                reason: 'Order number tidak boleh kosong.'
            );
        }

        try {
            $provider = app(TopUpProviderInterface::class);
            $providerName = $this->providerManager->resolveProviderName($provider);
        } catch (InvalidTopUpProviderException $e) {
            return $this->buildResult(
                outcome: 'provider_configuration_error',
                accepted: false,
                orderNumber: $normalizedOrderNumber,
                reason: $e->getMessage()
            );
        }

        $claim = DB::transaction(function () use ($normalizedOrderNumber, $providerName): array {
            /** @var Order|null $lockedOrder */
            $lockedOrder = Order::where('order_number', $normalizedOrderNumber)
                ->lockForUpdate()
                ->first();

            if (! $lockedOrder) {
                return [
                    'eligible' => false,
                    'result' => $this->buildResult(
                        outcome: 'order_not_found',
                        accepted: false,
                        orderNumber: $normalizedOrderNumber,
                        reason: 'Order tidak ditemukan di database lokal.'
                    ),
                ];
            }

            $payments = Payment::where('order_id', $lockedOrder->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            /** @var TopUpTransaction|null $transaction */
            $transaction = TopUpTransaction::where('order_id', $lockedOrder->id)
                ->lockForUpdate()
                ->first();

            $rejection = $this->evaluateEligibility($lockedOrder, $payments, $transaction);
            if ($rejection !== null) {
                return [
                    'eligible' => false,
                    'result' => $rejection,
                ];
            }

            $previousOrderStatus = $lockedOrder->status;
            $previousTopUpStatus = $transaction?->status;
            $idempotencyKey = $this->resolveIdempotencyKey($lockedOrder, $transaction);
            $requestPayload = $this->buildRequestPayload($lockedOrder, $idempotencyKey, $transaction);

            $lockedOrder->update(['status' => 'processing']);

            if ($transaction === null) {
                $transaction = TopUpTransaction::create([
                    'order_id' => $lockedOrder->id,
                    'provider' => $providerName,
                    'idempotency_key' => $idempotencyKey,
                    'status' => 'in_flight',
                    'request_payload' => $requestPayload,
                    'attempt_count' => 1,
                    'submitted_at' => now(),
                    'reconciliation_required' => true,
                ]);
            } else {
                $transaction->update([
                    'provider' => filled($transaction->provider) ? $transaction->provider : $providerName,
                    'idempotency_key' => $idempotencyKey,
                    'status' => 'in_flight',
                    'request_payload' => $requestPayload,
                    'attempt_count' => $transaction->attempt_count + 1,
                    'submitted_at' => now(),
                    'reconciliation_required' => true,
                ]);
            }

            return [
                'eligible' => true,
                'order' => $lockedOrder,
                'transaction_id' => $transaction->id,
                'idempotency_key' => $idempotencyKey,
                'payment_status' => PaymentStatus::PAID->value,
                'previous_order_status' => $previousOrderStatus,
                'previous_top_up_status' => $previousTopUpStatus,
            ];
        });

        if (! $claim['eligible']) {
            return $claim['result'];
        }

        /** @var Order $lockedOrder */
        $lockedOrder = $claim['order'];
        $transactionId = (int) $claim['transaction_id'];
        $idempotencyKey = (string) $claim['idempotency_key'];
        $paymentStatus = (string) $claim['payment_status'];
        $previousOrderStatus = (string) $claim['previous_order_status'];
        $previousTopUpStatus = $claim['previous_top_up_status'];

        try {
            // Execute external provider call strictly outside any database transaction.
            $result = $provider->process($lockedOrder, $idempotencyKey);
        } catch (InvalidTopUpProviderException $e) {
            throw $e;
        } catch (Throwable $e) {
            $updated = DB::transaction(function () use ($lockedOrder, $transactionId, $e): array {
                /** @var Order|null $order */
                $order = Order::whereKey($lockedOrder->id)->lockForUpdate()->first();
                $payments = Payment::where('order_id', $lockedOrder->id)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();
                /** @var TopUpTransaction|null $transaction */
                $transaction = TopUpTransaction::whereKey($transactionId)->lockForUpdate()->first();

                if ($transaction) {
                    $transaction->update([
                        'status' => 'reconciling',
                        'reconciliation_required' => true,
                        'response_payload' => [
                            'reconciliation_required' => true,
                            'error' => $e->getMessage(),
                            'occurred_at' => now()->toIso8601String(),
                        ],
                    ]);
                }

                $refundedPayment = $payments->first(
                    fn (Payment $payment): bool => $payment->status === PaymentStatus::REFUNDED
                );

                if ($order && $transaction && $refundedPayment) {
                    $this->logRefundDuringFinalization(
                        order: $order,
                        refundedPayment: $refundedPayment,
                        transaction: $transaction,
                        message: 'Top-up recovery provider call failed after payment transitioned to REFUNDED; manual review required',
                    );
                }

                return [
                    'order' => $order?->fresh(),
                    'transaction' => $transaction?->fresh(),
                    'refunded_payment' => $refundedPayment,
                    'payments' => $payments,
                ];
            });

            $finalPaymentStatus = $this->resolveCurrentPaymentStatus($updated['payments'], $paymentStatus);

            Log::error('Top-up recovery provider call failed with uncertain outcome; reconciliation required', [
                'order_id' => $lockedOrder->id,
                'order_number' => $lockedOrder->order_number,
                'payment_id' => $updated['refunded_payment']?->id,
                'transaction_id' => $transactionId,
                'payment_refunded' => $updated['refunded_payment'] !== null,
                'error' => $e->getMessage(),
            ]);

            return $this->buildResult(
                outcome: 'provider_reconciling',
                accepted: true,
                order: $updated['order'],
                transaction: $updated['transaction'],
                paymentStatus: $finalPaymentStatus,
                previousOrderStatus: $previousOrderStatus,
                previousTopUpStatus: $previousTopUpStatus,
                reason: 'Pemanggilan provider mengalami gangguan atau timeout. Transaksi ditandai reconciling (reconciliation_required = true) dan diblokir dari retry otomatis.'
            );
        }

        $providerStatus = (string) ($result['status'] ?? 'pending');

        return DB::transaction(function () use (
            $lockedOrder,
            $transactionId,
            $result,
            $providerStatus,
            $paymentStatus,
            $previousOrderStatus,
            $previousTopUpStatus
        ): array {
            /** @var Order|null $order */
            $order = Order::whereKey($lockedOrder->id)->lockForUpdate()->first();
            $payments = Payment::where('order_id', $lockedOrder->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
            /** @var TopUpTransaction|null $transaction */
            $transaction = TopUpTransaction::whereKey($transactionId)->lockForUpdate()->first();

            if (! $order || ! $transaction) {
                return $this->buildResult(
                    outcome: 'order_not_found',
                    accepted: false,
                    orderNumber: $lockedOrder->order_number,
                    reason: 'Order atau transaksi top-up tidak ditemukan saat finalisasi.'
                );
            }

            $refundedPayment = $payments->first(
                fn (Payment $payment): bool => $payment->status === PaymentStatus::REFUNDED
            );
            $isRefunded = $refundedPayment !== null;
            $finalPaymentStatus = $this->resolveCurrentPaymentStatus($payments, $paymentStatus);

            if ($providerStatus === 'success') {
                $transaction->update([
                    'status' => 'success',
                    'reconciliation_required' => $isRefunded,
                    'provider_reference_id' => $result['provider_reference_id'] ?? $transaction->provider_reference_id,
                    'response_payload' => $result['response_payload'] ?? null,
                ]);
                $order->update(['status' => 'success']);

                if ($refundedPayment) {
                    $this->logRefundDuringFinalization(
                        order: $order,
                        refundedPayment: $refundedPayment,
                        transaction: $transaction,
                        message: 'Top-up recovery succeeded on provider after payment transitioned to REFUNDED; manual review required',
                    );
                }

                return $this->buildResult(
                    outcome: 'recovered',
                    accepted: true,
                    order: $order->fresh(),
                    transaction: $transaction->fresh(),
                    paymentStatus: $finalPaymentStatus,
                    previousOrderStatus: $previousOrderStatus,
                    previousTopUpStatus: $previousTopUpStatus,
                    reason: 'Top-up berhasil dipulihkan dan diselesaikan.'
                );
            }

            if ($providerStatus === 'failed') {
                $transaction->update([
                    'status' => 'failed',
                    'reconciliation_required' => $isRefunded,
                    'provider_reference_id' => $result['provider_reference_id'] ?? $transaction->provider_reference_id,
                    'response_payload' => $result['response_payload'] ?? null,
                ]);
                $order->update(['status' => 'failed']);

                if ($refundedPayment) {
                    $this->logRefundDuringFinalization(
                        order: $order,
                        refundedPayment: $refundedPayment,
                        transaction: $transaction,
                        message: 'Top-up recovery failed on provider after payment transitioned to REFUNDED; manual review required',
                    );
                }

                return $this->buildResult(
                    outcome: 'provider_failed',
                    accepted: true,
                    order: $order->fresh(),
                    transaction: $transaction->fresh(),
                    paymentStatus: $finalPaymentStatus,
                    previousOrderStatus: $previousOrderStatus,
                    previousTopUpStatus: $previousTopUpStatus,
                    reason: 'Pemulihan dijalankan, tetapi provider mengembalikan kegagalan definitif.'
                );
            }

            $transaction->update([
                'status' => 'reconciling',
                'reconciliation_required' => true,
                'provider_reference_id' => $result['provider_reference_id'] ?? $transaction->provider_reference_id,
                'response_payload' => $result['response_payload'] ?? null,
            ]);

            if ($refundedPayment) {
                $this->logRefundDuringFinalization(
                    order: $order,
                    refundedPayment: $refundedPayment,
                    transaction: $transaction,
                    message: 'Top-up recovery provider outcome still pending while payment transitioned to REFUNDED; manual review required',
                );
            }

            return $this->buildResult(
                outcome: 'provider_reconciling',
                accepted: true,
                order: $order->fresh(),
                transaction: $transaction->fresh(),
                paymentStatus: $finalPaymentStatus,
                previousOrderStatus: $previousOrderStatus,
                previousTopUpStatus: $previousTopUpStatus,
                reason: 'Provider mengembalikan status pending/tidak final. Transaksi ditandai reconciling (reconciliation_required = true).'
            );
        });
    }

    /**
     * Evaluate strict safety guards before allowing any provider submission.
     *
     * @param  Collection<int, Payment>  $payments
     * @return array<string, mixed>|null Rejection result array, or null when safe to proceed.
     */
    private function evaluateEligibility(
        Order $order,
        Collection $payments,
        ?TopUpTransaction $transaction
    ): ?array {
        $latestPayment = $payments->sortByDesc('attempt_number')->first();
        $latestPaymentStatus = $latestPayment?->status instanceof PaymentStatus
            ? $latestPayment->status->value
            : ($latestPayment?->status !== null ? (string) $latestPayment->status : null);

        $hasRefundedPayment = $payments->contains(
            fn (Payment $payment): bool => $payment->status === PaymentStatus::REFUNDED
        );

        if ($hasRefundedPayment) {
            return $this->buildResult(
                outcome: 'payment_not_paid',
                accepted: false,
                order: $order,
                transaction: $transaction,
                paymentStatus: PaymentStatus::REFUNDED->value,
                reason: 'Pembayaran untuk order ini berstatus refunded; pemulihan top-up ditolak.'
            );
        }

        $paidPayment = $payments
            ->sortByDesc('attempt_number')
            ->first(fn (Payment $payment): bool => $payment->status === PaymentStatus::PAID);

        if (! $paidPayment) {
            return $this->buildResult(
                outcome: 'payment_not_paid',
                accepted: false,
                order: $order,
                transaction: $transaction,
                paymentStatus: $latestPaymentStatus,
                reason: sprintf(
                    'Payment belum berstatus paid (status saat ini: %s). Pemulihan top-up ditolak.',
                    $latestPaymentStatus ?? 'none'
                )
            );
        }

        if ($order->status === 'success' || $transaction?->status === 'success') {
            return $this->buildResult(
                outcome: 'already_succeeded',
                accepted: false,
                order: $order,
                transaction: $transaction,
                paymentStatus: PaymentStatus::PAID->value,
                reason: 'Order atau transaksi top-up sudah berstatus success dan tidak boleh diproses ulang.'
            );
        }

        if (! in_array($order->status, ['paid', 'processing', 'failed'], true)) {
            return $this->buildResult(
                outcome: 'order_status_not_recoverable',
                accepted: false,
                order: $order,
                transaction: $transaction,
                paymentStatus: PaymentStatus::PAID->value,
                reason: "Status order [{$order->status}] tidak valid untuk pemulihan top-up."
            );
        }

        if ($transaction === null) {
            if ($order->status === 'failed') {
                return $this->buildResult(
                    outcome: 'order_status_not_recoverable',
                    accepted: false,
                    order: $order,
                    paymentStatus: PaymentStatus::PAID->value,
                    reason: 'Order berstatus failed tanpa catatan top_up_transactions; kondisi kegagalan tidak dapat dipastikan aman untuk di-retry.'
                );
            }

            return null;
        }

        if ($this->requiresReconciliation($transaction)) {
            return $this->buildResult(
                outcome: 'reconciliation_required',
                accepted: false,
                order: $order,
                transaction: $transaction,
                paymentStatus: PaymentStatus::PAID->value,
                reason: 'Transaksi top-up memiliki penanda reconciliation_required = true; wajib rekonsiliasi status provider terlebih dahulu dan diblokir dari retry.'
            );
        }

        if (in_array($transaction->status, ['in_flight', 'reconciling'], true)) {
            return $this->buildResult(
                outcome: 'ambiguous_submission',
                accepted: false,
                order: $order,
                transaction: $transaction,
                paymentStatus: PaymentStatus::PAID->value,
                reason: "Transaksi top-up berstatus [{$transaction->status}] dengan hasil submission belum pasti; retry diblokir untuk mencegah top-up ganda."
            );
        }

        if ($transaction->status === 'pending') {
            if ($transaction->submitted_at !== null) {
                return $this->buildResult(
                    outcome: 'ambiguous_submission',
                    accepted: false,
                    order: $order,
                    transaction: $transaction,
                    paymentStatus: PaymentStatus::PAID->value,
                    reason: 'Transaksi top-up berstatus pending tetapi sudah memiliki submitted_at; status submission ambigu dan diblokir dari retry.'
                );
            }

            if ($order->status === 'failed') {
                return $this->buildResult(
                    outcome: 'order_status_not_recoverable',
                    accepted: false,
                    order: $order,
                    transaction: $transaction,
                    paymentStatus: PaymentStatus::PAID->value,
                    reason: 'Status order failed tidak konsisten dengan transaksi top-up pending tanpa kegagalan definitif.'
                );
            }

            return null;
        }

        if ($transaction->status === 'failed') {
            if (! $this->isSafeDefinitiveFailure($transaction)) {
                return $this->buildResult(
                    outcome: 'ambiguous_submission',
                    accepted: false,
                    order: $order,
                    transaction: $transaction,
                    paymentStatus: PaymentStatus::PAID->value,
                    reason: 'Transaksi berstatus failed setelah submitted_at tercatat tanpa bukti respons/referensi provider yang definitif; kondisi dianggap ambigu dan diblokir.'
                );
            }

            return null;
        }

        return $this->buildResult(
            outcome: 'ambiguous_submission',
            accepted: false,
            order: $order,
            transaction: $transaction,
            paymentStatus: PaymentStatus::PAID->value,
            reason: "Status transaksi top-up [{$transaction->status}] tidak dikenali dan diblokir dari retry."
        );
    }

    private function requiresReconciliation(TopUpTransaction $transaction): bool
    {
        if ($transaction->reconciliation_required) {
            return true;
        }

        return is_array($transaction->response_payload)
            && ($transaction->response_payload['reconciliation_required'] ?? false) === true;
    }

    private function isSafeDefinitiveFailure(TopUpTransaction $transaction): bool
    {
        if ($transaction->submitted_at === null) {
            return true;
        }

        $hasReference = filled($transaction->provider_reference_id);
        $hasPayload = is_array($transaction->response_payload) && $transaction->response_payload !== [];

        if (! $hasReference && ! $hasPayload) {
            return false;
        }

        if (
            is_array($transaction->response_payload)
            && array_key_exists('error', $transaction->response_payload)
            && ! $hasReference
        ) {
            return false;
        }

        return true;
    }

    private function resolveIdempotencyKey(Order $order, ?TopUpTransaction $transaction): string
    {
        if ($transaction !== null && is_string($transaction->idempotency_key) && trim($transaction->idempotency_key) !== '') {
            return trim($transaction->idempotency_key);
        }

        return "TOPUP-{$order->order_number}";
    }

    /**
     * Preserve prior failure history while keeping request metadata consistent.
     *
     * @return array<string, mixed>
     */
    private function buildRequestPayload(
        Order $order,
        string $idempotencyKey,
        ?TopUpTransaction $transaction
    ): array {
        $existingHistory = is_array($transaction?->request_payload)
            && is_array($transaction->request_payload['failure_history'] ?? null)
            ? $transaction->request_payload['failure_history']
            : [];

        if ($transaction !== null && $transaction->status === 'failed') {
            $existingHistory[] = [
                'attempt' => $transaction->attempt_count,
                'status' => $transaction->status,
                'provider_reference_id' => $transaction->provider_reference_id,
                'submitted_at' => $transaction->submitted_at?->toIso8601String(),
                'response_payload' => $transaction->response_payload,
            ];
        }

        $payload = [
            'idempotency_key' => $idempotencyKey,
            'order_number' => $order->order_number,
            'product_id' => $order->product_id,
            'game_account_id' => $order->game_account_id,
            'game_server_id' => $order->game_server_id,
        ];

        if ($existingHistory !== []) {
            $payload['failure_history'] = $existingHistory;
        }

        return $payload;
    }

    /**
     * @param  Collection<int, Payment>  $payments
     */
    private function resolveCurrentPaymentStatus(Collection $payments, string $fallbackStatus): string
    {
        $refunded = $payments->first(fn (Payment $payment): bool => $payment->status === PaymentStatus::REFUNDED);
        if ($refunded !== null) {
            return PaymentStatus::REFUNDED->value;
        }

        $latest = $payments->sortByDesc('attempt_number')->first();
        if ($latest?->status instanceof PaymentStatus) {
            return $latest->status->value;
        }

        if ($latest?->status !== null) {
            return (string) $latest->status;
        }

        return $fallbackStatus;
    }

    private function logRefundDuringFinalization(
        Order $order,
        Payment $refundedPayment,
        TopUpTransaction $transaction,
        string $message
    ): void {
        Log::warning($message, [
            'order_id' => $order->id,
            'order_number' => $order->order_number,
            'payment_id' => $refundedPayment->id,
            'midtrans_order_id' => $refundedPayment->midtrans_order_id,
            'transaction_id' => $transaction->id,
            'top_up_status' => $transaction->status,
            'reconciliation_required' => $transaction->reconciliation_required,
        ]);
    }

    /**
     * @return array{
     *     outcome: string,
     *     accepted: bool,
     *     order_id: int|null,
     *     order_number: string|null,
     *     payment_status: string|null,
     *     previous_order_status: string|null,
     *     final_order_status: string|null,
     *     previous_top_up_status: string|null,
     *     final_top_up_status: string|null,
     *     idempotency_key: string|null,
     *     attempt_count: int|null,
     *     reconciliation_required: bool|null,
     *     reason: string
     * }
     */
    private function buildResult(
        string $outcome,
        bool $accepted,
        ?Order $order = null,
        ?TopUpTransaction $transaction = null,
        ?string $orderNumber = null,
        ?string $paymentStatus = null,
        ?string $previousOrderStatus = null,
        ?string $previousTopUpStatus = null,
        string $reason = ''
    ): array {
        return [
            'outcome' => $outcome,
            'accepted' => $accepted,
            'order_id' => $order?->id,
            'order_number' => $order?->order_number ?? $orderNumber,
            'payment_status' => $paymentStatus,
            'previous_order_status' => $previousOrderStatus ?? $order?->status,
            'final_order_status' => $order?->status,
            'previous_top_up_status' => $previousTopUpStatus ?? $transaction?->status,
            'final_top_up_status' => $transaction?->status,
            'idempotency_key' => $transaction?->idempotency_key,
            'attempt_count' => $transaction?->attempt_count,
            'reconciliation_required' => $transaction?->reconciliation_required,
            'reason' => $reason,
        ];
    }
}
