<?php

namespace App\Http\Resources;

use App\Enums\PaymentStatus;
use App\Models\Payment;
use App\Models\TopUpTransaction;
use App\Services\TopUp\TopUpProviderManager;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Collection;

class OrderResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var Collection<int, Payment> $payments */
        $payments = $this->relationLoaded('payments')
            ? $this->payments
            : $this->payments()->select([
                'id',
                'order_id',
                'attempt_number',
                'status',
                'provider_status',
                'snap_token',
                'snap_requested_at',
                'midtrans_transaction_id',
                'payment_method',
            ])->get();

        /** @var Payment|null $payment */
        $payment = $this->relationLoaded('payment')
            ? $this->payment
            : $payments->sortByDesc('attempt_number')->first();

        $topUpTransaction = $this->topUpTransaction;
        $game = $this->product?->game;

        $paymentStatus = $payment?->status instanceof \BackedEnum
            ? $payment->status->value
            : ($payment?->status !== null ? (string) $payment->status : null);

        $topUpStatus = $topUpTransaction?->status !== null
            ? (string) $topUpTransaction->status
            : null;

        $isSimulated = $topUpTransaction !== null && (
            $topUpTransaction->provider === TopUpProviderManager::DRIVER_MOCK
            || (bool) ($topUpTransaction->response_payload['is_simulated'] ?? false)
        );

        $anyAttemptHasLateSettlementMarker = $payments->contains(
            fn (Payment $attempt): bool => $attempt->hasLateSettlementReconciliationRequired()
        );
        $anyAttemptIsPaid = $payments->contains(
            fn (Payment $attempt): bool => $attempt->status === PaymentStatus::PAID
        );

        $hasLateSettlement = $anyAttemptHasLateSettlementMarker
            || (in_array($this->status, ['cancelled', 'expired'], true) && ($paymentStatus === PaymentStatus::PAID->value || $anyAttemptIsPaid));

        return [
            'id' => $this->id,
            'order_number' => $this->order_number,
            'game_name' => $game?->name,
            'game_slug' => $game?->slug,
            'product_name' => $this->product_name_snapshot,
            'price' => $this->price_snapshot,
            'game_account_id' => $this->game_account_id,
            'game_server_id' => $this->game_server_id,
            'status' => $this->status,
            'payment_status' => $paymentStatus,
            'top_up_status' => $topUpStatus,
            'late_settlement_detected' => $hasLateSettlement,
            'is_simulated' => $isSimulated,
            'environment' => $isSimulated ? 'demo' : null,
            'failure_message' => $this->resolveSafeFailureMessage($paymentStatus, $topUpStatus, $hasLateSettlement),
            'expires_at' => $this->expires_at?->toIso8601String(),
            'cancelled_at' => $this->cancelled_at?->toIso8601String(),
            'cancellation_reason' => $this->cancellation_reason,
            'can_cancel' => $this->resolveCanCancel($payments, $topUpTransaction),
            'created_at' => $this->created_at,
        ];
    }

    /**
     * @param  Collection<int, Payment>  $payments
     */
    private function resolveCanCancel(Collection $payments, ?TopUpTransaction $topUpTransaction): bool
    {
        if ($this->status !== 'pending') {
            return false;
        }

        if ($this->expires_at !== null && $this->expires_at->lte(now())) {
            return false;
        }

        if ($topUpTransaction !== null) {
            return false;
        }

        foreach ($payments as $attempt) {
            if ($attempt->blocksOrderCancellation()) {
                return false;
            }
        }

        return true;
    }

    /**
     * Produce a sanitized, user-safe failure message without exposing raw provider
     * responses, internal exceptions, URLs, or credentials.
     */
    private function resolveSafeFailureMessage(?string $paymentStatus, ?string $topUpStatus, bool $hasLateSettlement = false): ?string
    {
        if (! in_array($this->status, ['failed', 'expired', 'cancelled'], true)) {
            return null;
        }

        if ($paymentStatus === PaymentStatus::PAID->value && ($topUpStatus === 'failed' || $this->status === 'failed')) {
            return 'Pembayaran Anda telah diterima, namun pengiriman item top-up gagal diproses oleh provider. Jangan melakukan pembayaran ulang; silakan hubungi tim dukungan dengan menyertakan nomor pesanan Anda.';
        }

        if ($hasLateSettlement && $this->status === 'cancelled') {
            return 'Penyedia pembayaran melaporkan pembayaran telah diterima setelah pesanan dibatalkan. Pesanan tetap berstatus dibatalkan sambil menunggu peninjauan atau rekonsiliasi manual, dan pengiriman top-up belum dikonfirmasi atau dijalankan otomatis. Jangan mengulang pembayaran atau membuat pesanan duplikat hingga peninjauan selesai; silakan hubungi tim dukungan dengan menyertakan nomor pesanan Anda.';
        }

        if ($hasLateSettlement && $this->status === 'expired') {
            return 'Penyedia pembayaran melaporkan pembayaran telah diterima setelah batas waktu pesanan berakhir. Pesanan tetap berstatus kedaluwarsa sambil menunggu peninjauan atau rekonsiliasi manual, dan pengiriman top-up belum dikonfirmasi atau dijalankan otomatis. Jangan mengulang pembayaran atau membuat pesanan duplikat hingga peninjauan selesai; silakan hubungi tim dukungan dengan menyertakan nomor pesanan Anda.';
        }

        if ($hasLateSettlement && $this->status === 'failed') {
            return 'Penyedia pembayaran melaporkan pembayaran telah diterima setelah percobaan pembayaran dinyatakan gagal. Pesanan tetap berstatus gagal sambil menunggu peninjauan atau rekonsiliasi manual, dan pengiriman top-up belum dikonfirmasi atau dijalankan otomatis. Jangan melakukan pembayaran ulang atau membuat pesanan duplikat hingga peninjauan selesai; silakan hubungi tim dukungan dengan menyertakan nomor pesanan Anda.';
        }

        if ($this->status === 'cancelled') {
            return 'Pesanan dibatalkan sebelum pembayaran diselesaikan.';
        }

        if ($paymentStatus !== null) {
            return match ($paymentStatus) {
                PaymentStatus::FAILED->value => 'Pembayaran gagal diproses. Silakan buat pesanan baru untuk mencoba kembali.',
                PaymentStatus::CANCELLED->value => 'Pembayaran dibatalkan sebelum transaksi diselesaikan.',
                PaymentStatus::EXPIRED->value => 'Batas waktu pembayaran telah berakhir sebelum transaksi diselesaikan.',
                PaymentStatus::REFUNDED->value => 'Dana pembayaran untuk pesanan ini telah dikembalikan (refund).',
                default => $this->status === 'expired'
                    ? 'Pesanan telah kedaluwarsa karena melewati batas waktu pembayaran.'
                    : 'Pesanan gagal diproses. Silakan hubungi tim dukungan atau buat pesanan baru.',
            };
        }

        return $this->status === 'expired'
            ? 'Pesanan telah kedaluwarsa karena melewati batas waktu pembayaran.'
            : 'Pesanan gagal diproses. Silakan buat pesanan baru untuk mencoba kembali.';
    }
}
