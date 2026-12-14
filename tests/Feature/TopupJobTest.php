<?php

use App\Enums\PaymentStatus;
use App\Exceptions\InvalidTopUpProviderException;
use App\Jobs\ProcessTopUp;
use App\Models\Game;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentWebhookLog;
use App\Models\Product;
use App\Models\TopUpTransaction;
use App\Models\User;
use App\Services\PaymentWebhookService;
use App\Services\TopUp\ProvidesTopUpIdentity;
use App\Services\TopUp\TopUpProviderInterface;
use Illuminate\Support\Facades\Log;

function createOrderWithStatus(string $status, ?PaymentStatus $paymentStatus = PaymentStatus::PAID): Order
{
    $user = User::factory()->create();
    $game = Game::factory()->create(['requires_server_id' => false]);
    $product = Product::factory()->create(['game_id' => $game->id]);

    $order = Order::create([
        'order_number' => 'ORD-JOB-'.uniqid(),
        'user_id' => $user->id,
        'product_id' => $product->id,
        'game_account_id' => '123',
        'product_name_snapshot' => $product->name,
        'price_snapshot' => 20000,
        'status' => $status,
    ]);

    if ($paymentStatus !== null) {
        Payment::create([
            'order_id' => $order->id,
            'attempt_number' => 1,
            'midtrans_order_id' => $order->order_number,
            'amount' => $order->price_snapshot,
            'status' => $paymentStatus,
            'provider_status' => $paymentStatus === PaymentStatus::PAID ? 'settlement' : $paymentStatus->value,
            'paid_at' => $paymentStatus === PaymentStatus::PAID ? now()->subMinute() : null,
        ]);
    }

    return $order;
}

it('job menyimpan hasil top up dan update status order saat sukses', function () {
    $this->mock(TopUpProviderInterface::class, function ($mock) {
        $mock->shouldReceive('process')->once()->andReturn([
            'status' => 'success',
            'provider_reference_id' => 'MOCK-TEST',
            'response_payload' => ['message' => 'ok'],
        ]);
    });

    $order = createOrderWithStatus('paid');

    (new ProcessTopUp($order))->handle(app(TopUpProviderInterface::class));

    expect($order->fresh()->status)->toBe('success');

    $this->assertDatabaseHas('top_up_transactions', [
        'order_id' => $order->id,
        'status' => 'success',
        'provider_reference_id' => 'MOCK-TEST',
        'attempt_count' => 1,
        'reconciliation_required' => false,
    ]);
});

it('order dengan status pending tidak diproses oleh job top up', function () {
    $this->mock(TopUpProviderInterface::class, function ($mock) {
        $mock->shouldNotReceive('process');
    });

    $order = createOrderWithStatus('pending');

    (new ProcessTopUp($order))->handle(app(TopUpProviderInterface::class));

    expect($order->fresh()->status)->toBe('pending');
    expect(TopUpTransaction::where('order_id', $order->id)->exists())->toBeFalse();
});

it('order yang sudah success tidak dapat diproses kembali', function () {
    $this->mock(TopUpProviderInterface::class, function ($mock) {
        $mock->shouldNotReceive('process');
    });

    $order = createOrderWithStatus('success');

    (new ProcessTopUp($order))->handle(app(TopUpProviderInterface::class));

    expect($order->fresh()->status)->toBe('success');
});

it('dua job bersamaan hanya menghasilkan satu provider submission', function () {
    $order = createOrderWithStatus('paid');

    $this->mock(TopUpProviderInterface::class, function ($mock) use ($order) {
        $mock->shouldReceive('process')
            ->once()
            ->andReturnUsing(function () use ($order) {
                // Simulate a concurrent second worker entering handle() while Job 1 is in flight
                (new ProcessTopUp($order))->handle(app(TopUpProviderInterface::class));

                return [
                    'status' => 'success',
                    'provider_reference_id' => 'MOCK-CONCURRENT',
                    'response_payload' => ['message' => 'ok'],
                ];
            });
    });

    (new ProcessTopUp($order))->handle(app(TopUpProviderInterface::class));

    expect($order->fresh()->status)->toBe('success');
    expect(TopUpTransaction::where('order_id', $order->id)->count())->toBe(1);
    expect(TopUpTransaction::where('order_id', $order->id)->first()->attempt_count)->toBe(1);
});

