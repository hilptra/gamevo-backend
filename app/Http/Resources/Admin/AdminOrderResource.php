<?php

namespace App\Http\Resources\Admin;

use App\Enums\PaymentStatus;
use App\Models\Payment;
use App\Services\TopUp\TopUpProviderManager;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AdminOrderResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'order_number' => $this->order_number,
            'status' => $this->status,
            'game_account_id' => $this->game_account_id,
            'game_server_id' => $this->game_server_id,
            'product_name_snapshot' => $this->product_name_snapshot,
            'price_snapshot' => (string) $this->price_snapshot,
            'customer' => $this->whenLoaded('user', fn () => $this->user ? [
                'id' => $this->user->id,
                'name' => $this->user->name,
                'email' => $this->user->email,
            ] : null),
            'product' => $this->whenLoaded('product', fn () => $this->product ? [
                'id' => $this->product->id,
                'name' => $this->product->name,
                'game' => $this->product->relationLoaded('game') && $this->product->game ? [
                    'id' => $this->product->game->id,
                    'name' => $this->product->game->name,
                    'slug' => $this->product->game->slug,
                ] : null,
            ] : null),
            'latest_payment' => $this->whenLoaded('payment', fn () => $this->payment ? $this->mapPayment($this->payment) : null),
            'payments' => $this->whenLoaded('payments', fn () => $this->payments->map(fn (Payment $payment): array => $this->mapPayment($payment))->values()),
            'top_up_transaction' => $this->whenLoaded('topUpTransaction', function (): ?array {
                if (! $this->topUpTransaction) {
                    return null;
                }

                $isSimulated = $this->topUpTransaction->provider === TopUpProviderManager::DRIVER_MOCK
                    || (bool) ($this->topUpTransaction->response_payload['is_simulated'] ?? false);

                return [
                    'provider' => $this->topUpTransaction->provider,
                    'provider_reference_id' => $this->topUpTransaction->provider_reference_id,
                    'status' => $this->topUpTransaction->status,
                    'is_simulated' => $isSimulated,
                    'environment' => $isSimulated ? 'demo' : null,
                    'attempt_count' => (int) $this->topUpTransaction->attempt_count,
                    'submitted_at' => $this->topUpTransaction->submitted_at?->toIso8601String(),
                    'reconciliation_required' => (bool) $this->topUpTransaction->reconciliation_required,
                ];
            }),
            'needs_reconciliation' => $this->computeNeedsReconciliation(),
            'expires_at' => $this->expires_at?->toIso8601String(),
            'cancelled_at' => $this->cancelled_at?->toIso8601String(),
            'cancellation_reason' => $this->cancellation_reason,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function mapPayment(Payment $payment): array
    {
        $status = $payment->status instanceof PaymentStatus
            ? $payment->status->value
            : (string) $payment->status;

        return [
            'attempt_number' => (int) $payment->attempt_number,
            'payment_method' => $payment->payment_method,
            'midtrans_order_id' => $payment->midtrans_order_id,
            'midtrans_transaction_id' => $payment->midtrans_transaction_id,
            'amount' => (string) $payment->amount,
            'status' => $status,
            'provider_status' => $payment->provider_status,
            'fraud_status' => $payment->fraud_status,
            'paid_at' => $payment->paid_at?->toIso8601String(),
            'snap_expires_at' => $payment->snap_expires_at?->toIso8601String(),
            'created_at' => $payment->created_at?->toIso8601String(),
        ];
    }

    private function computeNeedsReconciliation(): bool
    {
        if ($this->relationLoaded('topUpTransaction') && $this->topUpTransaction) {
            if ($this->topUpTransaction->reconciliation_required || $this->topUpTransaction->status === 'reconciling') {
                return true;
            }
        }

        $paymentsToCheck = collect();
        if ($this->relationLoaded('payments')) {
            $paymentsToCheck = $this->payments;
        } elseif ($this->relationLoaded('payment') && $this->payment) {
            $paymentsToCheck = collect([$this->payment]);
        }

        foreach ($paymentsToCheck as $payment) {
            if (
                $payment->status === PaymentStatus::CHALLENGED
                || $payment->isSnapRequestUncertain()
                || $payment->hasLateSettlementReconciliationRequired()
                || ($payment->status === PaymentStatus::PAID && ! in_array($this->status, ['paid', 'processing', 'success'], true))
            ) {
                return true;
            }
        }

        return false;
    }
}
