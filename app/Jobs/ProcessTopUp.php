<?php

namespace App\Jobs;

use App\Enums\PaymentStatus;
use App\Exceptions\InvalidTopUpProviderException;
use App\Exceptions\TopUp\TopUpPreSubmissionException;
use App\Exceptions\TopUp\TopUpProviderRejectedException;
use App\Models\Order;
use App\Models\Payment;
use App\Models\TopUpTransaction;
use App\Services\TopUp\TopUpProviderInterface;
use App\Services\TopUp\TopUpProviderManager;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class ProcessTopUp implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 60;

    public int $uniqueFor = 300;

    /**
     * @var array<int, int>
     */
    public array $backoff = [10, 30, 60];

    public function __construct(
        public Order $order
    ) {}

    public function uniqueId(): string
    {
        return (string) $this->order->id;
    }

    public function handle(
        TopUpProviderInterface $provider,
        ?TopUpProviderManager $providerManager = null
    ): void {
        $providerManager ??= app(TopUpProviderManager::class);
        $providerName = $providerManager->resolveProviderName($provider);

        $claim = DB::transaction(function () use ($providerName): ?array {
            /** @var Order|null $lockedOrder */
            $lockedOrder = Order::whereKey($this->order->id)
                ->lockForUpdate()
                ->first();

            if (! $lockedOrder) {
                return null;
            }

            if (! in_array($lockedOrder->status, ['paid', 'processing'], true)) {
                return null;
            }

            $payments = Payment::where('order_id', $lockedOrder->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($payments->contains(fn (Payment $payment): bool => $payment->status === PaymentStatus::REFUNDED)) {
                Log::warning('Skipping top-up submission; payment has been refunded', [
                    'order_id' => $lockedOrder->id,
                    'order_number' => $lockedOrder->order_number,
                ]);

                return null;
            }

            if (! $payments->contains(fn (Payment $payment): bool => $payment->status === PaymentStatus::PAID)) {
                Log::warning('Skipping top-up submission; order does not have a PAID payment', [
                    'order_id' => $lockedOrder->id,
                    'order_number' => $lockedOrder->order_number,
                    'order_status' => $lockedOrder->status,
                ]);

                return null;
            }

            /** @var TopUpTransaction $transaction */
            $transaction = TopUpTransaction::where('order_id', $lockedOrder->id)
                ->lockForUpdate()
                ->first()
                ?? TopUpTransaction::create([
                    'order_id' => $lockedOrder->id,
                    'provider' => $providerName,
                    'idempotency_key' => "TOPUP-{$lockedOrder->order_number}",
                    'status' => 'pending',
                    'attempt_count' => 0,
                    'reconciliation_required' => false,
                ]);

            if ($transaction->status === 'success') {
                if ($lockedOrder->status !== 'success') {
                    $lockedOrder->update(['status' => 'success']);
                }

                return null;
            }

            if (
                $transaction->status !== 'pending'
                || $transaction->reconciliation_required
                || $transaction->submitted_at !== null
            ) {
                Log::warning('Skipping top-up submission; transaction already claimed or requires reconciliation', [
                    'order_id' => $lockedOrder->id,
                    'transaction_id' => $transaction->id,
                    'status' => $transaction->status,
                    'reconciliation_required' => $transaction->reconciliation_required,
                ]);

                return null;
            }

            $idempotencyKey = $transaction->idempotency_key !== null && trim($transaction->idempotency_key) !== ''
                ? $transaction->idempotency_key
                : "TOPUP-{$lockedOrder->order_number}";

            if ($lockedOrder->status === 'paid') {
                $lockedOrder->update(['status' => 'processing']);
            }

            $transaction->update([
                'idempotency_key' => $idempotencyKey,
                'status' => 'in_flight',
                'submitted_at' => now(),
                'reconciliation_required' => true,
                'attempt_count' => $transaction->attempt_count + 1,
                'request_payload' => [
                    'idempotency_key' => $idempotencyKey,
                    'order_number' => $lockedOrder->order_number,
                    'product_id' => $lockedOrder->product_id,
                    'game_account_id' => $lockedOrder->game_account_id,
                    'game_server_id' => $lockedOrder->game_server_id,
                ],
            ]);

            return [
                'order' => $lockedOrder,
                'transaction_id' => $transaction->id,
                'idempotency_key' => $idempotencyKey,
            ];
        });

        if ($claim === null) {
            return;
        }

        /** @var Order $lockedOrder */
        $lockedOrder = $claim['order'];
        $transactionId = $claim['transaction_id'];
        $idempotencyKey = $claim['idempotency_key'];

        try {
            $result = $provider->process($lockedOrder, $idempotencyKey);
        } catch (InvalidTopUpProviderException $e) {
            throw $e;
        } catch (TopUpPreSubmissionException $e) {
            $this->finalizeDefinitiveFailure(
                orderId: $lockedOrder->id,
                transactionId: $transactionId,
                failureType: 'pre_submission',
                exception: $e,
                clearSubmittedAt: true,
            );

            return;
        } catch (TopUpProviderRejectedException $e) {
            $this->finalizeDefinitiveFailure(
                orderId: $lockedOrder->id,
                transactionId: $transactionId,
                failureType: 'provider_rejected',
                exception: $e,
                clearSubmittedAt: false,
            );

            return;
        } catch (Throwable $e) {
            $refundedDuringCall = DB::transaction(function () use ($lockedOrder, $transactionId, $e): bool {
                Order::whereKey($lockedOrder->id)->lockForUpdate()->first();
                $payments = Payment::where('order_id', $lockedOrder->id)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();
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

                return $payments->contains(fn (Payment $payment): bool => $payment->status === PaymentStatus::REFUNDED);
            });

            Log::error('Top-up provider call failed with uncertain outcome; reconciliation required', [
                'order_id' => $lockedOrder->id,
                'transaction_id' => $transactionId,
                'payment_refunded' => $refundedDuringCall,
                'error' => $e->getMessage(),
            ]);

            return;
        }

        $providerStatus = (string) ($result['status'] ?? 'pending');

        DB::transaction(function () use ($lockedOrder, $transactionId, $result, $providerStatus): void {
            $order = Order::whereKey($lockedOrder->id)->lockForUpdate()->first();
            $payments = Payment::where('order_id', $lockedOrder->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
            $transaction = TopUpTransaction::whereKey($transactionId)->lockForUpdate()->first();

            if (! $order || ! $transaction) {
                return;
            }

            $isRefunded = $payments->contains(fn (Payment $payment): bool => $payment->status === PaymentStatus::REFUNDED);

            if ($providerStatus === 'success') {
                $transaction->update([
                    'status' => 'success',
                    'reconciliation_required' => $isRefunded,
                    'provider_reference_id' => $result['provider_reference_id'] ?? $transaction->provider_reference_id,
                    'response_payload' => $result['response_payload'] ?? null,
                ]);
                $order->update(['status' => 'success']);

                if ($isRefunded) {
                    Log::warning('Top-up succeeded on provider after payment transitioned to REFUNDED; manual review required', [
                        'order_id' => $order->id,
                        'order_number' => $order->order_number,
                        'transaction_id' => $transaction->id,
                    ]);
                }

                return;
            }

            if ($providerStatus === 'failed') {
                $transaction->update([
                    'status' => 'failed',
                    'reconciliation_required' => $isRefunded,
                    'provider_reference_id' => $result['provider_reference_id'] ?? $transaction->provider_reference_id,
                    'response_payload' => $result['response_payload'] ?? null,
                ]);
                $order->update(['status' => 'failed']);

                return;
            }

            // Provider returned 'pending' (or unknown): keep reconciliation_required = true
            // and status = 'reconciling' so no blind second submission can occur.
            $transaction->update([
                'status' => 'reconciling',
                'reconciliation_required' => true,
                'provider_reference_id' => $result['provider_reference_id'] ?? $transaction->provider_reference_id,
                'response_payload' => $result['response_payload'] ?? null,
            ]);

            if ($isRefunded) {
                Log::warning('Top-up provider outcome still pending while payment transitioned to REFUNDED; manual review required', [
                    'order_id' => $order->id,
                    'order_number' => $order->order_number,
                    'transaction_id' => $transaction->id,
                ]);
            }
        });
    }

    public function failed(Throwable $exception): void
    {
        Log::critical('ProcessTopUp job failed permanently and moved to failed_jobs', [
            'order_id' => $this->order->id ?? null,
            'order_number' => $this->order->order_number ?? null,
            'exception_class' => $exception::class,
        ]);
    }

    private function finalizeDefinitiveFailure(
        int $orderId,
        int $transactionId,
        string $failureType,
        TopUpPreSubmissionException|TopUpProviderRejectedException $exception,
        bool $clearSubmittedAt,
    ): void {
        $isRefunded = DB::transaction(function () use (
            $orderId,
            $transactionId,
            $failureType,
            $exception,
            $clearSubmittedAt
        ): bool {
            $order = Order::whereKey($orderId)->lockForUpdate()->first();
            $payments = Payment::where('order_id', $orderId)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
            $transaction = TopUpTransaction::whereKey($transactionId)->lockForUpdate()->first();

            $refunded = $payments->contains(fn (Payment $payment): bool => $payment->status === PaymentStatus::REFUNDED);

            if ($transaction) {
                $attributes = [
                    'status' => 'failed',
                    'reconciliation_required' => $refunded,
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

            return $refunded;
        });

        Log::warning('Top-up provider definitive failure recorded', [
            'order_id' => $orderId,
            'transaction_id' => $transactionId,
            'failure_type' => $failureType,
            'provider_code' => $exception->providerCode,
            'payment_refunded' => $isRefunded,
        ]);
    }
}
