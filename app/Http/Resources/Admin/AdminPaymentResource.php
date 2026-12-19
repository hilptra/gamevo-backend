<?php

namespace App\Http\Resources\Admin;

use App\Enums\PaymentStatus;
use App\Models\Payment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AdminPaymentResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $status = $this->status instanceof PaymentStatus
            ? $this->status->value
            : (string) $this->status;

        $reconciliationReason = $this->resolveReconciliationReason();

        return [
            'id' => $this->id,
            'order_id' => $this->order_id,
            'attempt_number' => (int) $this->attempt_number,
            'payment_method' => $this->payment_method,
            'midtrans_order_id' => $this->midtrans_order_id,
            'midtrans_transaction_id' => $this->midtrans_transaction_id,
            'amount' => (string) $this->amount,
            'status' => $status,
            'provider_status' => $this->provider_status,
            'fraud_status' => $this->fraud_status,
            'has_snap_token' => filled($this->snap_token),
            'paid_at' => $this->paid_at?->toIso8601String(),
            'snap_requested_at' => $this->snap_requested_at?->toIso8601String(),
            'snap_expires_at' => $this->snap_expires_at?->toIso8601String(),
            'needs_reconciliation' => $reconciliationReason !== null,
            'reconciliation_reason' => $reconciliationReason,
            'order' => $this->whenLoaded('order', function (): ?array {
                if (! $this->order) {
                    return null;
                }

                return [
                    'id' => $this->order->id,
                    'order_number' => $this->order->order_number,
                    'status' => $this->order->status,
                    'product_name_snapshot' => $this->order->product_name_snapshot,
                    'price_snapshot' => (string) $this->order->price_snapshot,
                    'game_account_id' => $this->order->game_account_id,
                    'game_server_id' => $this->order->game_server_id,
                    'customer' => $this->order->relationLoaded('user') && $this->order->user ? [
                        'id' => $this->order->user->id,
                        'name' => $this->order->user->name,
                        'email' => $this->order->user->email,
                    ] : null,
                    'product' => $this->order->relationLoaded('product') && $this->order->product ? [
                        'id' => $this->order->product->id,
                        'name' => $this->order->product->name,
                        'game' => $this->order->product->relationLoaded('game') && $this->order->product->game ? [
                            'id' => $this->order->product->game->id,
                            'name' => $this->order->product->game->name,
                            'slug' => $this->order->product->game->slug,
                        ] : null,
                    ] : null,
                ];
            }),
            'order_attempts' => $this->when(
                $this->relationLoaded('order') && $this->order !== null && $this->order->relationLoaded('payments'),
                fn () => $this->order->payments->map(fn (Payment $attempt): array => [
                    'id' => $attempt->id,
                    'attempt_number' => (int) $attempt->attempt_number,
                    'payment_method' => $attempt->payment_method,
                    'midtrans_order_id' => $attempt->midtrans_order_id,
                    'midtrans_transaction_id' => $attempt->midtrans_transaction_id,
                    'amount' => (string) $attempt->amount,
                    'status' => $attempt->status instanceof PaymentStatus ? $attempt->status->value : (string) $attempt->status,
                    'provider_status' => $attempt->provider_status,
                    'fraud_status' => $attempt->fraud_status,
                    'paid_at' => $attempt->paid_at?->toIso8601String(),
                    'snap_expires_at' => $attempt->snap_expires_at?->toIso8601String(),
                    'created_at' => $attempt->created_at?->toIso8601String(),
                ])->values()
            ),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }

    private function resolveReconciliationReason(): ?string
    {
        if ($this->status === PaymentStatus::CHALLENGED) {
            return 'challenged';
        }

        if ($this->provider_status === Payment::PROVIDER_STATUS_LATE_SETTLEMENT) {
            return 'late_settlement';
        }

        if ($this->status === PaymentStatus::PENDING && $this->provider_status === 'snap_uncertain') {
            return 'snap_uncertain';
        }

        if ($this->resource instanceof Payment && $this->resource->isSnapRequestUncertain()) {
            return 'stale_snap_request';
        }

        if (
            $this->status === PaymentStatus::PAID
            && $this->relationLoaded('order')
            && $this->order !== null
            && ! in_array($this->order->status, ['paid', 'processing', 'success'], true)
        ) {
            return 'late_settlement';
        }

        return null;
    }
}
