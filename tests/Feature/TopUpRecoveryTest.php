<?php

use App\Enums\PaymentStatus;
use App\Jobs\ProcessTopUp;
use App\Models\Game;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentWebhookLog;
use App\Models\Product;
use App\Models\TopUpTransaction;
use App\Models\User;
use App\Services\PaymentWebhookService;
use App\Services\TopUp\MockTopUpProvider;
use App\Services\TopUp\TopUpProviderInterface;
use App\Services\TopUp\TopUpRecoveryService;
use Illuminate\Support\Facades\Log;

function createTopUpRecoveryFixture(
    string $orderNumber = 'ORD-RECOVER-001',
    string $orderStatus = 'paid',
    ?PaymentStatus $paymentStatus = PaymentStatus::PAID
): array {
    $user = User::factory()->create();
    $game = Game::factory()->create(['requires_server_id' => false]);
    $product = Product::factory()->create(['game_id' => $game->id, 'price' => 38000]);

    $order = Order::create([
        'order_number' => $orderNumber,
        'user_id' => $user->id,
        'product_id' => $product->id,
        'game_account_id' => '123456789',
        'product_name_snapshot' => $product->name,
        'price_snapshot' => 38000,
        'status' => $orderStatus,
    ]);

    $payment = null;
    if ($paymentStatus !== null) {
        $payment = Payment::create([
            'order_id' => $order->id,
            'attempt_number' => 1,
            'midtrans_order_id' => $orderNumber,
            'amount' => 38000,
            'status' => $paymentStatus,
            'provider_status' => $paymentStatus === PaymentStatus::PAID ? 'settlement' : $paymentStatus->value,
            'paid_at' => $paymentStatus === PaymentStatus::PAID ? now()->subMinutes(5) : null,
        ]);
    }

    return [$order, $payment];
}

it('memulihkan order paid tanpa transaksi top-up menggunakan MockTopUpProvider yang tersedia', function () {
    config([
        'services.topup.provider' => 'mock',
        'services.topup.mock_mode' => MockTopUpProvider::MODE_ALWAYS_SUCCESS,
    ]);

    [$order, $payment] = createTopUpRecoveryFixture('ORD-RECOVER-SAFE-1', 'paid', PaymentStatus::PAID);

    $this->artisan('topups:recover', ['--order' => $order->order_number])
        ->expectsOutputToContain('recovered')
        ->assertSuccessful();

    $transaction = TopUpTransaction::where('order_id', $order->id)->first();

    expect($order->fresh()->status)->toBe('success')
        ->and($payment->fresh()->status)->toBe(PaymentStatus::PAID)
        ->and($transaction)->not->toBeNull()
        ->and($transaction->provider)->toBe('mock')
        ->and($transaction->status)->toBe('success')
        ->and($transaction->idempotency_key)->toBe("TOPUP-{$order->order_number}")
        ->and($transaction->attempt_count)->toBe(1)
        ->and($transaction->reconciliation_required)->toBeFalse()
        ->and($transaction->submitted_at)->not->toBeNull();
});

it('memulihkan transaksi top-up berstatus pending yang belum pernah dikirim ke provider', function () {
    [$order] = createTopUpRecoveryFixture('ORD-RECOVER-PENDING-TX', 'paid', PaymentStatus::PAID);

    TopUpTransaction::create([
        'order_id' => $order->id,
        'provider' => 'mock',
        'idempotency_key' => 'TOPUP-STABLE-PENDING',
        'status' => 'pending',
        'attempt_count' => 0,
        'submitted_at' => null,
        'reconciliation_required' => false,
    ]);

    $this->mock(TopUpProviderInterface::class, function ($mock) {
        $mock->shouldReceive('process')
            ->once()
            ->withArgs(fn (Order $passedOrder, ?string $idempotencyKey): bool => $idempotencyKey === 'TOPUP-STABLE-PENDING')
            ->andReturn([
                'status' => 'success',
                'provider_reference_id' => 'MOCK-RECOVER-PEND',
                'response_payload' => ['message' => 'Top up berhasil diproses.'],
            ]);
    });

    $this->artisan('topups:recover', ['--order' => $order->order_number])
        ->assertSuccessful();

    $transaction = TopUpTransaction::where('order_id', $order->id)->first();

    expect($order->fresh()->status)->toBe('success')
        ->and($transaction->status)->toBe('success')
        ->and($transaction->idempotency_key)->toBe('TOPUP-STABLE-PENDING')
        ->and($transaction->attempt_count)->toBe(1)
        ->and($transaction->reconciliation_required)->toBeFalse();
});

