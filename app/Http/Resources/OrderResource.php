<?php

namespace App\Http\Resources;

use App\Enums\PaymentStatus;
use App\Services\TopUp\TopUpProviderManager;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class OrderResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $payment = $this->payment;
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
            'is_simulated' => $isSimulated,
            'environment' => $isSimulated ? 'demo' : null,
            'failure_message' => $this->resolveSafeFailureMessage($paymentStatus, $topUpStatus),
            'created_at' => $this->created_at,
        ];
    }

    /**
     * Produce a sanitized, user-safe failure message without exposing raw provider
     * responses, internal exceptions, URLs, or credentials.
     */
    private function resolveSafeFailureMessage(?string $paymentStatus, ?string $topUpStatus): ?string
    {
        if (! in_array($this->status, ['failed', 'expired'], true)) {
            return null;
        }

        if ($paymentStatus === PaymentStatus::PAID->value && ($topUpStatus === 'failed' || $this->status === 'failed')) {
            return 'Pembayaran Anda telah diterima, namun pengiriman item top-up gagal diproses oleh provider. Jangan melakukan pembayaran ulang; silakan hubungi tim dukungan dengan menyertakan nomor pesanan Anda.';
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