it('job kedua tidak melakukan submission ketika transaksi sedang in_flight atau pasca worker crash', function () {
    $this->mock(TopUpProviderInterface::class, function ($mock) {
        $mock->shouldNotReceive('process');
    });

    $order = createOrderWithStatus('processing');
    TopUpTransaction::create([
        'order_id' => $order->id,
        'provider' => 'mock',
        'idempotency_key' => "TOPUP-{$order->order_number}",
        'status' => 'in_flight',
        'attempt_count' => 1,
        'submitted_at' => now()->subSeconds(15),
        'reconciliation_required' => true,
    ]);

    (new ProcessTopUp($order))->handle(app(TopUpProviderInterface::class));

    expect($order->fresh()->status)->toBe('processing');
    expect(TopUpTransaction::where('order_id', $order->id)->first()->attempt_count)->toBe(1);
});

it('provider success dan provider failed tidak dapat diproses ulang oleh job duplikat', function () {
    $this->mock(TopUpProviderInterface::class, function ($mock) {
        $mock->shouldReceive('process')->twice()->andReturn(
            [
                'status' => 'success',
                'provider_reference_id' => 'MOCK-SUC',
                'response_payload' => ['message' => 'ok'],
            ],
            [
                'status' => 'failed',
                'provider_reference_id' => 'MOCK-FAIL',
                'response_payload' => ['message' => 'gagal'],
            ]
        );
    });

    $successOrder = createOrderWithStatus('paid');
    (new ProcessTopUp($successOrder))->handle(app(TopUpProviderInterface::class));
    (new ProcessTopUp($successOrder))->handle(app(TopUpProviderInterface::class));
    expect($successOrder->fresh()->status)->toBe('success');

    $failedOrder = createOrderWithStatus('paid');
    (new ProcessTopUp($failedOrder))->handle(app(TopUpProviderInterface::class));
    (new ProcessTopUp($failedOrder))->handle(app(TopUpProviderInterface::class));
    expect($failedOrder->fresh()->status)->toBe('failed');
    expect(TopUpTransaction::where('order_id', $failedOrder->id)->first()->attempt_count)->toBe(1);
});

it('respons pending dari provider masuk ke alur rekonsiliasi aman tanpa submission kedua', function () {
    $this->mock(TopUpProviderInterface::class, function ($mock) {
        $mock->shouldReceive('process')->once()->andReturn([
            'status' => 'pending',
            'provider_reference_id' => 'MOCK-PEND-1',
            'response_payload' => ['message' => 'processing'],
        ]);
    });

    $order = createOrderWithStatus('paid');

    (new ProcessTopUp($order))->handle(app(TopUpProviderInterface::class));
    // Second run must NOT submit a second top-up request to provider
    (new ProcessTopUp($order))->handle(app(TopUpProviderInterface::class));

    $transaction = TopUpTransaction::where('order_id', $order->id)->first();
    expect($order->fresh()->status)->toBe('processing');
    expect($transaction->status)->toBe('reconciling');
    expect($transaction->reconciliation_required)->toBeTrue();
    expect($transaction->attempt_count)->toBe(1);
});

it('timeout atau exception provider menandai rekonsiliasi tanpa submit ulang secara membabi buta', function () {
    $this->mock(TopUpProviderInterface::class, function ($mock) {
        $mock->shouldReceive('process')
            ->once()
            ->andThrow(new RuntimeException('cURL timeout'));
    });

    $order = createOrderWithStatus('paid');

    (new ProcessTopUp($order))->handle(app(TopUpProviderInterface::class));
    (new ProcessTopUp($order))->handle(app(TopUpProviderInterface::class));

    $transaction = TopUpTransaction::where('order_id', $order->id)->first();
    expect($order->fresh()->status)->toBe('processing');
    expect($transaction->status)->toBe('reconciling');
    expect($transaction->reconciliation_required)->toBeTrue();
    expect($transaction->attempt_count)->toBe(1);
});