it('menolak pemulihan apabila payment belum berstatus PAID', function (string $orderStatus, ?PaymentStatus $paymentStatus) {
    $this->mock(TopUpProviderInterface::class, function ($mock) {
        $mock->shouldNotReceive('process');
    });

    [$order] = createTopUpRecoveryFixture(
        'ORD-NOT-PAID-'.($paymentStatus?->value ?? 'none'),
        $orderStatus,
        $paymentStatus
    );

    $this->artisan('topups:recover', ['--order' => $order->order_number])
        ->expectsOutputToContain('payment_not_paid')
        ->assertFailed();

    expect($order->fresh()->status)->toBe($orderStatus)
        ->and(TopUpTransaction::where('order_id', $order->id)->exists())->toBeFalse();
})->with([
    'missing payment' => ['pending', null],
    'pending payment' => ['pending', PaymentStatus::PENDING],
    'challenged payment' => ['pending', PaymentStatus::CHALLENGED],
    'failed payment' => ['failed', PaymentStatus::FAILED],
    'cancelled payment' => ['failed', PaymentStatus::CANCELLED],
    'expired payment' => ['expired', PaymentStatus::EXPIRED],
    'refunded payment' => ['failed', PaymentStatus::REFUNDED],
]);

it('menolak pemulihan apabila order atau transaksi top-up sudah berstatus success', function () {
    $this->mock(TopUpProviderInterface::class, function ($mock) {
        $mock->shouldNotReceive('process');
    });

    [$completedOrder] = createTopUpRecoveryFixture('ORD-ALREADY-OK', 'success', PaymentStatus::PAID);
    TopUpTransaction::create([
        'order_id' => $completedOrder->id,
        'provider' => 'mock',
        'provider_reference_id' => 'MOCK-OK-1',
        'idempotency_key' => "TOPUP-{$completedOrder->order_number}",
        'status' => 'success',
        'attempt_count' => 1,
        'submitted_at' => now()->subMinutes(2),
        'reconciliation_required' => false,
    ]);

    $this->artisan('topups:recover', ['--order' => $completedOrder->order_number])
        ->expectsOutputToContain('already_succeeded')
        ->assertFailed();

    [$syncedOrder] = createTopUpRecoveryFixture('ORD-TX-OK', 'processing', PaymentStatus::PAID);
    TopUpTransaction::create([
        'order_id' => $syncedOrder->id,
        'provider' => 'mock',
        'provider_reference_id' => 'MOCK-OK-2',
        'idempotency_key' => "TOPUP-{$syncedOrder->order_number}",
        'status' => 'success',
        'attempt_count' => 1,
        'submitted_at' => now()->subMinutes(2),
        'reconciliation_required' => false,
    ]);

    $this->artisan('topups:recover', ['--order' => $syncedOrder->order_number])
        ->expectsOutputToContain('already_succeeded')
        ->assertFailed();

    expect($completedOrder->fresh()->status)->toBe('success')
        ->and(TopUpTransaction::where('order_id', $completedOrder->id)->first()->attempt_count)->toBe(1)
        ->and(TopUpTransaction::where('order_id', $syncedOrder->id)->first()->attempt_count)->toBe(1);
});

