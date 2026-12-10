<?php

namespace App\Services;

use App\Enums\PaymentStatus;
use App\Exceptions\PaymentGatewayException;
use App\Exceptions\PaymentInFlightException;
use App\Models\Order;
use App\Models\Payment;
use App\Services\Midtrans\MidtransSnapClient;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class PaymentService
{
    public function __construct(
        private readonly MidtransSnapClient $snapClient
    ) {}

    /**
     * Create or reuse a Snap payment for an order without holding DB locks during external HTTP calls.
     *
     * @return array{payment: Payment, snap_token: string, reused: bool}
     */
    public function createPayment(Order $order): array
    {
        $preparation = DB::transaction(function () use ($order) {
            /** @var Order $lockedOrder */
            $lockedOrder = Order::with('user')
                ->whereKey($order->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (in_array($lockedOrder->status, ['paid', 'processing', 'success'], true)) {
                throw ValidationException::withMessages([
                    'order_id' => ['Order ini sudah dibayar.'],
                ]);
            }

            /** @var Payment|null $activePayment */
            $activePayment = $lockedOrder->activePayment()->lockForUpdate()->first();

            if ($activePayment) {
                if ($activePayment->status !== PaymentStatus::PENDING) {
                    throw ValidationException::withMessages([
                        'order_id' => ['Order ini sudah memiliki pembayaran aktif.'],
                    ]);
                }

                if ($activePayment->hasValidSnapToken()) {
                    return [
                        'reused' => true,
                        'payment' => $activePayment,
                        'order' => $lockedOrder,
                    ];
                }

                if ($activePayment->isSnapRequestInFlight()) {
                    throw new PaymentInFlightException(
                        'Pembayaran sedang diproses. Silakan coba lagi beberapa saat.'
                    );
                }

                if ($activePayment->isSnapRequestUncertain()) {
                    if ($activePayment->provider_status !== 'snap_uncertain') {
                        $activePayment->update(['provider_status' => 'snap_uncertain']);
                    }

                    throw new PaymentInFlightException(
                        'Status permintaan pembayaran sebelumnya belum pasti. Silakan periksa status pembayaran atau coba lagi beberapa saat.'
                    );
                }

                if ($activePayment->isSnapTokenExpired()) {
                    $activePayment->update([
                        'status' => PaymentStatus::EXPIRED,
                        'provider_status' => $activePayment->provider_status ?? 'expired',
                    ]);
                } else {
                    throw new PaymentInFlightException(
                        'Pembayaran sedang diproses. Silakan coba lagi beberapa saat.'
                    );
                }
            }

            if (in_array($lockedOrder->status, ['expired', 'failed'], true)) {
                $lockedOrder->update(['status' => 'pending']);
            }

            $attemptNumber = ((int) $lockedOrder->payments()->max('attempt_number')) + 1;
            $midtransOrderId = $attemptNumber === 1
                ? $lockedOrder->order_number
                : "{$lockedOrder->order_number}-{$attemptNumber}";

            $payment = Payment::create([
                'order_id' => $lockedOrder->id,
                'attempt_number' => $attemptNumber,
                'midtrans_order_id' => $midtransOrderId,
                'amount' => $lockedOrder->price_snapshot,
                'status' => PaymentStatus::PENDING,
                'provider_status' => 'requesting_snap',
                'snap_requested_at' => now(),
            ]);

            return [
                'reused' => false,
                'payment' => $payment,
                'order' => $lockedOrder,
            ];
        });

        /** @var Payment $payment */
        $payment = $preparation['payment'];

        if ($preparation['reused']) {
            return [
                'payment' => $payment,
                'snap_token' => (string) $payment->snap_token,
                'reused' => true,
            ];
        }

        /** @var Order $lockedOrder */
        $lockedOrder = $preparation['order'];
        $params = $this->buildSnapParams($lockedOrder, $payment);

        try {
            $snapToken = $this->snapClient->getSnapToken($params);
        } catch (\Throwable $e) {
            $isUncertain = $this->isUncertainGatewayFailure($e);

            $payment->update([
                'status' => $isUncertain ? PaymentStatus::PENDING : PaymentStatus::FAILED,
                'provider_status' => $isUncertain ? 'snap_uncertain' : 'gateway_error',
            ]);

            Log::error('Midtrans Snap token creation failed', [
                'order_id' => $lockedOrder->id,
                'payment_id' => $payment->id,
                'midtrans_order_id' => $payment->midtrans_order_id,
                'uncertain' => $isUncertain,
                'error' => $e->getMessage(),
            ]);

            throw new PaymentGatewayException('Gagal menghubungi gateway pembayaran. Silakan coba lagi.');
        }

        $payment->update([
            'snap_token' => $snapToken,
            'snap_expires_at' => now()->addHours(24),
            'provider_status' => 'pending',
        ]);

        return [
            'payment' => $payment->fresh(),
            'snap_token' => $snapToken,
            'reused' => false,
        ];
    }

    private function isUncertainGatewayFailure(\Throwable $e): bool
    {
        $message = strtolower($e->getMessage());

        foreach (['timed out', 'timeout', 'curl error 28', 'connection refused', 'could not resolve', 'network'] as $needle) {
            if (str_contains($message, $needle)) {
                return true;
            }
        }

        return false;
    }

    private function buildSnapParams(Order $order, Payment $payment): array
    {
        $amount = (int) round((float) $order->price_snapshot);

        return [
            'transaction_details' => [
                'order_id' => $payment->midtrans_order_id,
                'gross_amount' => $amount,
            ],
            'customer_details' => [
                'first_name' => $order->user->name,
                'email' => $order->user->email,
            ],
            'item_details' => [[
                'id' => (string) $order->product_id,
                'price' => $amount,
                'quantity' => 1,
                'name' => $order->product_name_snapshot,
            ]],
        ];
    }
}
