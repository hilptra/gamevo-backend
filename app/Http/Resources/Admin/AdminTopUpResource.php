<?php

namespace App\Http\Resources\Admin;

use App\Enums\PaymentStatus;
use App\Services\TopUp\TopUpProviderManager;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AdminTopUpResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $reconciliationReason = $this->resolveReconciliationReason();
        $isSimulated = $this->provider === TopUpProviderManager::DRIVER_MOCK
            || (bool) ($this->response_payload['is_simulated'] ?? false);

        return [
            'id' => $this->id,
            'order_id' => $this->order_id,
            'provider' => $this->provider,
            'provider_reference_id' => $this->provider_reference_id,
            'status' => $this->status,
            'is_simulated' => $isSimulated,
            'environment' => $isSimulated ? 'demo' : null,
            'attempt_count' => (int) $this->attempt_count,
            'submitted_at' => $this->submitted_at?->toIso8601String(),
            'reconciliation_required' => (bool) $this->reconciliation_required,
            'needs_reconciliation' => $reconciliationReason !== null,
            'reconciliation_reason' => $reconciliationReason,
            'order' => $this->whenLoaded('order', function (): ?array {
                if (! $this->order) {
                    return null;
                }

                $payment = $this->order->relationLoaded('payment') ? $this->order->payment : null;
                $paymentStatus = $payment?->status instanceof PaymentStatus
                    ? $payment->status->value
                    : ($payment?->status !== null ? (string) $payment->status : null);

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
                    'latest_payment' => $payment ? [
                        'id' => $payment->id,
                        'status' => $paymentStatus,
                        'payment_method' => $payment->payment_method,
                        'midtrans_order_id' => $payment->midtrans_order_id,
                        'paid_at' => $payment->paid_at?->toIso8601String(),
                    ] : null,
                ];
            }),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }

    private function resolveReconciliationReason(): ?string
    {
        if ($this->reconciliation_required) {
            return 'reconciliation_required';
        }

        if ($this->status === 'reconciling') {
            return 'reconciling';
        }

        return null;
    }
}