it('memproses retry pada kegagalan definitif yang aman dengan idempotency key sama dan menjaga riwayat kegagalan', function () {
    [$order] = createTopUpRecoveryFixture('ORD-DEF-FAIL-1', 'failed', PaymentStatus::PAID);
    $expectedKey = "TOPUP-{$order->order_number}";

    TopUpTransaction::create([
        'order_id' => $order->id,
        'provider' => 'mock',
        'provider_reference_id' => 'MOCK-FAIL-PREV',
        'idempotency_key' => $expectedKey,
        'status' => 'failed',
        'response_payload' => [
            'provider' => 'mock',
            'mode' => 'always_failed',
            'message' => 'Top up gagal, saldo provider tidak mencukupi.',
        ],
        'attempt_count' => 1,
        'submitted_at' => now()->subMinutes(10),
        'reconciliation_required' => false,
    ]);

    $this->mock(TopUpProviderInterface::class, function ($mock) use ($expectedKey) {
        $mock->shouldReceive('process')
            ->once()
            ->withArgs(fn (Order $passedOrder, ?string $idempotencyKey): bool => $idempotencyKey === $expectedKey)
            ->andReturn([
                'status' => 'success',
                'provider_reference_id' => 'MOCK-RECOVER-2',
                'response_payload' => [
                    'provider' => 'mock',
                    'message' => 'Top up berhasil diproses.',
                ],
            ]);
    });

    $this->artisan('topups:recover', ['--order' => $order->order_number])
        ->expectsOutputToContain('recovered')
        ->assertSuccessful();

    $transaction = TopUpTransaction::where('order_id', $order->id)->first();

    expect($order->fresh()->status)->toBe('success')
        ->and($transaction->status)->toBe('success')
        ->and($transaction->idempotency_key)->toBe($expectedKey)
        ->and($transaction->provider_reference_id)->toBe('MOCK-RECOVER-2')
        ->and($transaction->attempt_count)->toBe(2)
        ->and($transaction->reconciliation_required)->toBeFalse()
        ->and($transaction->request_payload['failure_history'])->toHaveCount(1)
        ->and($transaction->request_payload['failure_history'][0]['provider_reference_id'])->toBe('MOCK-FAIL-PREV')
        ->and($transaction->request_payload['failure_history'][0]['response_payload']['message'])->toBe('Top up gagal, saldo provider tidak mencukupi.');
});

it('tetap menangani kegagalan definitif berulang tanpa menghapus riwayat dan menolak order failed tanpa bukti transaksi', function () {
    config([
        'services.topup.provider' => 'mock',
        'services.topup.mock_mode' => MockTopUpProvider::MODE_ALWAYS_FAILED,
    ]);

    [$order] = createTopUpRecoveryFixture('ORD-DEF-FAIL-AGAIN', 'failed', PaymentStatus::PAID);

    TopUpTransaction::create([
        'order_id' => $order->id,
        'provider' => 'mock',
        'provider_reference_id' => 'MOCK-FAIL-1',
        'idempotency_key' => "TOPUP-{$order->order_number}",
        'status' => 'failed',
        'response_payload' => [
            'message' => 'Top up gagal, saldo provider tidak mencukupi.',
        ],
        'attempt_count' => 1,
        'submitted_at' => now()->subMinutes(5),
        'reconciliation_required' => false,
    ]);

    $this->artisan('topups:recover', ['--order' => $order->order_number])
        ->expectsOutputToContain('provider_failed')
        ->assertFailed();

    $transaction = TopUpTransaction::where('order_id', $order->id)->first();

    expect($order->fresh()->status)->toBe('failed')
        ->and($transaction->status)->toBe('failed')
        ->and($transaction->attempt_count)->toBe(2)
        ->and($transaction->reconciliation_required)->toBeFalse()
        ->and($transaction->request_payload['failure_history'])->toHaveCount(1);

    [$orphanFailedOrder] = createTopUpRecoveryFixture('ORD-ORPHAN-FAIL', 'failed', PaymentStatus::PAID);

    $this->artisan('topups:recover', ['--order' => $orphanFailedOrder->order_number])
        ->expectsOutputToContain('order_status_not_recoverable')
        ->assertFailed();
});

