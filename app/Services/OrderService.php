<?php

namespace App\Services;

use App\Enums\PaymentStatus;
use App\Exceptions\OrderCancellationException;
use App\Models\Game;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\TopUpTransaction;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class OrderService
{
    public function validateGameAccount(string $gameAccountId, ?string $gameServerId): array
    {
        // Validasi dummy untuk MVP. Nanti bagian ini yang diganti
        // dengan pemanggilan API provider asli (mis. cek ke Digiflazz).
        return [
            'valid' => true,
            'username' => 'Player_'.substr($gameAccountId, -4),
        ];
    }

    public function createOrder(
        User $user,
        Product $product,
        string $gameAccountId,
        ?string $gameServerId,
        ?int $expectedGameId = null
    ): Order {
        if (blank($gameAccountId)) {
            throw ValidationException::withMessages([
                'game_account_id' => ['User ID game wajib diisi.'],
            ]);
        }

        $maxAttempts = 3;

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            try {
                return DB::transaction(function () use ($user, $product, $gameAccountId, $gameServerId, $expectedGameId): Order {
                    /** @var Product $lockedProduct */
                    $lockedProduct = Product::whereKey($product->id)
                        ->lockForUpdate()
                        ->firstOrFail();

                    /** @var Game|null $lockedGame */
                    $lockedGame = Game::whereKey($lockedProduct->game_id)
                        ->lockForUpdate()
                        ->first();

                    if (! $lockedProduct->is_active) {
                        throw ValidationException::withMessages([
                            'product_id' => ['Produk tidak tersedia atau nonaktif.'],
                        ]);
                    }

                    if (! $lockedGame || ! $lockedGame->is_active) {
                        throw ValidationException::withMessages([
                            'product_id' => ['Game tidak tersedia atau nonaktif.'],
                        ]);
                    }

                    if ($expectedGameId !== null && $lockedProduct->game_id !== $expectedGameId) {
                        throw ValidationException::withMessages([
                            'product_id' => ['Produk tidak sesuai dengan game yang dipilih.'],
                        ]);
                    }

                    if ($lockedGame->requires_server_id && blank($gameServerId)) {
                        throw ValidationException::withMessages([
                            'game_server_id' => ['Server ID wajib diisi untuk game ini!'],
                        ]);
                    }

                    $minSnapMinutes = max(5, (int) config('orders.snap_min_duration_minutes', 5));
                    $configuredExpiry = config('orders.payment_expiry_minutes', 15);
                    $expiryMinutes = max(
                        $minSnapMinutes,
                        is_numeric($configuredExpiry) && (int) $configuredExpiry > 0 ? (int) $configuredExpiry : 15
                    );

                    return Order::create([
                        'order_number' => $this->generateOrderNumber(),
                        'user_id' => $user->id,
                        'product_id' => $lockedProduct->id,
                        'game_account_id' => $gameAccountId,
                        'game_server_id' => $gameServerId,
                        'product_name_snapshot' => $lockedProduct->name,
                        'price_snapshot' => $lockedProduct->price,
                        'status' => 'pending',
                        'expires_at' => now()->addMinutes($expiryMinutes),
                    ]);
                });
            } catch (UniqueConstraintViolationException $e) {
                if ($attempt === $maxAttempts) {
                    throw $e;
                }
            }
        }

        throw new \LogicException('Unreachable order creation state.');
    }

    /**
     * Cancel an eligible unpaid order on behalf of its owner using strict Order -> Payment -> TopUpTransaction locking.
     *
     * @return array{order: Order, already_cancelled: bool}
     *
     * @throws AuthorizationException
     * @throws OrderCancellationException
     */
    public function cancelOrder(Order $order, User $user): array
    {
        return DB::transaction(function () use ($order, $user): array {
            /** @var Order $lockedOrder */
            $lockedOrder = Order::whereKey($order->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ((int) $lockedOrder->user_id !== (int) $user->id) {
                throw new AuthorizationException('Anda tidak memiliki izin untuk membatalkan pesanan ini.');
            }

            /** @var Collection<int, Payment> $lockedPayments */
            $lockedPayments = Payment::where('order_id', $lockedOrder->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            /** @var TopUpTransaction|null $lockedTopUp */
            $lockedTopUp = TopUpTransaction::where('order_id', $lockedOrder->id)
                ->lockForUpdate()
                ->first();

            if ($lockedOrder->status === 'cancelled') {
                return [
                    'order' => $lockedOrder,
                    'already_cancelled' => true,
                ];
            }

            if ($lockedOrder->status === 'expired' || $lockedOrder->isExpired()) {
                throw new OrderCancellationException(
                    'Pesanan sudah kedaluwarsa karena melewati batas waktu pembayaran.'
                );
            }

            if ($lockedOrder->status !== 'pending') {
                throw new OrderCancellationException(
                    'Pesanan dengan status saat ini tidak dapat dibatalkan.'
                );
            }

            $blockReason = $this->evaluateCancellationBlockReason($lockedOrder, $lockedPayments, $lockedTopUp);
            if ($blockReason !== null) {
                throw new OrderCancellationException($blockReason);
            }

            $now = now();

            foreach ($lockedPayments as $lockedPayment) {
                if ($lockedPayment->status === PaymentStatus::PENDING) {
                    $lockedPayment->update([
                        'status' => PaymentStatus::CANCELLED,
                        'provider_status' => 'customer_cancelled',
                    ]);
                }
            }

            $lockedOrder->update([
                'status' => 'cancelled',
                'cancelled_at' => $lockedOrder->cancelled_at ?? $now,
                'cancellation_reason' => Order::CANCELLATION_REASON_CUSTOMER_CANCELLED,
            ]);

            Log::info('Order manually cancelled by customer', [
                'order_id' => $lockedOrder->id,
                'order_number' => $lockedOrder->order_number,
                'user_id' => $user->id,
            ]);

            return [
                'order' => $lockedOrder->fresh(),
                'already_cancelled' => false,
            ];
        });
    }

    /**
     * Find and expire overdue unpaid orders in safe, locked batches.
     *
     * @return array{scanned: int, expired: int, skipped: int}
     */
    public function expireUnpaidOrders(?int $batchSize = null): array
    {
        $effectiveBatchSize = max(1, $batchSize ?? (int) config('orders.expire_batch_size', 100));
        $scanned = 0;
        $expired = 0;
        $skipped = 0;

        Order::query()
            ->select('id')
            ->where('status', 'pending')
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now())
            ->chunkById($effectiveBatchSize, function (Collection $orders) use (&$scanned, &$expired, &$skipped): void {
                foreach ($orders as $candidate) {
                    $scanned++;
                    $candidateId = (int) $candidate->id;

                    try {
                        $outcome = $this->expireSingleOrder($candidateId);

                        if ($outcome === 'expired') {
                            $expired++;
                        } else {
                            $skipped++;
                        }
                    } catch (Throwable $e) {
                        $skipped++;
                        Log::error('Failed to expire unpaid order during batch processing', [
                            'order_id' => $candidateId,
                            'exception' => $e::class,
                            'message' => $e->getMessage(),
                        ]);
                    }
                }
            }, 'id');

        return [
            'scanned' => $scanned,
            'expired' => $expired,
            'skipped' => $skipped,
        ];
    }

    /**
     * Re-check state under lock and expire a single unpaid order if still safely eligible.
     */
    public function expireSingleOrder(int $orderId): string
    {
        return DB::transaction(function () use ($orderId): string {
            /** @var Order|null $lockedOrder */
            $lockedOrder = Order::whereKey($orderId)
                ->lockForUpdate()
                ->first();

            if (! $lockedOrder) {
                return 'skipped';
            }

            /** @var Collection<int, Payment> $lockedPayments */
            $lockedPayments = Payment::where('order_id', $lockedOrder->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            /** @var TopUpTransaction|null $lockedTopUp */
            $lockedTopUp = TopUpTransaction::where('order_id', $lockedOrder->id)
                ->lockForUpdate()
                ->first();

            if ($lockedOrder->status !== 'pending') {
                return 'skipped';
            }

            if (! $lockedOrder->isExpired()) {
                return 'skipped';
            }

            $blockReason = $this->evaluateExpirationBlockReason($lockedOrder, $lockedPayments, $lockedTopUp);
            if ($blockReason !== null) {
                Log::warning('Skipping automatic order expiration due to payment or fulfillment state', [
                    'order_id' => $lockedOrder->id,
                    'order_number' => $lockedOrder->order_number,
                    'reason' => $blockReason,
                ]);

                return 'skipped';
            }

            $now = now();

            foreach ($lockedPayments as $lockedPayment) {
                if ($lockedPayment->status === PaymentStatus::PENDING) {
                    $lockedPayment->update([
                        'status' => PaymentStatus::EXPIRED,
                        'provider_status' => 'order_expired',
                    ]);
                }
            }

            $lockedOrder->update([
                'status' => 'expired',
                'cancelled_at' => $lockedOrder->cancelled_at ?? $now,
                'cancellation_reason' => Order::CANCELLATION_REASON_PAYMENT_EXPIRED,
            ]);

            Log::info('Unpaid order automatically expired', [
                'order_id' => $lockedOrder->id,
                'order_number' => $lockedOrder->order_number,
            ]);

            return 'expired';
        });
    }

    /**
     * Evaluate whether an order has any payment or fulfillment state that forbids cancellation/expiration.
     *
     * @param  Collection<int, Payment>  $lockedPayments
     */
    private function evaluateCancellationBlockReason(
        Order $lockedOrder,
        Collection $lockedPayments,
        ?TopUpTransaction $lockedTopUp
    ): ?string {
        if (in_array($lockedOrder->status, ['paid', 'processing', 'success'], true)) {
            return 'Pesanan yang sudah dibayar atau sedang diproses tidak dapat dibatalkan.';
        }

        if ($lockedTopUp !== null) {
            return 'Pesanan tidak dapat dibatalkan karena proses pengiriman top-up sudah dimulai atau tercatat.';
        }

        foreach ($lockedPayments as $lockedPayment) {
            if ($lockedPayment->hasLateSettlementReconciliationRequired()) {
                return 'Pembayaran pesanan ditandai memerlukan rekonsiliasi late settlement.';
            }

            if ($lockedPayment->status === PaymentStatus::PAID) {
                return 'Pesanan yang pembayarannya sudah lunas tidak dapat dibatalkan.';
            }

            if ($lockedPayment->status === PaymentStatus::REFUNDED) {
                return 'Pesanan dengan status pembayaran refund tidak dapat dibatalkan.';
            }

            if ($lockedPayment->status === PaymentStatus::CHALLENGED) {
                return 'Pembayaran pesanan sedang dalam verifikasi keamanan Midtrans dan tidak dapat dibatalkan langsung.';
            }

            if ($lockedPayment->blocksOrderCancellation()) {
                return 'Status pembayaran sedang dalam proses, memiliki sesi pembayaran aktif, atau menunggu kepastian gateway. Periksa status pembayaran terlebih dahulu.';
            }
        }

        return null;
    }

    /**
     * Evaluate whether an overdue order has any payment or fulfillment state that forbids automatic expiration.
     *
     * @param  Collection<int, Payment>  $lockedPayments
     */
    private function evaluateExpirationBlockReason(
        Order $lockedOrder,
        Collection $lockedPayments,
        ?TopUpTransaction $lockedTopUp
    ): ?string {
        if (in_array($lockedOrder->status, ['paid', 'processing', 'success'], true)) {
            return 'Pesanan yang sudah dibayar atau sedang diproses tidak dapat dikedaluwarsakan.';
        }

        if ($lockedTopUp !== null) {
            return 'Pesanan tidak dapat dikedaluwarsakan karena proses pengiriman top-up sudah dimulai atau tercatat.';
        }

        $graceSeconds = max(0, (int) config('orders.expire_snap_grace_seconds', 120));

        foreach ($lockedPayments as $lockedPayment) {
            if ($lockedPayment->hasLateSettlementReconciliationRequired()) {
                return 'Pembayaran pesanan ditandai memerlukan rekonsiliasi late settlement.';
            }

            if ($lockedPayment->status === PaymentStatus::PAID) {
                return 'Pesanan yang pembayarannya sudah lunas tidak dapat dikedaluwarsakan.';
            }

            if ($lockedPayment->status === PaymentStatus::REFUNDED) {
                return 'Pesanan dengan status pembayaran refund tidak dapat dikedaluwarsakan.';
            }

            if ($lockedPayment->status === PaymentStatus::CHALLENGED) {
                return 'Pembayaran pesanan sedang dalam verifikasi keamanan Midtrans dan tidak dapat dikedaluwarsakan.';
            }

            if ($lockedPayment->blocksOrderExpiration($graceSeconds)) {
                return 'Sesi pembayaran eksternal masih mungkin aktif, belum diketahui batas akhirnya, atau berada dalam masa tenggang.';
            }
        }

        return null;
    }

    private function generateOrderNumber(): string
    {
        return 'ORD-'.now()->format('Ymd').'-'.strtoupper(Str::random(6));
    }
}
