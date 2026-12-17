<?php

namespace App\Services\TopUp;

use App\Enums\PaymentStatus;
use App\Exceptions\InvalidTopUpProviderException;
use App\Exceptions\TopUp\TopUpPreSubmissionException;
use App\Exceptions\TopUp\TopUpProviderRejectedException;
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
        } catch (TopUpPreSubmissionException $e) {
            return $this->finalizeDefinitiveExceptionFailure(
                lockedOrder: $lockedOrder,
                transactionId: $transactionId,
                paymentStatus: $paymentStatus,
                previousOrderStatus: $previousOrderStatus,
                previousTopUpStatus: $previousTopUpStatus,
                failureType: 'pre_submission',
                exception: $e,
                clearSubmittedAt: true,
            );
        } catch (TopUpProviderRejectedException $e) {
            return $this->finalizeDefinitiveExceptionFailure(
                lockedOrder: $lockedOrder,
                transactionId: $transactionId,
                paymentStatus: $paymentStatus,
                previousOrderStatus: $previousOrderStatus,
                previousTopUpStatus: $previousTopUpStatus,
                failureType: 'provider_rejected',
                exception: $e,
                clearSubmittedAt: false,
            );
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
            && ($transaction->response_payload['definitive_rejection'] ?? false) === true
        ) {
            return true;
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

    /**
     * Safely inquire provider transaction status for an ambiguous/reconciling transaction without resubmitting.
     *
     * @return array<string, mixed>
     */
    public function inquireAndReconcile(string $orderNumber): array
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
        } catch (InvalidTopUpProviderException $e) {
            return $this->buildResult(
                outcome: 'provider_configuration_error',
                accepted: false,
                orderNumber: $normalizedOrderNumber,
                reason: $e->getMessage()
            );
        }

        if (! $provider instanceof SupportsTopUpStatusInquiry) {
            return $this->buildResult(
                outcome: 'inquiry_not_supported',
                accepted: false,
                orderNumber: $normalizedOrderNumber,
                reason: 'Provider top-up aktif belum mendukung kontrak status inquiry.'
            );
        }

        $target = DB::transaction(function () use ($normalizedOrderNumber): array {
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

            $hasPaidOrRefunded = $payments->contains(
                fn (Payment $payment): bool => in_array($payment->status, [PaymentStatus::PAID, PaymentStatus::REFUNDED], true)
            );
            $currentPaymentStatus = $this->resolveCurrentPaymentStatus($payments, 'none');

            if (! $hasPaidOrRefunded) {
                return [
                    'eligible' => false,
                    'result' => $this->buildResult(
                        outcome: 'payment_not_paid',
                        accepted: false,
                        order: $lockedOrder,
                        transaction: $transaction,
                        paymentStatus: $currentPaymentStatus,
                        reason: 'Payment belum berstatus paid; status inquiry top-up ditolak.'
                    ),
                ];
            }

            $ineligible = $this->checkInquiryEligibilityUnderLock($lockedOrder, $transaction, $currentPaymentStatus);
            if ($ineligible !== null) {
                return [
                    'eligible' => false,
                    'result' => $ineligible,
                ];
            }

            return [
                'eligible' => true,
                'order' => $lockedOrder,
                'transaction_id' => $transaction->id,
                'idempotency_key' => $this->resolveIdempotencyKey($lockedOrder, $transaction),
                'provider_reference_id' => $transaction->provider_reference_id,
                'payment_status' => $currentPaymentStatus,
                'previous_order_status' => $lockedOrder->status,
                'previous_top_up_status' => $transaction->status,
            ];
        });

        if (! $target['eligible']) {
            return $target['result'];
        }

        /** @var Order $lockedOrder */
        $lockedOrder = $target['order'];
        $transactionId = (int) $target['transaction_id'];
        $idempotencyKey = (string) $target['idempotency_key'];
        $providerReferenceId = $target['provider_reference_id'];
        $paymentStatus = (string) $target['payment_status'];
        $previousOrderStatus = (string) $target['previous_order_status'];
        $previousTopUpStatus = $target['previous_top_up_status'];

        try {
            // Execute provider status inquiry strictly outside any database transaction.
            $inquiryResult = $provider->inquireStatus($idempotencyKey, $providerReferenceId, $lockedOrder);
        } catch (InvalidTopUpProviderException $e) {
            throw $e;
        } catch (Throwable $e) {
            Log::warning('Top-up status inquiry failed transiently; preserving reconciling state', [
                'order_id' => $lockedOrder->id,
                'order_number' => $lockedOrder->order_number,
                'transaction_id' => $transactionId,
                'exception_class' => $e::class,
                'error' => $e->getMessage(),
            ]);

            $snapshot = DB::transaction(function () use ($lockedOrder, $transactionId, $paymentStatus): array {
                $order = Order::whereKey($lockedOrder->id)->lockForUpdate()->first();
                $payments = Payment::where('order_id', $lockedOrder->id)->orderBy('id')->lockForUpdate()->get();
                $transaction = TopUpTransaction::whereKey($transactionId)->lockForUpdate()->first();
                $currentPaymentStatus = $this->resolveCurrentPaymentStatus($payments, $paymentStatus);

                if ($order && $transaction) {
                    $ineligible = $this->checkInquiryEligibilityUnderLock($order, $transaction, $currentPaymentStatus);
                    if ($ineligible !== null) {
                        return [
                            'early_result' => $ineligible,
                        ];
                    }

                    $transaction->update([
                        'status' => 'reconciling',
                        'reconciliation_required' => true,
                    ]);
                }

                return [
                    'early_result' => null,
                    'order' => $order?->fresh(),
                    'transaction' => $transaction?->fresh(),
                    'payment_status' => $currentPaymentStatus,
                ];
            });

            if ($snapshot['early_result'] !== null) {
                return $snapshot['early_result'];
            }

            return $this->buildResult(
                outcome: 'inquiry_failed',
                accepted: false,
                order: $snapshot['order'],
                transaction: $snapshot['transaction'],
                paymentStatus: $snapshot['payment_status'],
                previousOrderStatus: $previousOrderStatus,
                previousTopUpStatus: $previousTopUpStatus,
                reason: 'Status inquiry gagal sementara atau timeout; status transaksi tetap reconciling dan tidak diubah menjadi failed.'
            );
        }

        return DB::transaction(function () use (
            $lockedOrder,
            $transactionId,
            $inquiryResult,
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
                    reason: 'Order atau transaksi top-up tidak ditemukan saat finalisasi inquiry.'
                );
            }

            $finalPaymentStatus = $this->resolveCurrentPaymentStatus($payments, $paymentStatus);

            $ineligible = $this->checkInquiryEligibilityUnderLock($order, $transaction, $finalPaymentStatus);
            if ($ineligible !== null) {
                return $ineligible;
            }

            $localRef = filled($transaction->provider_reference_id)
                ? trim((string) $transaction->provider_reference_id)
                : null;
            $inquiryRef = filled($inquiryResult->providerReferenceId)
                ? trim((string) $inquiryResult->providerReferenceId)
                : null;

            if ($localRef !== null && $inquiryRef !== null && $localRef !== $inquiryRef) {
                Log::warning('Top-up inquiry provider_reference_id mismatch; preserving reconciling state', [
                    'order_id' => $order->id,
                    'order_number' => $order->order_number,
                    'transaction_id' => $transaction->id,
                    'local_provider_reference_id' => $localRef,
                    'inquiry_provider_reference_id' => $inquiryRef,
                ]);

                $transaction->update([
                    'status' => 'reconciling',
                    'reconciliation_required' => true,
                ]);

                return $this->buildResult(
                    outcome: 'reference_mismatch',
                    accepted: false,
                    order: $order->fresh(),
                    transaction: $transaction->fresh(),
                    paymentStatus: $finalPaymentStatus,
                    previousOrderStatus: $previousOrderStatus,
                    previousTopUpStatus: $previousTopUpStatus,
                    reason: 'Referensi transaksi dari inquiry provider tidak cocok dengan referensi lokal; status dipertahankan reconciling.'
                );
            }

            if ($localRef !== null && $inquiryRef === null && ($inquiryResult->isSuccess() || $inquiryResult->isDefinitiveFailure())) {
                Log::warning('Top-up inquiry omitted expected provider_reference_id; preserving reconciling state', [
                    'order_id' => $order->id,
                    'order_number' => $order->order_number,
                    'transaction_id' => $transaction->id,
                    'local_provider_reference_id' => $localRef,
                    'inquiry_status' => $inquiryResult->status,
                ]);

                $transaction->update([
                    'status' => 'reconciling',
                    'reconciliation_required' => true,
                ]);

                return $this->buildResult(
                    outcome: 'missing_provider_reference',
                    accepted: false,
                    order: $order->fresh(),
                    transaction: $transaction->fresh(),
                    paymentStatus: $finalPaymentStatus,
                    previousOrderStatus: $previousOrderStatus,
                    previousTopUpStatus: $previousTopUpStatus,
                    reason: 'Hasil inquiry tidak menyertakan provider_reference_id yang sesuai dengan referensi lokal; status dipertahankan reconciling.'
                );
            }

            $refundedPayment = $payments->first(
                fn (Payment $payment): bool => $payment->status === PaymentStatus::REFUNDED
            );
            $isRefunded = $refundedPayment !== null;

            if ($inquiryResult->isSuccess()) {
                $transaction->update([
                    'status' => 'success',
                    'reconciliation_required' => $isRefunded,
                    'provider_reference_id' => $inquiryResult->providerReferenceId ?? $transaction->provider_reference_id,
                    'response_payload' => $inquiryResult->responsePayload ?? $transaction->response_payload,
                ]);
                $order->update(['status' => 'success']);

                if ($refundedPayment) {
                    $this->logRefundDuringFinalization(
                        order: $order,
                        refundedPayment: $refundedPayment,
                        transaction: $transaction,
                        message: 'Top-up inquiry confirmed success after payment transitioned to REFUNDED; manual review required',
                    );
                }

                return $this->buildResult(
                    outcome: 'reconciled_success',
                    accepted: true,
                    order: $order->fresh(),
                    transaction: $transaction->fresh(),
                    paymentStatus: $finalPaymentStatus,
                    previousOrderStatus: $previousOrderStatus,
                    previousTopUpStatus: $previousTopUpStatus,
                    reason: $inquiryResult->reason ?? 'Status inquiry mengonfirmasi top-up berhasil.'
                );
            }

            if ($inquiryResult->isDefinitiveFailure()) {
                $transaction->update([
                    'status' => 'failed',
                    'reconciliation_required' => $isRefunded,
                    'provider_reference_id' => $inquiryResult->providerReferenceId ?? $transaction->provider_reference_id,
                    'response_payload' => array_merge($inquiryResult->responsePayload ?? [], [
                        'definitive_rejection' => true,
                    ]),
                ]);
                $order->update(['status' => 'failed']);

                if ($refundedPayment) {
                    $this->logRefundDuringFinalization(
                        order: $order,
                        refundedPayment: $refundedPayment,
                        transaction: $transaction,
                        message: 'Top-up inquiry confirmed definitive failure after payment transitioned to REFUNDED; manual review required',
                    );
                }

                return $this->buildResult(
                    outcome: 'reconciled_failed',
                    accepted: true,
                    order: $order->fresh(),
                    transaction: $transaction->fresh(),
                    paymentStatus: $finalPaymentStatus,
                    previousOrderStatus: $previousOrderStatus,
                    previousTopUpStatus: $previousTopUpStatus,
                    reason: $inquiryResult->reason ?? 'Status inquiry mengonfirmasi kegagalan definitif dari provider.'
                );
            }

            $transaction->update([
                'status' => 'reconciling',
                'reconciliation_required' => true,
                'provider_reference_id' => $inquiryResult->providerReferenceId ?? $transaction->provider_reference_id,
                'response_payload' => $inquiryResult->responsePayload ?? $transaction->response_payload,
            ]);

            $outcome = $inquiryResult->isPending() ? 'inquiry_pending' : 'inquiry_unknown';

            return $this->buildResult(
                outcome: $outcome,
                accepted: false,
                order: $order->fresh(),
                transaction: $transaction->fresh(),
                paymentStatus: $finalPaymentStatus,
                previousOrderStatus: $previousOrderStatus,
                previousTopUpStatus: $previousTopUpStatus,
                reason: $inquiryResult->reason ?? ($inquiryResult->isPending()
                    ? 'Transaksi masih pending di provider; tetap memerlukan rekonsiliasi.'
                    : 'Status transaksi tidak diketahui atau belum definitif; tetap memerlukan review manual.')
            );
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function finalizeDefinitiveExceptionFailure(
        Order $lockedOrder,
        int $transactionId,
        string $paymentStatus,
        string $previousOrderStatus,
        ?string $previousTopUpStatus,
        string $failureType,
        TopUpPreSubmissionException|TopUpProviderRejectedException $exception,
        bool $clearSubmittedAt,
    ): array {
        $updated = DB::transaction(function () use (
            $lockedOrder,
            $transactionId,
            $failureType,
            $exception,
            $clearSubmittedAt
        ): array {
            $order = Order::whereKey($lockedOrder->id)->lockForUpdate()->first();
            $payments = Payment::where('order_id', $lockedOrder->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
            $transaction = TopUpTransaction::whereKey($transactionId)->lockForUpdate()->first();

            $refundedPayment = $payments->first(
                fn (Payment $payment): bool => $payment->status === PaymentStatus::REFUNDED
            );
            $isRefunded = $refundedPayment !== null;

            if ($transaction) {
                $attributes = [
                    'status' => 'failed',
                    'reconciliation_required' => $isRefunded,
                    'response_payload' => [
                        'failure_type' => $failureType,
                        'definitive_rejection' => true,
                        'provider_code' => $exception->providerCode,
                        'error' => $exception->getMessage(),
                        'occurred_at' => now()->toIso8601String(),
                    ],
                ];

                if ($clearSubmittedAt) {
                    $attributes['submitted_at'] = null;
                }

                $transaction->update($attributes);
            }

            if ($order) {
                $order->update(['status' => 'failed']);
            }

            return [
                'order' => $order?->fresh(),
                'transaction' => $transaction?->fresh(),
                'payments' => $payments,
            ];
        });

        return $this->buildResult(
            outcome: 'provider_failed',
            accepted: true,
            order: $updated['order'],
            transaction: $updated['transaction'],
            paymentStatus: $this->resolveCurrentPaymentStatus($updated['payments'], $paymentStatus),
            previousOrderStatus: $previousOrderStatus,
            previousTopUpStatus: $previousTopUpStatus,
            reason: $exception->getMessage()
        );
    }

    /**
     * Validate under DB lock whether a transaction is still eligible for status inquiry finalization.
     *
     * @return array<string, mixed>|null
     */
    private function checkInquiryEligibilityUnderLock(
        Order $order,
        ?TopUpTransaction $transaction,
        string $currentPaymentStatus,
    ): ?array {
        if (! $transaction) {
            return $this->buildResult(
                outcome: 'transaction_not_found',
                accepted: false,
                order: $order,
                paymentStatus: $currentPaymentStatus,
                reason: 'Transaksi top-up tidak ditemukan untuk order ini.'
            );
        }

        if ($transaction->status === 'success') {
            return $this->buildResult(
                outcome: 'already_succeeded',
                accepted: false,
                order: $order,
                transaction: $transaction,
                paymentStatus: $currentPaymentStatus,
                reason: 'Transaksi top-up sudah berstatus success.'
            );
        }

        if ($transaction->status === 'failed' && ! $this->requiresReconciliation($transaction)) {
            return $this->buildResult(
                outcome: 'inquiry_not_required',
                accepted: false,
                order: $order,
                transaction: $transaction,
                paymentStatus: $currentPaymentStatus,
                reason: 'Transaksi top-up sudah berstatus failed dan tidak memerlukan status inquiry.'
            );
        }

        $canInquire = in_array($transaction->status, ['in_flight', 'reconciling'], true)
            || $this->requiresReconciliation($transaction);

        if (! $canInquire) {
            return $this->buildResult(
                outcome: 'inquiry_not_required',
                accepted: false,
                order: $order,
                transaction: $transaction,
                paymentStatus: $currentPaymentStatus,
                reason: "Status transaksi [{$transaction->status}] tidak memerlukan status inquiry."
            );
        }

        return null;
    }
}