it('menolak kondisi ambiguous submission dan order expired', function () {
    $this->mock(TopUpProviderInterface::class, function ($mock) {
        $mock->shouldNotReceive('process');
    });

    [$inFlightOrder] = createTopUpRecoveryFixture('ORD-AMB-INFLIGHT', 'processing', PaymentStatus::PAID);
    TopUpTransaction::create([
        'order_id' => $inFlightOrder->id,
        'provider' => 'mock',
        'idempotency_key' => "TOPUP-{$inFlightOrder->order_number}",
        'status' => 'in_flight',
        'attempt_count' => 1,
        'submitted_at' => now()->subSeconds(30),
        'reconciliation_required' => false,
    ]);

    $this->artisan('topups:recover', ['--order' => $inFlightOrder->order_number])
        ->expectsOutputToContain('ambiguous_submission')
        ->assertFailed();

    [$reconcilingOrder] = createTopUpRecoveryFixture('ORD-AMB-RECONCILING', 'processing', PaymentStatus::PAID);
    TopUpTransaction::create([
        'order_id' => $reconcilingOrder->id,
        'provider' => 'mock',
        'idempotency_key' => "TOPUP-{$reconcilingOrder->order_number}",
        'status' => 'reconciling',
        'attempt_count' => 1,
        'submitted_at' => now()->subMinutes(2),
        'reconciliation_required' => false,
    ]);

    $this->artisan('topups:recover', ['--order' => $reconcilingOrder->order_number])
        ->expectsOutputToContain('ambiguous_submission')
        ->assertFailed();

    [$submittedPendingOrder] = createTopUpRecoveryFixture('ORD-AMB-PEND-SUB', 'processing', PaymentStatus::PAID);
    TopUpTransaction::create([
        'order_id' => $submittedPendingOrder->id,
        'provider' => 'mock',
        'idempotency_key' => "TOPUP-{$submittedPendingOrder->order_number}",
        'status' => 'pending',
        'attempt_count' => 1,
        'submitted_at' => now()->subMinutes(2),
        'reconciliation_required' => false,
    ]);

    $this->artisan('topups:recover', ['--order' => $submittedPendingOrder->order_number])
        ->expectsOutputToContain('ambiguous_submission')
        ->assertFailed();

    [$unconfirmedFailedOrder] = createTopUpRecoveryFixture('ORD-AMB-FAIL-EMPTY', 'failed', PaymentStatus::PAID);
    TopUpTransaction::create([
        'order_id' => $unconfirmedFailedOrder->id,
        'provider' => 'mock',
        'provider_reference_id' => null,
        'idempotency_key' => "TOPUP-{$unconfirmedFailedOrder->order_number}",
        'status' => 'failed',
        'response_payload' => null,
        'attempt_count' => 1,
        'submitted_at' => now()->subMinutes(2),
        'reconciliation_required' => false,
    ]);

    $this->artisan('topups:recover', ['--order' => $unconfirmedFailedOrder->order_number])
        ->expectsOutputToContain('ambiguous_submission')
        ->assertFailed();

    [$expiredLatePaidOrder] = createTopUpRecoveryFixture('ORD-EXP-PAID', 'expired', PaymentStatus::PAID);

    $this->artisan('topups:recover', ['--order' => $expiredLatePaidOrder->order_number])
        ->expectsOutputToContain('order_status_not_recoverable')
        ->assertFailed();
});

it('tidak pernah mengabaikan penanda reconciliation_required baik pada kolom maupun payload', function () {
    $this->mock(TopUpProviderInterface::class, function ($mock) {
        $mock->shouldNotReceive('process');
    });

    [$flaggedFailedOrder] = createTopUpRecoveryFixture('ORD-RECON-FLAG-FAIL', 'failed', PaymentStatus::PAID);
    TopUpTransaction::create([
        'order_id' => $flaggedFailedOrder->id,
        'provider' => 'mock',
        'provider_reference_id' => 'MOCK-REF-1',
        'idempotency_key' => "TOPUP-{$flaggedFailedOrder->order_number}",
        'status' => 'failed',
        'response_payload' => ['message' => 'failed'],
        'attempt_count' => 1,
        'submitted_at' => now()->subMinutes(3),
        'reconciliation_required' => true,
    ]);

    $this->artisan('topups:recover', ['--order' => $flaggedFailedOrder->order_number])
        ->expectsOutputToContain('reconciliation_required')
        ->assertFailed();

    [$payloadFlagOrder] = createTopUpRecoveryFixture('ORD-RECON-PAYLOAD', 'failed', PaymentStatus::PAID);
    TopUpTransaction::create([
        'order_id' => $payloadFlagOrder->id,
        'provider' => 'mock',
        'provider_reference_id' => 'MOCK-REF-2',
        'idempotency_key' => "TOPUP-{$payloadFlagOrder->order_number}",
        'status' => 'failed',
        'response_payload' => [
            'reconciliation_required' => true,
            'error' => 'Upstream gateway timeout',
        ],
        'attempt_count' => 1,
        'submitted_at' => now()->subMinutes(3),
        'reconciliation_required' => false,
    ]);

    $this->artisan('topups:recover', ['--order' => $payloadFlagOrder->order_number])
        ->expectsOutputToContain('reconciliation_required')
        ->assertFailed();

    expect($flaggedFailedOrder->fresh()->status)->toBe('failed')
        ->and($payloadFlagOrder->fresh()->status)->toBe('failed');
});