it('kegagalan update database setelah provider menerima submission tidak menyebabkan submission kedua', function () {
    $order = createOrderWithStatus('paid');

    $this->mock(TopUpProviderInterface::class, function ($mock) {
        $mock->shouldReceive('process')
            ->once()
            ->andReturn([
                'status' => 'success',
                'provider_reference_id' => 'MOCK-DB-FAIL',
                'response_payload' => ['message' => 'ok'],
            ]);
    });

    // Force post-provider DB update to fail once after claim has already committed
    $failedOnce = false;
    TopUpTransaction::updating(function (TopUpTransaction $tx) use (&$failedOnce) {
        if (! $failedOnce && $tx->status === 'success') {
            $failedOnce = true;
            throw new RuntimeException('Simulated DB write failure after provider submission');
        }
    });

    try {
        (new ProcessTopUp($order))->handle(app(TopUpProviderInterface::class));
    } catch (RuntimeException) {
        // Expected simulated DB failure
    } finally {
        TopUpTransaction::flushEventListeners();
    }

    // Retry must NOT re-submit to provider because claim marker (in_flight + reconciliation_required) was committed
    (new ProcessTopUp($order))->handle(app(TopUpProviderInterface::class));

    $transaction = TopUpTransaction::where('order_id', $order->id)->first();
    expect($transaction->status)->toBe('in_flight');
    expect($transaction->reconciliation_required)->toBeTrue();
    expect($transaction->attempt_count)->toBe(1);
});

it('identitas provider pada top_up_transactions mengikuti konfigurasi dan implementasi provider tanpa hardcoded mock', function () {
    $originalDriver = config('services.topup.provider');

    try {
        config()->set('services.topup.provider', 'digiflazz');

        $this->mock(TopUpProviderInterface::class, function ($mock) {
            $mock->shouldReceive('process')
                ->once()
                ->andReturn([
                    'status' => 'success',
                    'provider_reference_id' => 'DGF-001',
                    'response_payload' => ['message' => 'ok'],
                ]);
        });

        $configuredOrder = createOrderWithStatus('paid');
        (new ProcessTopUp($configuredOrder))->handle(app(TopUpProviderInterface::class));

        $this->assertDatabaseHas('top_up_transactions', [
            'order_id' => $configuredOrder->id,
            'provider' => 'digiflazz',
            'status' => 'success',
        ]);

        $customProvider = new class implements ProvidesTopUpIdentity, TopUpProviderInterface
        {
            public function providerName(): string
            {
                return 'vip_reseller';
            }

            public function process(Order $order, ?string $idempotencyKey = null): array
            {
                return [
                    'status' => 'success',
                    'provider_reference_id' => 'VIP-001',
                    'response_payload' => ['idempotency_key' => $idempotencyKey],
                ];
            }
        };

        $identityOrder = createOrderWithStatus('paid');
        (new ProcessTopUp($identityOrder))->handle($customProvider);

        $this->assertDatabaseHas('top_up_transactions', [
            'order_id' => $identityOrder->id,
            'provider' => 'vip_reseller',
            'status' => 'success',
        ]);
    } finally {
        config()->set('services.topup.provider', $originalDriver);
    }
});

it('meneruskan idempotency key yang stabil ke provider untuk order yang sama', function () {
    $order = createOrderWithStatus('paid');
    $expectedKey = "TOPUP-{$order->order_number}";
    $capturedKeys = [];

    $this->mock(TopUpProviderInterface::class, function ($mock) use (&$capturedKeys) {
        $mock->shouldReceive('process')
            ->once()
            ->withArgs(function (Order $passedOrder, ?string $idempotencyKey) use (&$capturedKeys) {
                $capturedKeys[] = $idempotencyKey;

                return $passedOrder->id > 0 && is_string($idempotencyKey) && $idempotencyKey !== '';
            })
            ->andReturn([
                'status' => 'success',
                'provider_reference_id' => 'MOCK-IDEM-1',
                'response_payload' => ['message' => 'ok'],
            ]);
    });

    (new ProcessTopUp($order))->handle(app(TopUpProviderInterface::class));
    // Duplicate execution must not invoke provider again or alter the persisted key
    (new ProcessTopUp($order))->handle(app(TopUpProviderInterface::class));

    expect($capturedKeys)->toBe([$expectedKey]);

    $this->assertDatabaseHas('top_up_transactions', [
        'order_id' => $order->id,
        'idempotency_key' => $expectedKey,
        'attempt_count' => 1,
    ]);

    // Pre-existing pending transaction for another order must reuse its stored key
    $pendingRetryOrder = createOrderWithStatus('paid');
    TopUpTransaction::create([
        'order_id' => $pendingRetryOrder->id,
        'provider' => 'mock',
        'idempotency_key' => 'TOPUP-STABLE-EXISTING-KEY',
        'status' => 'pending',
        'attempt_count' => 0,
        'reconciliation_required' => false,
    ]);

    $reusedKeys = [];
    $this->mock(TopUpProviderInterface::class, function ($mock) use (&$reusedKeys) {
        $mock->shouldReceive('process')
            ->once()
            ->withArgs(function (Order $passedOrder, ?string $idempotencyKey) use (&$reusedKeys) {
                $reusedKeys[] = $idempotencyKey;

                return $idempotencyKey === 'TOPUP-STABLE-EXISTING-KEY';
            })
            ->andReturn([
                'status' => 'success',
                'provider_reference_id' => 'MOCK-IDEM-2',
                'response_payload' => ['message' => 'ok'],
            ]);
    });

    (new ProcessTopUp($pendingRetryOrder))->handle(app(TopUpProviderInterface::class));
    expect($reusedKeys)->toBe(['TOPUP-STABLE-EXISTING-KEY']);
});

