<?php

namespace App\Services;

use App\Enums\PaymentStatus;
use App\Exceptions\PaymentGatewayException;
use App\Exceptions\PaymentTransactionNotFoundException;
use App\Models\Payment;
use App\Services\Midtrans\MidtransSnapClient;
use Illuminate\Support\Facades\Log;

class PaymentReconciliationService
{
    public function __construct(
        private readonly MidtransSnapClient $midtransClient,
        private readonly PaymentWebhookService $webhookService
    ) {}

    /**
     * Reconcile a single local payment against Midtrans Get Status API.
     *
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
    public function reconcile(?int $paymentId = null, ?string $midtransOrderId = null): array
    {
        $normalizedOrderId = $midtransOrderId !== null ? trim($midtransOrderId) : null;

        if ($paymentId === null && $normalizedOrderId === null) {
            return $this->buildFailureResult(
                outcome: 'invalid_identifier',
                reason: 'Harus menyertakan payment ID atau Midtrans order ID.'
            );
        }

        if ($paymentId !== null && $paymentId <= 0) {
            return $this->buildFailureResult(
                outcome: 'invalid_identifier',
                reason: 'Payment ID harus berupa bilangan bulat positif.'
            );
        }

        if ($normalizedOrderId !== null && $normalizedOrderId === '') {
            return $this->buildFailureResult(
                outcome: 'invalid_identifier',
                reason: 'Midtrans Order ID tidak boleh kosong.'
            );
        }

        $resolution = $this->resolvePayment($paymentId, $normalizedOrderId);
        if ($resolution['error'] !== null) {
            return $resolution['error'];
        }

        /** @var Payment $payment */
        $payment = $resolution['payment'];
        $order = $payment->order;

        if (! $order) {
            return $this->buildFailureResult(
                outcome: 'not_found',
                payment: $payment,
                reason: 'Order terkait payment tidak ditemukan.'
            );
        }

        if (
            $payment->status === PaymentStatus::PAID
            && in_array($order->status, ['paid', 'processing', 'success'], true)
        ) {
            return [
                'outcome' => 'already_reconciled',
                'payment_id' => $payment->id,
                'order_id' => $order->id,
                'order_number' => $order->order_number,
                'midtrans_order_id' => $payment->midtrans_order_id,
                'previous_payment_status' => $payment->status->value,
                'final_payment_status' => $payment->status->value,
                'previous_order_status' => $order->status,
                'final_order_status' => $order->status,
                'provider_status' => $payment->provider_status,
                'reason' => 'Pembayaran sudah berstatus paid dan tersinkronisasi (idempotent).',
            ];
        }

        if ($payment->status === PaymentStatus::REFUNDED) {
            return [
                'outcome' => 'already_reconciled',
                'payment_id' => $payment->id,
                'order_id' => $order->id,
                'order_number' => $order->order_number,
                'midtrans_order_id' => $payment->midtrans_order_id,
                'previous_payment_status' => $payment->status->value,
                'final_payment_status' => $payment->status->value,
                'previous_order_status' => $order->status,
                'final_order_status' => $order->status,
                'provider_status' => $payment->provider_status,
                'reason' => 'Pembayaran sudah berada pada status terminal refunded.',
            ];
        }

        try {
            // Perform external Midtrans HTTP call strictly outside any DB transaction.
            $statusPayload = $this->midtransClient->getTransactionStatus($payment->midtrans_order_id);
        } catch (PaymentTransactionNotFoundException $e) {
            Log::info('Midtrans reconciliation transaction not found on gateway', [
                'payment_id' => $payment->id,
                'midtrans_order_id' => $payment->midtrans_order_id,
            ]);

            return $this->buildFailureResult(
                outcome: 'gateway_not_found',
                payment: $payment,
                providerStatus: 'NOT_FOUND',
                reason: 'Transaksi belum ditemukan di Midtrans (HTTP 404).'
            );
        } catch (PaymentGatewayException $e) {
            Log::warning('Midtrans reconciliation gateway error', [
                'payment_id' => $payment->id,
                'midtrans_order_id' => $payment->midtrans_order_id,
                'error' => $e->getMessage(),
            ]);

            return $this->buildFailureResult(
                outcome: 'gateway_error',
                payment: $payment,
                reason: $e->getMessage()
            );
        }

        return $this->webhookService->applyStatusPayload(
            payload: $statusPayload,
            log: null,
            requireIdrCurrency: true,
            expectedMidtransOrderId: $payment->midtrans_order_id
        );
    }

    /**
     * @return array{payment: Payment|null, error: array<string, mixed>|null}
     */
    private function resolvePayment(?int $paymentId, ?string $midtransOrderId): array
    {
        if ($paymentId !== null && $midtransOrderId !== null) {
            $paymentById = Payment::with('order')->find($paymentId);
            $paymentByOrder = Payment::with('order')
                ->where('midtrans_order_id', $midtransOrderId)
                ->first();

            if (! $paymentById && ! $paymentByOrder) {
                return [
                    'payment' => null,
                    'error' => $this->buildFailureResult(
                        outcome: 'not_found',
                        midtransOrderId: $midtransOrderId,
                        reason: 'Payment tidak ditemukan di database lokal.'
                    ),
                ];
            }

            if (! $paymentById || ! $paymentByOrder || $paymentById->id !== $paymentByOrder->id) {
                return [
                    'payment' => null,
                    'error' => $this->buildFailureResult(
                        outcome: 'identifier_mismatch',
                        midtransOrderId: $midtransOrderId,
                        reason: 'Opsi --payment dan --order tidak merujuk pada payment yang sama.'
                    ),
                ];
            }

            return ['payment' => $paymentById, 'error' => null];
        }

        $payment = $paymentId !== null
            ? Payment::with('order')->find($paymentId)
            : Payment::with('order')->where('midtrans_order_id', $midtransOrderId)->first();

        if (! $payment) {
            return [
                'payment' => null,
                'error' => $this->buildFailureResult(
                    outcome: 'not_found',
                    midtransOrderId: $midtransOrderId,
                    reason: 'Payment tidak ditemukan di database lokal.'
                ),
            ];
        }

        return ['payment' => $payment, 'error' => null];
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
    private function buildFailureResult(
        string $outcome,
        ?Payment $payment = null,
        ?string $midtransOrderId = null,
        ?string $providerStatus = null,
        ?string $reason = null
    ): array {
        return [
            'outcome' => $outcome,
            'payment_id' => $payment?->id,
            'order_id' => $payment?->order_id,
            'order_number' => $payment?->order?->order_number,
            'midtrans_order_id' => $payment?->midtrans_order_id ?? $midtransOrderId,
            'previous_payment_status' => $payment?->status->value,
            'final_payment_status' => $payment?->status->value,
            'previous_order_status' => $payment?->order?->status,
            'final_order_status' => $payment?->order?->status,
            'provider_status' => $providerStatus,
            'reason' => $reason,
        ];
    }
}