it('menjaga idempotency saat pemulihan dijalankan berulang kali dan mencegah eksekusi ulang job ProcessTopUp', function () {
    [$order] = createTopUpRecoveryFixture('ORD-IDEMPOTENT-1', 'paid', PaymentStatus::PAID);
    $expectedKey = "TOPUP-{$order->order_number}";

    $this->mock(TopUpProviderInterface::class, function ($mock) use ($expectedKey) {
        $mock->shouldReceive('process')
            ->once()
            ->withArgs(fn (Order $passedOrder, ?string $idempotencyKey): bool => $idempotencyKey === $expectedKey)
            ->andReturn([
                'status' => 'success',
                'provider_reference_id' => 'MOCK-IDEM-REC',
                'response_payload' => ['message' => 'ok'],
            ]);
    });

    $this->artisan('topups:recover', ['--order' => $order->order_number])
        ->assertSuccessful();

    // Second recovery invocation must be idempotent and never submit a second request.
    $this->artisan('topups:recover', ['--order' => $order->order_number])
        ->expectsOutputToContain('already_succeeded')
        ->assertFailed();

    // A delayed ProcessTopUp job arriving later must also skip safely.
    (new ProcessTopUp($order->fresh()))->handle(app(TopUpProviderInterface::class));

    expect(TopUpTransaction::where('order_id', $order->id)->count())->toBe(1)
        ->and(TopUpTransaction::where('order_id', $order->id)->first()->attempt_count)->toBe(1)
        ->and($order->fresh()->status)->toBe('success');
});

it('menjaga safety saat provider mengembalikan pending atau exception selama recovery', function () {
    [$pendingOrder] = createTopUpRecoveryFixture('ORD-REC-PEND', 'paid', PaymentStatus::PAID);

    $this->mock(TopUpProviderInterface::class, function ($mock) {
        $mock->shouldReceive('process')
            ->once()
            ->andReturn([
                'status' => 'pending',
                'provider_reference_id' => 'MOCK-PEND-REC',
                'response_payload' => ['message' => 'processing'],
            ]);
    });

    $this->artisan('topups:recover', ['--order' => $pendingOrder->order_number])
        ->expectsOutputToContain('provider_reconciling')
        ->assertFailed();

    $pendingTx = TopUpTransaction::where('order_id', $pendingOrder->id)->first();
    expect($pendingOrder->fresh()->status)->toBe('processing')
        ->and($pendingTx->status)->toBe('reconciling')
        ->and($pendingTx->reconciliation_required)->toBeTrue();

    // Subsequent recovery must block because transaction is reconciling with reconciliation_required = true.
    $this->artisan('topups:recover', ['--order' => $pendingOrder->order_number])
        ->expectsOutputToContain('reconciliation_required')
        ->assertFailed();

    [$exceptionOrder] = createTopUpRecoveryFixture('ORD-REC-ERR', 'paid', PaymentStatus::PAID);

    $this->mock(TopUpProviderInterface::class, function ($mock) {
        $mock->shouldReceive('process')
            ->once()
            ->andThrow(new RuntimeException('Upstream provider timeout'));
    });

    $this->artisan('topups:recover', ['--order' => $exceptionOrder->order_number])
        ->expectsOutputToContain('provider_reconciling')
        ->assertFailed();

    $exceptionTx = TopUpTransaction::where('order_id', $exceptionOrder->id)->first();
    expect($exceptionOrder->fresh()->status)->toBe('processing')
        ->and($exceptionTx->status)->toBe('reconciling')
        ->and($exceptionTx->reconciliation_required)->toBeTrue()
        ->and($exceptionTx->response_payload['reconciliation_required'])->toBeTrue();

    $this->artisan('topups:recover', ['--order' => $exceptionOrder->order_number])
        ->expectsOutputToContain('reconciliation_required')
        ->assertFailed();
});