it('ProcessTopUp menolak order tanpa payment PAID maupun dengan payment berstatus non-PAID atau REFUNDED', function (?PaymentStatus $paymentStatus) {
    $this->mock(TopUpProviderInterface::class, function ($mock) {
        $mock->shouldNotReceive('process');
    });

    $order = createOrderWithStatus('paid', $paymentStatus);

    (new ProcessTopUp($order))->handle(app(TopUpProviderInterface::class));

    expect($order->fresh()->status)->toBe('paid')
        ->and(TopUpTransaction::where('order_id', $order->id)->exists())->toBeFalse();
})->with([
    'missing payment' => [null],
    'refunded payment' => [PaymentStatus::REFUNDED],
    'pending payment' => [PaymentStatus::PENDING],
    'challenged payment' => [PaymentStatus::CHALLENGED],
    'failed payment' => [PaymentStatus::FAILED],
    'expired payment' => [PaymentStatus::EXPIRED],
    'cancelled payment' => [PaymentStatus::CANCELLED],
]);

it('refund yang masuk saat ProcessTopUp sedang berjalan menjaga konsistensi dan memblokir retry kedua', function () {
    $order = createOrderWithStatus('paid', PaymentStatus::PAID);

    $this->mock(TopUpProviderInterface::class, function ($mock) use ($order) {
        $mock->shouldReceive('process')
            ->once()
            ->andReturnUsing(function () use ($order): array {
                $payload = [
                    'order_id' => $order->order_number,
                    'status_code' => '200',
                    'gross_amount' => '20000.00',
                    'currency' => 'IDR',
                    'transaction_status' => 'refund',
                    'transaction_id' => 'midtrans-refund-race-1',
                    'payment_type' => 'qris',
                ];
                $log = PaymentWebhookLog::create([
                    'source' => 'midtrans',
                    'payload' => $payload,
                    'signature_valid' => true,
                    'processed' => false,
                ]);

                $outcome = app(PaymentWebhookService::class)->process($payload, $log);
                expect($outcome)->toBe('refund_requires_review');

                return [
                    'status' => 'pending',
                    'provider_reference_id' => 'MOCK-INFLIGHT-REF',
                    'response_payload' => ['message' => 'processing'],
                ];
            });
    });

    (new ProcessTopUp($order))->handle(app(TopUpProviderInterface::class));

    // Subsequent duplicate job must NOT re-submit to provider
    (new ProcessTopUp($order->fresh()))->handle(app(TopUpProviderInterface::class));

    $payment = Payment::where('order_id', $order->id)->first();
    $transaction = TopUpTransaction::where('order_id', $order->id)->first();

    expect($payment->status)->toBe(PaymentStatus::REFUNDED)
        ->and($order->fresh()->status)->toBe('processing')
        ->and($transaction->status)->toBe('reconciling')
        ->and($transaction->reconciliation_required)->toBeTrue()
        ->and($transaction->attempt_count)->toBe(1);
});

