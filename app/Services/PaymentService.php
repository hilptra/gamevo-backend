<?php

namespace App\Services;

use App\Enums\PaymentStatus;
use App\Exceptions\PaymentGatewayException;
use App\Exceptions\PaymentInFlightException;
use App\Models\Order;
use App\Models\Payment;
use App\Services\Midtrans\MidtransSnapClient;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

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
        try {
            $preparation = DB::transaction(function () use ($order): array {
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

                if ($lockedOrder->status === 'cancelled') {
                    throw ValidationException::withMessages([
                        'order_id' => ['Pesanan ini sudah dibatalkan dan tidak dapat dibayar.'],
                    ]);
                }

                if (
                    $lockedOrder->isExpired()
                    || $lockedOrder->cancellation_reason === Order::CANCELLATION_REASON_PAYMENT_EXPIRED
                ) {
                    throw ValidationException::withMessages([
                        'order_id' => ['Batas waktu pembayaran pesanan telah berakhir. Silakan buat pesanan baru.'],
                    ]);
                }

                $lockedPayments = Payment::where('order_id', $lockedOrder->id)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                if ($lockedPayments->contains(fn (Payment $payment): bool => $payment->status === PaymentStatus::REFUNDED)) {
                    throw ValidationException::withMessages([
                        'order_id' => ['Order ini sudah di-refund dan tidak dapat dibayar ulang. Silakan buat pesanan baru.'],
                    ]);
                }

                if ($lockedPayments->contains(fn (Payment $payment): bool => $payment->hasLateSettlementReconciliationRequired())) {
                    throw ValidationException::withMessages([
                        'order_id' => ['Pesanan ini memiliki indikasi pembayaran yang memerlukan peninjauan manual dan tidak dapat dibayar ulang. Silakan hubungi tim dukungan.'],
                    ]);
                }

                /** @var Payment|null $activePayment */
                $activePayment = $lockedPayments
                    ->sortByDesc('attempt_number')
                    ->first(fn (Payment $payment): bool => $payment->status->isActive());

                if ($activePayment) {
                    if ($activePayment->status !== PaymentStatus::PENDING) {
                        throw ValidationException::withMessages([
                            'order_id' => ['Order ini sudah memiliki pembayaran aktif.'],
                        ]);
                    }

                    if (
                        $lockedOrder->expires_at !== null
                        && filled($activePayment->snap_token)
                        && ! $activePayment->hasKnownExternalSnapExpiry()
                    ) {
                        return [
                            'action' => 'in_flight',
                            'message' => 'Masa berlaku sesi pembayaran sebelumnya tidak dapat dipastikan. Silakan periksa status pesanan Anda sebelum mencoba kembali.',
                        ];
                    }

                    if ($activePayment->hasValidSnapToken()) {
                        if ($lockedOrder->expires_at !== null) {
                            $reuseBufferSeconds = max(0, (int) config('orders.snap_reuse_buffer_seconds', 60));
                            $remainingOrderSeconds = (int) floor(now()->diffInSeconds($lockedOrder->expires_at, false));
                            $remainingSessionSeconds = (int) floor(now()->diffInSeconds($activePayment->snap_session_expires_at, false));

                            if ($remainingOrderSeconds <= $reuseBufferSeconds || $remainingSessionSeconds <= $reuseBufferSeconds) {
                                throw ValidationException::withMessages([
                                    'order_id' => ['Sisa waktu pembayaran pesanan terlalu singkat untuk melanjutkan sesi pembayaran. Silakan periksa status pesanan atau buat pesanan baru.'],
                                ]);
                            }
                        }

                        return [
                            'reused' => true,
                            'payment' => $activePayment,
                            'order' => $lockedOrder,
                        ];
                    }

                    if ($activePayment->isSnapRequestInFlight()) {
                        return [
                            'action' => 'in_flight',
                            'message' => 'Pembayaran sedang diproses. Silakan coba lagi beberapa saat.',
                        ];
                    }

                    if ($activePayment->isSnapRequestUncertain()) {
                        if ($activePayment->provider_status !== 'snap_uncertain') {
                            $activePayment->update(['provider_status' => 'snap_uncertain']);
                        }

                        return [
                            'action' => 'in_flight',
                            'message' => 'Status permintaan pembayaran sebelumnya belum pasti. Silakan periksa status pembayaran atau coba lagi beberapa saat.',
                        ];
                    }

                    if ($activePayment->isSnapTokenExpired()) {
                        $activePayment->update([
                            'status' => PaymentStatus::EXPIRED,
                            'provider_status' => $activePayment->provider_status ?? 'expired',
                        ]);
                    } else {
                        if ($activePayment->provider_status !== 'snap_uncertain') {
                            $activePayment->update(['provider_status' => 'snap_uncertain']);
                        }

                        return [
                            'action' => 'in_flight',
                            'message' => 'Status permintaan pembayaran sebelumnya belum pasti. Silakan periksa status pembayaran atau coba lagi beberapa saat.',
                        ];
                    }
                }

                if (in_array($lockedOrder->status, ['expired', 'failed'], true)) {
                    $lockedOrder->update(['status' => 'pending']);
                }

                $this->resolveSnapDurationMinutes($lockedOrder, now());

                /** @var Payment|null $latestPayment */
                $latestPayment = $lockedPayments
                    ->sortByDesc('attempt_number')
                    ->first();

                if ($latestPayment && $latestPayment->isSafeToRetrySnapCreation()) {
                    $latestPayment->update([
                        'amount' => $lockedOrder->price_snapshot,
                        'status' => PaymentStatus::PENDING,
                        'provider_status' => 'requesting_snap',
                        'snap_requested_at' => now(),
                        'snap_token' => null,
                        'snap_expires_at' => null,
                        'snap_session_expires_at' => null,
                    ]);

                    return [
                        'reused' => false,
                        'payment' => $latestPayment->fresh(),
                        'order' => $lockedOrder,
                    ];
                }

                $attemptNumber = $latestPayment ? ($latestPayment->attempt_number + 1) : 1;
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
        } catch (UniqueConstraintViolationException) {
            throw new PaymentInFlightException(
                'Pembayaran sedang diproses. Silakan coba lagi beberapa saat.'
            );
        }

        if (($preparation['action'] ?? null) === 'in_flight') {
            throw new PaymentInFlightException((string) $preparation['message']);
        }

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
        $snapRequestAnchor = now()->startOfSecond();
        $externalDurationMinutes = $this->resolveSnapDurationMinutes($lockedOrder, $snapRequestAnchor);
        $externalSessionExpiresAt = $externalDurationMinutes !== null
            ? $snapRequestAnchor->copy()->addMinutes($externalDurationMinutes)
            : null;
        $params = $this->buildSnapParams($lockedOrder, $payment, $snapRequestAnchor, $externalDurationMinutes);

        try {
            // Execute external Midtrans HTTP request strictly outside any DB transaction.
            $rawSnapToken = $this->snapClient->getSnapToken($params);
            $snapToken = trim($rawSnapToken);

            if ($snapToken === '') {
                throw new PaymentGatewayException('Respons Snap Token dari Midtrans kosong atau tidak valid.');
            }
        } catch (Throwable $e) {
            $isUncertain = $this->isUncertainGatewayFailure($e);

            $outcome = $this->finalizeFailedSnapAttempt($lockedOrder->id, $payment->id, $isUncertain);

            if ($outcome === 'already_paid') {
                Log::info('Midtrans Snap call failed after payment already transitioned to PAID', [
                    'order_id' => $lockedOrder->id,
                    'payment_id' => $payment->id,
                    'midtrans_order_id' => $payment->midtrans_order_id,
                ]);

                throw ValidationException::withMessages([
                    'order_id' => ['Order ini sudah dibayar.'],
                ]);
            }

            Log::error('Midtrans Snap token creation failed', [
                'order_id' => $lockedOrder->id,
                'payment_id' => $payment->id,
                'midtrans_order_id' => $payment->midtrans_order_id,
                'uncertain' => $isUncertain,
                'error' => $e->getMessage(),
            ]);

            throw new PaymentGatewayException('Gagal menghubungi gateway pembayaran. Silakan coba lagi.');
        }

        $finalizedPayment = $this->finalizeSuccessfulSnapAttempt(
            $lockedOrder->id,
            $payment->id,
            $snapToken,
            $externalSessionExpiresAt
        );

        return [
            'payment' => $finalizedPayment,
            'snap_token' => $snapToken,
            'reused' => false,
        ];
    }

    private function finalizeSuccessfulSnapAttempt(
        int $orderId,
        int $paymentId,
        string $snapToken,
        ?CarbonInterface $externalSessionExpiresAt = null
    ): Payment {
        $result = DB::transaction(function () use ($orderId, $paymentId, $snapToken, $externalSessionExpiresAt): array {
            /** @var Order|null $lockedOrder */
            $lockedOrder = Order::whereKey($orderId)->lockForUpdate()->first();
            /** @var Payment $lockedPayment */
            $lockedPayment = Payment::whereKey($paymentId)->lockForUpdate()->firstOrFail();

            if (
                $lockedPayment->status === PaymentStatus::PAID
                || ($lockedOrder && in_array($lockedOrder->status, ['paid', 'processing', 'success'], true))
            ) {
                return [
                    'outcome' => 'already_paid',
                    'payment' => $lockedPayment,
                    'order' => $lockedOrder,
                ];
            }

            if (
                $lockedOrder
                && (
                    $lockedOrder->status === 'cancelled'
                    || $lockedOrder->status === 'expired'
                    || $lockedOrder->isExpired()
                )
            ) {
                if ($lockedPayment->status === PaymentStatus::PENDING && blank($lockedPayment->snap_token)) {
                    $lockedPayment->update([
                        'provider_status' => 'snap_uncertain',
                    ]);
                }

                return [
                    'outcome' => 'order_closed',
                    'payment' => $lockedPayment->fresh(),
                    'order' => $lockedOrder,
                ];
            }

            if ($lockedPayment->status !== PaymentStatus::PENDING) {
                return [
                    'outcome' => 'payment_changed',
                    'payment' => $lockedPayment,
                    'order' => $lockedOrder,
                ];
            }

            $defaultSnapExpiry = now()->addHours(24);
            $snapExpiresAt = $defaultSnapExpiry;
            if ($lockedOrder && $lockedOrder->expires_at !== null && $lockedOrder->expires_at->lt($snapExpiresAt)) {
                $snapExpiresAt = $lockedOrder->expires_at;
            }
            if ($externalSessionExpiresAt !== null && $externalSessionExpiresAt->lt($snapExpiresAt)) {
                $snapExpiresAt = $externalSessionExpiresAt;
            }

            $lockedPayment->update([
                'snap_token' => $snapToken,
                'snap_expires_at' => $snapExpiresAt,
                'snap_session_expires_at' => $externalSessionExpiresAt,
                'provider_status' => 'pending',
            ]);

            return [
                'outcome' => 'finalized',
                'payment' => $lockedPayment->fresh(),
                'order' => $lockedOrder,
            ];
        });

        if ($result['outcome'] === 'already_paid') {
            throw ValidationException::withMessages([
                'order_id' => ['Order ini sudah dibayar.'],
            ]);
        }

        if ($result['outcome'] === 'order_closed') {
            /** @var Payment $payment */
            $payment = $result['payment'];
            /** @var Order|null $order */
            $order = $result['order'];

            Log::warning('Midtrans Snap token received after order closed; marked payment uncertain for reconciliation', [
                'order_id' => $order?->id ?? $orderId,
                'payment_id' => $payment->id,
                'midtrans_order_id' => $payment->midtrans_order_id,
                'order_status' => $order?->status,
            ]);

            throw new PaymentInFlightException(
                'Pesanan telah dibatalkan atau melewati batas waktu pembayaran saat transaksi gateway diproses. Status pembayaran ditandai untuk rekonsiliasi; silakan periksa status pesanan Anda.'
            );
        }

        if ($result['outcome'] === 'payment_changed') {
            throw new PaymentGatewayException(
                'Status pembayaran telah berubah sebelum Snap token disimpan. Silakan muat ulang status pembayaran.'
            );
        }

        return $result['payment'];
    }

    private function finalizeFailedSnapAttempt(int $orderId, int $paymentId, bool $isUncertain): string
    {
        return DB::transaction(function () use ($orderId, $paymentId, $isUncertain): string {
            /** @var Order|null $lockedOrder */
            $lockedOrder = Order::whereKey($orderId)->lockForUpdate()->first();
            /** @var Payment|null $lockedPayment */
            $lockedPayment = Payment::whereKey($paymentId)->lockForUpdate()->first();

            if (! $lockedPayment) {
                return 'not_found';
            }

            if (
                $lockedPayment->status === PaymentStatus::PAID
                || ($lockedOrder && in_array($lockedOrder->status, ['paid', 'processing', 'success'], true))
            ) {
                return 'already_paid';
            }

            if (
                $lockedPayment->status !== PaymentStatus::PENDING
                || filled($lockedPayment->snap_token)
            ) {
                return 'unchanged';
            }

            $lockedPayment->update([
                'status' => $isUncertain ? PaymentStatus::PENDING : PaymentStatus::FAILED,
                'provider_status' => $isUncertain ? 'snap_uncertain' : 'gateway_error',
            ]);

            return 'updated';
        });
    }

    private function isUncertainGatewayFailure(Throwable $e): bool
    {
        if ($e instanceof PaymentInFlightException) {
            return true;
        }

        $code = (int) $e->getCode();
        if (in_array($code, [6, 7, 28, 35, 52, 55, 56], true) || ($code >= 500 && $code < 600)) {
            return true;
        }

        $message = strtolower($e->getMessage());

        $uncertainNeedles = [
            'timed out',
            'timeout',
            'curl error',
            'connection refused',
            'connection reset',
            'reset by peer',
            'recv failure',
            'empty reply',
            'broken pipe',
            'could not resolve',
            'failed to connect',
            'network',
            'ssl',
            'eof',
            'incomplete',
            'kosong',
            'tidak valid',
            'invalid json',
            'http status code: 5',
            '"status_code":"5',
            '"status_code": "5',
            'order_id sudah digunakan',
            'order_id has already been taken',
            'already been taken',
        ];

        foreach ($uncertainNeedles as $needle) {
            if (str_contains($message, $needle)) {
                return true;
            }
        }

        return false;
    }

    private function resolveSnapDurationMinutes(Order $order, CarbonInterface $now): ?int
    {
        if ($order->expires_at === null) {
            return null;
        }

        $minMinutes = max(5, (int) config('orders.snap_min_duration_minutes', 5));
        $remainingSeconds = (int) floor($now->diffInSeconds($order->expires_at, false));
        $durationMinutes = intdiv($remainingSeconds, 60);

        if ($durationMinutes < $minMinutes) {
            throw ValidationException::withMessages([
                'order_id' => ['Sisa waktu pembayaran pesanan terlalu singkat untuk memulai sesi pembayaran baru. Silakan buat pesanan baru.'],
            ]);
        }

        return min($durationMinutes, 24 * 60);
    }

    private function buildSnapParams(
        Order $order,
        Payment $payment,
        ?CarbonInterface $now = null,
        ?int $durationMinutes = null
    ): array {
        $amount = (int) round((float) $order->price_snapshot);

        $params = [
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

        if ($order->expires_at !== null) {
            $effectiveNow = $now ?? now();
            $effectiveDuration = $durationMinutes ?? $this->resolveSnapDurationMinutes($order, $effectiveNow);

            $params['expiry'] = [
                'start_time' => $effectiveNow->format('Y-m-d H:i:s O'),
                'unit' => 'minute',
                'duration' => $effectiveDuration,
            ];
            $params['page_expiry'] = [
                'unit' => 'minute',
                'duration' => $effectiveDuration,
            ];
        }

        return $params;
    }
}