it('mencegah pengiriman top-up ganda ketika recovery dipanggil secara bersamaan', function () {
    [$order] = createTopUpRecoveryFixture('ORD-CONCURRENT-REC', 'failed', PaymentStatus::PAID);

    TopUpTransaction::create([
        'order_id' => $order->id,
        'provider' => 'mock',
        'provider_reference_id' => 'MOCK-FAIL-INIT',
        'idempotency_key' => "TOPUP-{$order->order_number}",
        'status' => 'failed',
        'response_payload' => ['message' => 'Top up gagal, saldo provider tidak mencukupi.'],
        'attempt_count' => 1,
        'submitted_at' => now()->subMinutes(5),
        'reconciliation_required' => false,
    ]);

    $concurrentResult = null;

    $this->mock(TopUpProviderInterface::class, function ($mock) use ($order, &$concurrentResult) {
        $mock->shouldReceive('process')
            ->once()
            ->andReturnUsing(function () use ($order, &$concurrentResult): array {
                // Simulate concurrent recovery command and queued ProcessTopUp worker while submission is in_flight.
                $concurrentResult = app(TopUpRecoveryService::class)->recover($order->order_number);
                (new ProcessTopUp($order->fresh()))->handle(app(TopUpProviderInterface::class));

                return [
                    'status' => 'success',
                    'provider_reference_id' => 'MOCK-CONC-OK',
                    'response_payload' => ['message' => 'Top up berhasil diproses.'],
                ];
            });
    });

    $primaryResult = app(TopUpRecoveryService::class)->recover($order->order_number);

    $transaction = TopUpTransaction::where('order_id', $order->id)->first();

    expect($primaryResult['outcome'])->toBe('recovered')
        ->and($primaryResult['accepted'])->toBeTrue()
        ->and($concurrentResult)->not->toBeNull()
        ->and($concurrentResult['accepted'])->toBeFalse()
        ->and($concurrentResult['outcome'])->toBe('reconciliation_required')
        ->and($order->fresh()->status)->toBe('success')
        ->and($transaction->status)->toBe('success')
        ->and($transaction->attempt_count)->toBe(2)
        ->and(TopUpTransaction::where('order_id', $order->id)->count())->toBe(1);
});

it('memvalidasi opsi --order dan order yang tidak ditemukan pada Artisan command topups:recover', function () {
    $this->mock(TopUpProviderInterface::class, function ($mock) {
        $mock->shouldNotReceive('process');
    });

    $this->artisan('topups:recover')
        ->assertFailed();

    $this->artisan('topups:recover', ['--order' => '   '])
        ->assertFailed();

    $this->artisan('topups:recover', ['--order' => 'ORD-DOES-NOT-EXIST'])
        ->expectsOutputToContain('order_not_found')
        ->assertFailed();
});

function simulateMidflightRefundWebhook(Order $order, string $transactionId): string
{
    $payload = [
        'order_id' => $order->order_number,
        'status_code' => '200',
        'gross_amount' => '38000.00',
        'currency' => 'IDR',
        'transaction_status' => 'refund',
        'transaction_id' => $transactionId,
        'payment_type' => 'qris',
    ];

    $log = PaymentWebhookLog::create([
        'source' => 'midtrans',
        'payload' => $payload,
        'signature_valid' => true,
        'processed' => false,
    ]);

    return app(PaymentWebhookService::class)->process($payload, $log);
}

it('mempertahankan reconciliation_required true dan status payment REFUNDED ketika provider recovery sukses di tengah refund webhook', function () {
    Log::spy();

    [$order, $payment] = createTopUpRecoveryFixture('ORD-REC-REFUND-SUC', 'failed', PaymentStatus::PAID);

    TopUpTransaction::create([
        'order_id' => $order->id,
        'provider' => 'mock',
        'provider_reference_id' => 'MOCK-FAIL-PREV-SUC',
        'idempotency_key' => "TOPUP-{$order->order_number}",
        'status' => 'failed',
        'response_payload' => ['message' => 'Top up gagal, saldo provider tidak mencukupi.'],
        'attempt_count' => 1,
        'submitted_at' => now()->subMinutes(5),
        'reconciliation_required' => false,
    ]);

    $this->mock(TopUpProviderInterface::class, function ($mock) use ($order) {
        $mock->shouldReceive('process')
            ->once()
            ->andReturnUsing(function () use ($order): array {
                $outcome = simulateMidflightRefundWebhook($order, 'midtrans-rec-refund-suc-1');
                expect($outcome)->toBe('refund_requires_review');

                return [
                    'status' => 'success',
                    'provider_reference_id' => 'MOCK-REC-REFUND-SUC',
                    'response_payload' => ['message' => 'Top up berhasil diproses.'],
                ];
            });
    });

    $result = app(TopUpRecoveryService::class)->recover($order->order_number);

    $transaction = TopUpTransaction::where('order_id', $order->id)->first();

    expect($result['outcome'])->toBe('recovered')
        ->and($result['accepted'])->toBeTrue()
        ->and($result['payment_status'])->toBe(PaymentStatus::REFUNDED->value)
        ->and($result['reconciliation_required'])->toBeTrue()
        ->and($payment->fresh()->status)->toBe(PaymentStatus::REFUNDED)
        ->and($order->fresh()->status)->toBe('success')
        ->and($transaction->status)->toBe('success')
        ->and($transaction->reconciliation_required)->toBeTrue()
        ->and($transaction->provider_reference_id)->toBe('MOCK-REC-REFUND-SUC')
        ->and($transaction->attempt_count)->toBe(2);

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context): bool => $message === 'Top-up recovery succeeded on provider after payment transitioned to REFUNDED; manual review required'
            && ($context['order_id'] ?? null) === $order->id
            && ($context['payment_id'] ?? null) === $payment->id
            && ($context['transaction_id'] ?? null) === $transaction->id
            && ($context['top_up_status'] ?? null) === 'success'
            && ($context['reconciliation_required'] ?? null) === true)
        ->once();

    // Subsequent recovery and delayed ProcessTopUp must not call provider or clear reconciliation_required.
    $secondResult = app(TopUpRecoveryService::class)->recover($order->order_number);
    (new ProcessTopUp($order->fresh()))->handle(app(TopUpProviderInterface::class));

    expect($secondResult['outcome'])->toBe('payment_not_paid')
        ->and($secondResult['accepted'])->toBeFalse()
        ->and($payment->fresh()->status)->toBe(PaymentStatus::REFUNDED)
        ->and($transaction->fresh()->reconciliation_required)->toBeTrue();
});