it('refund yang masuk saat ProcessTopUp sedang berjalan tetap menjaga reconciliation_required true ketika provider mengembalikan success', function () {
    $order = createOrderWithStatus('paid', PaymentStatus::PAID);
    $webhookInvoked = false;

    $this->mock(TopUpProviderInterface::class, function ($mock) use ($order, &$webhookInvoked) {
        $mock->shouldReceive('process')
            ->once()
            ->andReturnUsing(function () use ($order, &$webhookInvoked): array {
                $payload = [
                    'order_id' => $order->order_number,
                    'status_code' => '200',
                    'gross_amount' => '20000.00',
                    'currency' => 'IDR',
                    'transaction_status' => 'refund',
                    'transaction_id' => 'midtrans-refund-race-suc-1',
                    'payment_type' => 'qris',
                ];
                $log = PaymentWebhookLog::create([
                    'source' => 'midtrans',
                    'payload' => $payload,
                    'signature_valid' => true,
                    'processed' => false,
                ]);

                $outcome = app(PaymentWebhookService::class)->process($payload, $log);
                expect($outcome)->toBe('refund_requires_review');
                $webhookInvoked = true;

                return [
                    'status' => 'success',
                    'provider_reference_id' => 'MOCK-REFUND-RACE-SUC',
                    'response_payload' => ['message' => 'Top up berhasil diproses.'],
                ];
            });
    });

    (new ProcessTopUp($order))->handle(app(TopUpProviderInterface::class));

    // Subsequent duplicate job must NOT invoke provider again
    (new ProcessTopUp($order->fresh()))->handle(app(TopUpProviderInterface::class));

    $payment = Payment::where('order_id', $order->id)->first();
    $transaction = TopUpTransaction::where('order_id', $order->id)->first();

    expect($webhookInvoked)->toBeTrue()
        ->and($payment->status)->toBe(PaymentStatus::REFUNDED)
        ->and($transaction->status)->toBe('success')
        ->and($order->fresh()->status)->toBe('success')
        ->and($transaction->reconciliation_required)->toBeTrue()
        ->and($transaction->provider_reference_id)->toBe('MOCK-REFUND-RACE-SUC')
        ->and($transaction->attempt_count)->toBe(1);
});

it('resolusi TopUpProviderInterface gagal secara eksplisit di production jika memakai driver mock', function () {
    $originalEnv = app('env');
    $originalConfigEnv = config('app.env');
    $originalDriver = config('services.topup.provider');

    try {
        app()->instance('env', 'production');
        config()->set('app.env', 'production');
        config()->set('services.topup.provider', 'mock');

        expect(fn () => app(TopUpProviderInterface::class))
            ->toThrow(InvalidTopUpProviderException::class);
    } finally {
        app()->instance('env', $originalEnv);
        config()->set('app.env', $originalConfigEnv);
        config()->set('services.topup.provider', $originalDriver);
    }
});

it('ProcessTopUp menetapkan timeout 60 di bawah retry_after database queue dan failed() hanya mencatat log kritis aman', function () {
    Log::spy();

    $order = createOrderWithStatus('processing', PaymentStatus::PAID);
    $submittedAt = now()->subSeconds(5);

    $transaction = TopUpTransaction::create([
        'order_id' => $order->id,
        'provider' => 'mock',
        'idempotency_key' => "TOPUP-{$order->order_number}",
        'status' => 'in_flight',
        'attempt_count' => 1,
        'submitted_at' => $submittedAt,
        'reconciliation_required' => true,
    ]);

    $job = new ProcessTopUp($order);
    $retryAfter = (int) config('queue.connections.database.retry_after');

    expect($job->timeout)->toBe(60)
        ->and($job->timeout)->toBeLessThan($retryAfter);

    $sensitiveException = new InvalidTopUpProviderException('secret-credential-should-not-be-logged');
    $job->failed($sensitiveException);

    Log::shouldHaveReceived('critical')
        ->once()
        ->withArgs(function (string $message, array $context) use ($order): bool {
            return $message === 'ProcessTopUp job failed permanently and moved to failed_jobs'
                && ($context['order_id'] ?? null) === $order->id
                && ($context['order_number'] ?? null) === $order->order_number
                && ($context['exception_class'] ?? null) === InvalidTopUpProviderException::class
                && ! str_contains((string) json_encode($context), 'secret-credential-should-not-be-logged');
        });

    $freshTransaction = $transaction->fresh();
    expect($freshTransaction->status)->toBe('in_flight')
        ->and($freshTransaction->reconciliation_required)->toBeTrue()
        ->and($freshTransaction->submitted_at->toDateTimeString())->toBe($submittedAt->toDateTimeString())
        ->and($order->fresh()->status)->toBe('processing');
});