it('mempertahankan reconciliation_required true dan status payment REFUNDED ketika provider recovery gagal di tengah refund webhook', function () {
    Log::spy();

    [$order, $payment] = createTopUpRecoveryFixture('ORD-REC-REFUND-FAIL', 'failed', PaymentStatus::PAID);

    TopUpTransaction::create([
        'order_id' => $order->id,
        'provider' => 'mock',
        'provider_reference_id' => 'MOCK-FAIL-PREV-FAIL',
        'idempotency_key' => "TOPUP-{$order->order_number}",
        'status' => 'failed',
        'response_payload' => ['message' => 'Top up gagal, saldo provider tidak mencukupi.'],
        'attempt_count' => 1,
        'submitted_at' => now()->subMinutes(5),
        'reconciliation_required' => false,
    ]);

    $this->mock(TopUpProviderInterface::class, function ($mock) use ($order) {
        $mock->shouldReceive('process')
            ->once()
            ->andReturnUsing(function () use ($order): array {
                $outcome = simulateMidflightRefundWebhook($order, 'midtrans-rec-refund-fail-1');
                expect($outcome)->toBe('refund_requires_review');

                return [
                    'status' => 'failed',
                    'provider_reference_id' => 'MOCK-REC-REFUND-FAIL',
                    'response_payload' => ['message' => 'Top up gagal, saldo provider tidak mencukupi.'],
                ];
            });
    });

    $result = app(TopUpRecoveryService::class)->recover($order->order_number);

    $transaction = TopUpTransaction::where('order_id', $order->id)->first();

    expect($result['outcome'])->toBe('provider_failed')
        ->and($result['accepted'])->toBeTrue()
        ->and($result['payment_status'])->toBe(PaymentStatus::REFUNDED->value)
        ->and($result['reconciliation_required'])->toBeTrue()
        ->and($payment->fresh()->status)->toBe(PaymentStatus::REFUNDED)
        ->and($order->fresh()->status)->toBe('failed')
        ->and($transaction->status)->toBe('failed')
        ->and($transaction->reconciliation_required)->toBeTrue()
        ->and($transaction->provider_reference_id)->toBe('MOCK-REC-REFUND-FAIL')
        ->and($transaction->attempt_count)->toBe(2);

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context): bool => $message === 'Top-up recovery failed on provider after payment transitioned to REFUNDED; manual review required'
            && ($context['order_id'] ?? null) === $order->id
            && ($context['payment_id'] ?? null) === $payment->id
            && ($context['transaction_id'] ?? null) === $transaction->id
            && ($context['top_up_status'] ?? null) === 'failed'
            && ($context['reconciliation_required'] ?? null) === true)
        ->once();

    // Subsequent recovery must be rejected without calling provider or clearing reconciliation_required.
    $secondResult = app(TopUpRecoveryService::class)->recover($order->order_number);

    expect($secondResult['outcome'])->toBe('payment_not_paid')
        ->and($secondResult['accepted'])->toBeFalse()
        ->and($secondResult['payment_status'])->toBe(PaymentStatus::REFUNDED->value)
        ->and($payment->fresh()->status)->toBe(PaymentStatus::REFUNDED)
        ->and($transaction->fresh()->reconciliation_required)->toBeTrue();
});

it('mempertahankan reconciliation_required true dan mencatat peringatan refund pada cabang pending maupun exception saat recovery', function () {
    Log::spy();

    [$pendingOrder, $pendingPayment] = createTopUpRecoveryFixture('ORD-REC-REFUND-PEND', 'paid', PaymentStatus::PAID);

    $this->mock(TopUpProviderInterface::class, function ($mock) use ($pendingOrder) {
        $mock->shouldReceive('process')
            ->once()
            ->andReturnUsing(function () use ($pendingOrder): array {
                $outcome = simulateMidflightRefundWebhook($pendingOrder, 'midtrans-rec-refund-pend-1');
                expect($outcome)->toBe('refund_requires_review');

                return [
                    'status' => 'pending',
                    'provider_reference_id' => 'MOCK-REC-REFUND-PEND',
                    'response_payload' => ['message' => 'processing'],
                ];
            });
    });

    $pendingResult = app(TopUpRecoveryService::class)->recover($pendingOrder->order_number);
    $pendingTx = TopUpTransaction::where('order_id', $pendingOrder->id)->first();

    expect($pendingResult['outcome'])->toBe('provider_reconciling')
        ->and($pendingResult['payment_status'])->toBe(PaymentStatus::REFUNDED->value)
        ->and($pendingResult['reconciliation_required'])->toBeTrue()
        ->and($pendingPayment->fresh()->status)->toBe(PaymentStatus::REFUNDED)
        ->and($pendingOrder->fresh()->status)->toBe('processing')
        ->and($pendingTx->status)->toBe('reconciling')
        ->and($pendingTx->reconciliation_required)->toBeTrue();

    [$exceptionOrder, $exceptionPayment] = createTopUpRecoveryFixture('ORD-REC-REFUND-ERR', 'paid', PaymentStatus::PAID);

    $this->mock(TopUpProviderInterface::class, function ($mock) use ($exceptionOrder) {
        $mock->shouldReceive('process')
            ->once()
            ->andReturnUsing(function () use ($exceptionOrder): array {
                $outcome = simulateMidflightRefundWebhook($exceptionOrder, 'midtrans-rec-refund-err-1');
                expect($outcome)->toBe('refund_requires_review');

                throw new RuntimeException('Upstream provider timeout');
            });
    });

    $exceptionResult = app(TopUpRecoveryService::class)->recover($exceptionOrder->order_number);
    $exceptionTx = TopUpTransaction::where('order_id', $exceptionOrder->id)->first();

    expect($exceptionResult['outcome'])->toBe('provider_reconciling')
        ->and($exceptionResult['payment_status'])->toBe(PaymentStatus::REFUNDED->value)
        ->and($exceptionResult['reconciliation_required'])->toBeTrue()
        ->and($exceptionPayment->fresh()->status)->toBe(PaymentStatus::REFUNDED)
        ->and($exceptionOrder->fresh()->status)->toBe('processing')
        ->and($exceptionTx->status)->toBe('reconciling')
        ->and($exceptionTx->reconciliation_required)->toBeTrue();

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context): bool => $message === 'Top-up recovery provider outcome still pending while payment transitioned to REFUNDED; manual review required'
            && ($context['order_id'] ?? null) === $pendingOrder->id
            && ($context['payment_id'] ?? null) === $pendingPayment->id
            && ($context['transaction_id'] ?? null) === $pendingTx->id
            && ($context['top_up_status'] ?? null) === 'reconciling'
            && ($context['reconciliation_required'] ?? null) === true)
        ->once();

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context): bool => $message === 'Top-up recovery provider call failed after payment transitioned to REFUNDED; manual review required'
            && ($context['order_id'] ?? null) === $exceptionOrder->id
            && ($context['payment_id'] ?? null) === $exceptionPayment->id
            && ($context['transaction_id'] ?? null) === $exceptionTx->id
            && ($context['top_up_status'] ?? null) === 'reconciling'
            && ($context['reconciliation_required'] ?? null) === true)
        ->once();

    expect(app(TopUpRecoveryService::class)->recover($pendingOrder->order_number)['outcome'])->toBe('payment_not_paid')
        ->and(app(TopUpRecoveryService::class)->recover($exceptionOrder->order_number)['outcome'])->toBe('payment_not_paid')
        ->and($pendingTx->fresh()->reconciliation_required)->toBeTrue()
        ->and($exceptionTx->fresh()->reconciliation_required)->toBeTrue();
});
