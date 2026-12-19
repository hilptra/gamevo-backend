<?php

use App\Enums\PaymentStatus;
use App\Exceptions\PaymentGatewayException;
use App\Exceptions\PaymentTransactionNotFoundException;
use App\Jobs\ProcessTopUp;
use App\Models\Game;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\TopUpTransaction;
use App\Models\User;
use App\Services\Midtrans\MidtransSandboxConfig;
use App\Services\Midtrans\MidtransSnapClient;
use App\Services\PaymentReconciliationService;
use App\Services\TopUp\TopUpProviderInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Midtrans\Config;
use Midtrans\MT_Tests;

function createReconciliationFixture(
    string $orderNumber = 'ORD-RECON-001',
    float $amount = 38000,
    string $orderStatus = 'pending',
    PaymentStatus $paymentStatus = PaymentStatus::PENDING
): array {
    $user = User::factory()->create();
    $game = Game::factory()->create(['requires_server_id' => false]);
    $product = Product::factory()->create(['game_id' => $game->id, 'price' => $amount]);

    $order = Order::create([
        'order_number' => $orderNumber,
        'user_id' => $user->id,
        'product_id' => $product->id,
        'game_account_id' => '123456789',
        'product_name_snapshot' => $product->name,
        'price_snapshot' => $amount,
        'status' => $orderStatus,
    ]);

    $payment = Payment::create([
        'order_id' => $order->id,
        'attempt_number' => 1,
        'midtrans_order_id' => $orderNumber,
        'amount' => $amount,
        'status' => $paymentStatus,
        'provider_status' => 'pending',
    ]);

    return [$order, $payment];
}

function buildMidtransStatusResponse(
    string $orderId,
    string $grossAmount = '38000.00',
    string $transactionStatus = 'settlement',
    ?string $fraudStatus = 'accept',
    string $currency = 'IDR',
    string $transactionId = 'midtrans-tx-001'
): array {
    $payload = [
        'status_code' => '200',
        'order_id' => $orderId,
        'gross_amount' => $grossAmount,
        'currency' => $currency,
        'transaction_status' => $transactionStatus,
        'transaction_id' => $transactionId,
        'payment_type' => 'qris',
    ];

    if ($fraudStatus !== null) {
        $payload['fraud_status'] = $fraudStatus;
    }

    return $payload;
}

it('merekonsiliasi pembayaran settlement menjadi paid dan dispatch ProcessTopUp setelah commit', function () {
    Queue::fake();
    [$order, $payment] = createReconciliationFixture('ORD-20261212-HMYNOU', 38000);

    $this->mock(MidtransSnapClient::class, function ($mock) {
        $mock->shouldReceive('getTransactionStatus')
            ->once()
            ->with('ORD-20261212-HMYNOU')
            ->andReturn(buildMidtransStatusResponse('ORD-20261212-HMYNOU', '38000.00', 'settlement'));
    });

    $this->artisan('payments:reconcile', ['--payment' => (string) $payment->id])
        ->assertSuccessful();

    $freshPayment = $payment->fresh();
    $freshOrder = $order->fresh();

    expect($freshPayment->status)->toBe(PaymentStatus::PAID)
        ->and($freshPayment->provider_status)->toBe('settlement')
        ->and($freshPayment->midtrans_transaction_id)->toBe('midtrans-tx-001')
        ->and($freshPayment->payment_method)->toBe('qris')
        ->and($freshPayment->paid_at)->not->toBeNull()
        ->and($freshOrder->status)->toBe('paid');

    Queue::assertPushed(ProcessTopUp::class, 1);
    Queue::assertPushed(ProcessTopUp::class, fn (ProcessTopUp $job): bool => $job->afterCommit === true);
});

it('menjaga status pending ketika Midtrans Status API masih mengembalikan pending', function () {
    Queue::fake();
    [$order, $payment] = createReconciliationFixture('ORD-RECON-PEND', 38000);

    $this->mock(MidtransSnapClient::class, function ($mock) {
        $mock->shouldReceive('getTransactionStatus')
            ->once()
            ->with('ORD-RECON-PEND')
            ->andReturn(buildMidtransStatusResponse('ORD-RECON-PEND', '38000.00', 'pending', null));
    });

    $this->artisan('payments:reconcile', ['--order' => 'ORD-RECON-PEND'])
        ->assertSuccessful();

    expect($payment->fresh()->status)->toBe(PaymentStatus::PENDING)
        ->and($order->fresh()->status)->toBe('pending');

    Queue::assertNothingPushed();
});

it('memetakan status expire, cancel, dan deny sesuai state machine tanpa memicu fulfillment', function (
    string $midtransStatus,
    PaymentStatus $expectedPaymentStatus,
    string $expectedOrderStatus
) {
    Queue::fake();
    [$order, $payment] = createReconciliationFixture("ORD-{$midtransStatus}", 20000);

    $this->mock(MidtransSnapClient::class, function ($mock) use ($payment, $midtransStatus) {
        $mock->shouldReceive('getTransactionStatus')
            ->once()
            ->with($payment->midtrans_order_id)
            ->andReturn(buildMidtransStatusResponse($payment->midtrans_order_id, '20000.00', $midtransStatus, null));
    });

    $this->artisan('payments:reconcile', ['--payment' => (string) $payment->id])
        ->assertSuccessful();

    expect($payment->fresh()->status)->toBe($expectedPaymentStatus)
        ->and($order->fresh()->status)->toBe($expectedOrderStatus);

    Queue::assertNothingPushed();
})->with([
    'expire' => ['expire', PaymentStatus::EXPIRED, 'expired'],
    'cancel' => ['cancel', PaymentStatus::CANCELLED, 'failed'],
    'deny' => ['deny', PaymentStatus::FAILED, 'failed'],
]);

it('menangani HTTP 404 dari Midtrans sebagai belum ditemukan tanpa mengubah status lokal', function () {
    Queue::fake();
    [$order, $payment] = createReconciliationFixture('ORD-RECON-404', 20000);

    $this->mock(MidtransSnapClient::class, function ($mock) {
        $mock->shouldReceive('getTransactionStatus')
            ->once()
            ->with('ORD-RECON-404')
            ->andThrow(new PaymentTransactionNotFoundException('Transaksi belum ditemukan di Midtrans.', 404));
    });

    $this->artisan('payments:reconcile', ['--payment' => (string) $payment->id])
        ->assertFailed();

    expect($payment->fresh()->status)->toBe(PaymentStatus::PENDING)
        ->and($order->fresh()->status)->toBe('pending');

    Queue::assertNothingPushed();
});

it('menangani timeout dan gateway error dengan aman tanpa mengubah status lokal', function () {
    Queue::fake();
    [$order, $payment] = createReconciliationFixture('ORD-RECON-TIMEOUT', 20000);

    $this->mock(MidtransSnapClient::class, function ($mock) {
        $mock->shouldReceive('getTransactionStatus')
            ->once()
            ->with('ORD-RECON-TIMEOUT')
            ->andThrow(new PaymentGatewayException('Timeout atau gangguan jaringan saat menghubungi Midtrans Status API.'));
    });

    $this->artisan('payments:reconcile', ['--payment' => (string) $payment->id])
        ->assertFailed();

    expect($payment->fresh()->status)->toBe(PaymentStatus::PENDING)
        ->and($order->fresh()->status)->toBe('pending');

    Queue::assertNothingPushed();
});

it('menolak hasil rekonsiliasi jika nominal gross_amount tidak sesuai', function () {
    Queue::fake();
    [$order, $payment] = createReconciliationFixture('ORD-RECON-AMT', 38000);

    $this->mock(MidtransSnapClient::class, function ($mock) {
        $mock->shouldReceive('getTransactionStatus')
            ->once()
            ->andReturn(buildMidtransStatusResponse('ORD-RECON-AMT', '10000.00', 'settlement'));
    });

    $this->artisan('payments:reconcile', ['--payment' => (string) $payment->id])
        ->assertFailed();

    expect($payment->fresh()->status)->toBe(PaymentStatus::PENDING)
        ->and($order->fresh()->status)->toBe('pending');

    Queue::assertNothingPushed();
});

it('menolak hasil rekonsiliasi jika currency bukan IDR, kosong, atau tidak tersedia', function (array $overrideFields) {
    Queue::fake();
    [$order, $payment] = createReconciliationFixture('ORD-RECON-CUR', 38000);

    $this->mock(MidtransSnapClient::class, function ($mock) use ($overrideFields) {
        $response = buildMidtransStatusResponse('ORD-RECON-CUR', '38000.00', 'settlement', 'accept', 'IDR');

        foreach ($overrideFields as $key => $value) {
            if ($value === '__UNSET__') {
                unset($response[$key]);
            } else {
                $response[$key] = $value;
            }
        }

        $mock->shouldReceive('getTransactionStatus')
            ->once()
            ->andReturn($response);
    });

    $this->artisan('payments:reconcile', ['--payment' => (string) $payment->id])
        ->assertFailed();

    expect($payment->fresh()->status)->toBe(PaymentStatus::PENDING)
        ->and($order->fresh()->status)->toBe('pending');

    Queue::assertNothingPushed();
})->with([
    'non-IDR USD' => [['currency' => 'USD']],
    'empty currency' => [['currency' => '']],
    'missing currency' => [['currency' => '__UNSET__']],
]);

it('menolak hasil rekonsiliasi jika order_id dari Midtrans tidak cocok dengan payment lokal', function () {
    Queue::fake();
    [$order, $payment] = createReconciliationFixture('ORD-RECON-LOCAL', 38000);

    $this->mock(MidtransSnapClient::class, function ($mock) {
        $mock->shouldReceive('getTransactionStatus')
            ->once()
            ->with('ORD-RECON-LOCAL')
            ->andReturn(buildMidtransStatusResponse('ORD-OTHER-999', '38000.00', 'settlement'));
    });

    $this->artisan('payments:reconcile', ['--payment' => (string) $payment->id])
        ->assertFailed();

    expect($payment->fresh()->status)->toBe(PaymentStatus::PENDING)
        ->and($order->fresh()->status)->toBe('pending');

    Queue::assertNothingPushed();
});

it('memetakan capture dengan fraud_status challenge menjadi challenged tanpa memicu fulfillment', function () {
    Queue::fake();
    [$order, $payment] = createReconciliationFixture('ORD-RECON-CHAL', 38000);

    $this->mock(MidtransSnapClient::class, function ($mock) {
        $mock->shouldReceive('getTransactionStatus')
            ->once()
            ->andReturn(buildMidtransStatusResponse('ORD-RECON-CHAL', '38000.00', 'capture', 'challenge'));
    });

    $this->artisan('payments:reconcile', ['--payment' => (string) $payment->id])
        ->assertSuccessful();

    expect($payment->fresh()->status)->toBe(PaymentStatus::CHALLENGED)
        ->and($payment->fresh()->fraud_status)->toBe('challenge')
        ->and($order->fresh()->status)->toBe('pending');

    Queue::assertNothingPushed();
});

it('rekonsiliasi berulang bersifat idempotent dan tidak dispatch job ganda', function () {
    Queue::fake();
    [$order, $payment] = createReconciliationFixture('ORD-RECON-IDEMP', 38000);

    $this->mock(MidtransSnapClient::class, function ($mock) {
        $mock->shouldReceive('getTransactionStatus')
            ->once()
            ->with('ORD-RECON-IDEMP')
            ->andReturn(buildMidtransStatusResponse('ORD-RECON-IDEMP', '38000.00', 'settlement'));
    });

    $this->artisan('payments:reconcile', ['--payment' => (string) $payment->id])
        ->assertSuccessful();

    $firstPaidAt = $payment->fresh()->paid_at;

    $this->artisan('payments:reconcile', ['--payment' => (string) $payment->id])
        ->assertSuccessful();

    expect($payment->fresh()->status)->toBe(PaymentStatus::PAID)
        ->and($payment->fresh()->paid_at->toDateTimeString())->toBe($firstPaidAt->toDateTimeString())
        ->and($order->fresh()->status)->toBe('paid');

    Queue::assertPushed(ProcessTopUp::class, 1);
    Queue::assertPushed(ProcessTopUp::class, fn (ProcessTopUp $job): bool => $job->afterCommit === true);
});

it('webhook dan rekonsiliasi yang datang bergantian tetap aman dan hanya dispatch ProcessTopUp sekali', function () {
    Queue::fake();
    [$order, $payment] = createReconciliationFixture('ORD-RECON-RACE', 38000);

    $serverKey = (string) config('services.midtrans.server_key');
    $statusCode = '200';
    $grossAmount = '38000.00';
    $signature = hash('sha512', 'ORD-RECON-RACE'.$statusCode.$grossAmount.$serverKey);

    $this->postJson('/api/webhooks/payment', [
        'order_id' => 'ORD-RECON-RACE',
        'status_code' => $statusCode,
        'gross_amount' => $grossAmount,
        'transaction_status' => 'settlement',
        'transaction_id' => 'tx-race-1',
        'payment_type' => 'bank_transfer',
        'signature_key' => $signature,
    ])->assertStatus(200);

    $this->mock(MidtransSnapClient::class, function ($mock) {
        $mock->shouldReceive('getTransactionStatus')->never();
    });

    $this->artisan('payments:reconcile', ['--order' => 'ORD-RECON-RACE'])
        ->assertSuccessful();

    expect($payment->fresh()->status)->toBe(PaymentStatus::PAID)
        ->and($order->fresh()->status)->toBe('paid');

    Queue::assertPushed(ProcessTopUp::class, 1);
    Queue::assertPushed(ProcessTopUp::class, fn (ProcessTopUp $job): bool => $job->afterCommit === true);
});

it('menangani late settlement secara aman tanpa mengubah order expired atau memicu fulfillment otomatis', function () {
    Queue::fake();

    [$terminalOrder, $terminalPayment] = createReconciliationFixture(
        'ORD-LATE-TERM',
        38000,
        'expired',
        PaymentStatus::EXPIRED
    );

    [$nonPendingOrder, $pendingPayment] = createReconciliationFixture(
        'ORD-LATE-ORD',
        38000,
        'expired',
        PaymentStatus::PENDING
    );

    $this->mock(MidtransSnapClient::class, function ($mock) {
        $mock->shouldReceive('getTransactionStatus')
            ->once()
            ->with('ORD-LATE-TERM')
            ->andReturn(buildMidtransStatusResponse('ORD-LATE-TERM', '38000.00', 'settlement'));

        $mock->shouldReceive('getTransactionStatus')
            ->once()
            ->with('ORD-LATE-ORD')
            ->andReturn(buildMidtransStatusResponse('ORD-LATE-ORD', '38000.00', 'settlement'));
    });

    $service = app(PaymentReconciliationService::class);

    $terminalResult = $service->reconcile(paymentId: $terminalPayment->id);
    expect($terminalResult['outcome'])->toBe('late_settlement_requires_review')
        ->and($terminalPayment->fresh()->status)->toBe(PaymentStatus::EXPIRED)
        ->and($terminalOrder->fresh()->status)->toBe('expired');

    $nonPendingResult = $service->reconcile(paymentId: $pendingPayment->id);
    expect($nonPendingResult['outcome'])->toBe('late_settlement_requires_review')
        ->and($pendingPayment->fresh()->status)->toBe(PaymentStatus::PAID)
        ->and($nonPendingOrder->fresh()->status)->toBe('expired');

    Queue::assertNothingPushed();
});

it('tidak mendispatch ProcessTopUp apabila transaksi database di-rollback', function () {
    [$order, $payment] = createReconciliationFixture('ORD-RECON-ROLLBACK', 38000);

    $this->mock(MidtransSnapClient::class, function ($mock) {
        $mock->shouldReceive('getTransactionStatus')
            ->once()
            ->andReturn(buildMidtransStatusResponse('ORD-RECON-ROLLBACK', '38000.00', 'settlement'));
    });

    $this->mock(TopUpProviderInterface::class, function ($mock) {
        $mock->shouldReceive('process')->never();
    });

    $transactionsManager = app('db.transactions');
    $committedBefore = $transactionsManager->getCommittedTransactions()->count();

    DB::beginTransaction();
    app(PaymentReconciliationService::class)->reconcile(paymentId: $payment->id);

    // Inner transaction committed; afterCommit callback is staged and must not execute yet.
    expect($transactionsManager->getCommittedTransactions()->count())->toBe($committedBefore + 1)
        ->and(TopUpTransaction::count())->toBe(0);

    DB::rollBack();

    // Rolling back the outer transaction discards the staged afterCommit callback and prevents execution.
    expect($transactionsManager->getCommittedTransactions()->count())->toBe($committedBefore)
        ->and(TopUpTransaction::count())->toBe(0)
        ->and($payment->fresh()->status)->toBe(PaymentStatus::PENDING)
        ->and($order->fresh()->status)->toBe('pending');
});

it('memvalidasi opsi identifier pada Artisan command payments:reconcile', function () {
    [$orderA, $paymentA] = createReconciliationFixture('ORD-CMD-A', 20000);
    [$orderB, $paymentB] = createReconciliationFixture('ORD-CMD-B', 20000);

    $this->artisan('payments:reconcile')
        ->assertFailed();

    $this->artisan('payments:reconcile', ['--payment' => 'abc'])
        ->assertFailed();

    $this->artisan('payments:reconcile', ['--payment' => '0'])
        ->assertFailed();

    $this->artisan('payments:reconcile', ['--order' => '   '])
        ->assertFailed();

    $this->artisan('payments:reconcile', [
        '--payment' => (string) $paymentA->id,
        '--order' => $paymentB->midtrans_order_id,
    ])->assertFailed();
});

it('MidtransSnapClient menormalisasi stdClass, mendeteksi 404, dan merestorasi Config SDK', function () {
    config([
        'services.midtrans.server_key' => 'SB-Mid-server-test-key',
        'services.midtrans.is_production' => false,
    ]);

    $previousServerKey = Config::$serverKey;
    $previousIsProduction = Config::$isProduction;
    $previousIsSanitized = Config::$isSanitized;
    $previousIs3ds = Config::$is3ds;
    $previousCurlOptions = Config::$curlOptions;

    try {
        Config::$serverKey = 'PRE-EXISTING-KEY';
        Config::$isProduction = true;
        Config::$isSanitized = false;
        Config::$is3ds = false;
        Config::$curlOptions = [CURLOPT_SSL_VERIFYPEER => true];

        $client = new class extends MidtransSnapClient
        {
            public mixed $stubResult = null;

            public ?Throwable $stubException = null;

            public ?string $capturedServerKey = null;

            public ?bool $capturedIsProduction = null;

            protected function fetchRawTransactionStatus(string $midtransOrderId): mixed
            {
                $this->capturedServerKey = Config::$serverKey;
                $this->capturedIsProduction = Config::$isProduction;

                if ($this->stubException !== null) {
                    throw $this->stubException;
                }

                return $this->stubResult;
            }
        };

        $client->stubResult = (object) [
            'status_code' => '200',
            'order_id' => 'ORD-SDK-001',
            'gross_amount' => '38000.00',
            'currency' => 'IDR',
            'transaction_status' => 'settlement',
        ];

        $normalized = $client->getTransactionStatus('ORD-SDK-001');

        expect($normalized)->toBeArray()
            ->and($normalized['order_id'])->toBe('ORD-SDK-001')
            ->and($normalized['transaction_status'])->toBe('settlement')
            ->and($client->capturedServerKey)->toBe('SB-Mid-server-test-key')
            ->and($client->capturedIsProduction)->toBeFalse()
            ->and(Config::$serverKey)->toBe('PRE-EXISTING-KEY')
            ->and(Config::$isProduction)->toBeTrue()
            ->and(Config::$isSanitized)->toBeFalse()
            ->and(Config::$is3ds)->toBeFalse()
            ->and(Config::$curlOptions)->toBe([CURLOPT_SSL_VERIFYPEER => true]);

        $client->stubException = new Exception(
            'Midtrans API is returning API error. HTTP status code: 404 API response: {"status_code":"404"}',
            404
        );

        expect(fn () => $client->getTransactionStatus('ORD-SDK-404'))
            ->toThrow(PaymentTransactionNotFoundException::class);

        expect(Config::$serverKey)->toBe('PRE-EXISTING-KEY')
            ->and(Config::$isProduction)->toBeTrue()
            ->and(Config::$curlOptions)->toBe([CURLOPT_SSL_VERIFYPEER => true]);
    } finally {
        Config::$serverKey = $previousServerKey;
        Config::$isProduction = $previousIsProduction;
        Config::$isSanitized = $previousIsSanitized;
        Config::$is3ds = $previousIs3ds;
        Config::$curlOptions = $previousCurlOptions;
    }
});

it('MidtransSnapClient::getSnapToken mengisolasi dan memulihkan seluruh Config SDK setelah sukses maupun exception', function () {
    config([
        'services.midtrans.server_key' => 'SB-Mid-server-snap-key',
        'services.midtrans.is_production' => false,
    ]);

    $previousServerKey = Config::$serverKey;
    $previousIsProduction = Config::$isProduction;
    $previousIsSanitized = Config::$isSanitized;
    $previousIs3ds = Config::$is3ds;
    $previousCurlOptions = Config::$curlOptions;

    try {
        Config::$serverKey = 'LEGACY-SERVER-KEY';
        Config::$isProduction = true;
        Config::$isSanitized = false;
        Config::$is3ds = false;
        Config::$curlOptions = [CURLOPT_TIMEOUT => 99];

        $client = new class extends MidtransSnapClient
        {
            public bool $shouldThrow = false;

            public ?string $capturedServerKey = null;

            public ?bool $capturedIsProduction = null;

            public ?bool $capturedIsSanitized = null;

            public ?bool $capturedIs3ds = null;

            /** @var array<int, mixed>|null */
            public ?array $capturedCurlOptions = null;

            protected function createRawSnapToken(array $params): string
            {
                $this->capturedServerKey = Config::$serverKey;
                $this->capturedIsProduction = Config::$isProduction;
                $this->capturedIsSanitized = Config::$isSanitized;
                $this->capturedIs3ds = Config::$is3ds;
                $this->capturedCurlOptions = Config::$curlOptions;

                if ($this->shouldThrow) {
                    throw new RuntimeException('Simulated Snap API failure');
                }

                return 'snap-isolated-token';
            }
        };

        $token = $client->getSnapToken(['transaction_details' => ['order_id' => 'ORD-1', 'gross_amount' => 10000]]);

        expect($token)->toBe('snap-isolated-token')
            ->and($client->capturedServerKey)->toBe('SB-Mid-server-snap-key')
            ->and($client->capturedIsProduction)->toBeFalse()
            ->and($client->capturedIsSanitized)->toBeTrue()
            ->and($client->capturedIs3ds)->toBeTrue()
            ->and($client->capturedCurlOptions[CURLOPT_CONNECTTIMEOUT])->toBe(10)
            ->and($client->capturedCurlOptions[CURLOPT_TIMEOUT])->toBe(30)
            ->and(Config::$serverKey)->toBe('LEGACY-SERVER-KEY')
            ->and(Config::$isProduction)->toBeTrue()
            ->and(Config::$isSanitized)->toBeFalse()
            ->and(Config::$is3ds)->toBeFalse()
            ->and(Config::$curlOptions)->toBe([CURLOPT_TIMEOUT => 99]);

        $client->shouldThrow = true;

        expect(fn () => $client->getSnapToken(['transaction_details' => ['order_id' => 'ORD-2', 'gross_amount' => 10000]]))
            ->toThrow(RuntimeException::class);

        expect(Config::$serverKey)->toBe('LEGACY-SERVER-KEY')
            ->and(Config::$isProduction)->toBeTrue()
            ->and(Config::$isSanitized)->toBeFalse()
            ->and(Config::$is3ds)->toBeFalse()
            ->and(Config::$curlOptions)->toBe([CURLOPT_TIMEOUT => 99]);
    } finally {
        Config::$serverKey = $previousServerKey;
        Config::$isProduction = $previousIsProduction;
        Config::$isSanitized = $previousIsSanitized;
        Config::$is3ds = $previousIs3ds;
        Config::$curlOptions = $previousCurlOptions;
    }
});

it('rekonsiliasi pending menyinkronkan metadata payment snap_uncertain dan requesting_snap tanpa mengubah status atau dispatch job', function (string $initialProviderStatus) {
    Queue::fake();
    [$order, $payment] = createReconciliationFixture("ORD-RECON-META-{$initialProviderStatus}", 38000);
    $payment->update([
        'provider_status' => $initialProviderStatus,
        'midtrans_transaction_id' => null,
        'payment_method' => null,
    ]);

    $this->mock(MidtransSnapClient::class, function ($mock) use ($payment) {
        $mock->shouldReceive('getTransactionStatus')
            ->once()
            ->with($payment->midtrans_order_id)
            ->andReturn(buildMidtransStatusResponse(
                orderId: $payment->midtrans_order_id,
                grossAmount: '38000.00',
                transactionStatus: 'pending',
                fraudStatus: null,
                currency: 'IDR',
                transactionId: 'midtrans-pend-meta-1'
            ));
    });

    $this->artisan('payments:reconcile', ['--payment' => (string) $payment->id])
        ->assertSuccessful();

    $freshPayment = $payment->fresh();
    expect($freshPayment->status)->toBe(PaymentStatus::PENDING)
        ->and($freshPayment->provider_status)->toBe('pending')
        ->and($freshPayment->midtrans_transaction_id)->toBe('midtrans-pend-meta-1')
        ->and($freshPayment->payment_method)->toBe('qris')
        ->and($order->fresh()->status)->toBe('pending');

    Queue::assertNothingPushed();
})->with([
    'snap_uncertain' => ['snap_uncertain'],
    'requesting_snap' => ['requesting_snap'],
]);

it('rekonsiliasi payment PAID dengan order expired atau failed mengembalikan late_settlement_requires_review dan command gagal', function (string $orderStatus) {
    Queue::fake();
    [$order, $payment] = createReconciliationFixture(
        "ORD-RECON-LATE-{$orderStatus}",
        38000,
        $orderStatus,
        PaymentStatus::PAID
    );
    $payment->update([
        'provider_status' => 'settlement',
        'midtrans_transaction_id' => 'tx-recon-late-1',
        'paid_at' => now()->subMinutes(10),
    ]);

    $topUpTx = TopUpTransaction::create([
        'order_id' => $order->id,
        'provider' => 'mock',
        'idempotency_key' => "TOPUP-{$order->order_number}",
        'status' => 'failed',
        'attempt_count' => 1,
        'submitted_at' => now()->subMinutes(8),
        'reconciliation_required' => true,
    ]);

    $this->mock(MidtransSnapClient::class, function ($mock) use ($payment) {
        $mock->shouldReceive('getTransactionStatus')
            ->twice()
            ->with($payment->midtrans_order_id)
            ->andReturn(buildMidtransStatusResponse(
                orderId: $payment->midtrans_order_id,
                grossAmount: '38000.00',
                transactionStatus: 'settlement',
                fraudStatus: 'accept',
                currency: 'IDR',
                transactionId: 'tx-recon-late-1'
            ));
    });

    $result = app(PaymentReconciliationService::class)->reconcile(paymentId: $payment->id);
    expect($result['outcome'])->toBe('late_settlement_requires_review');

    $this->artisan('payments:reconcile', ['--payment' => (string) $payment->id])
        ->expectsOutputToContain('late_settlement_requires_review')
        ->assertFailed();

    expect($payment->fresh()->status)->toBe(PaymentStatus::PAID)
        ->and($order->fresh()->status)->toBe($orderStatus)
        ->and($topUpTx->fresh()->reconciliation_required)->toBeTrue();

    Queue::assertNothingPushed();
})->with([
    'expired order' => ['expired'],
    'failed order' => ['failed'],
]);

it('rekonsiliasi payment PAID dengan order paid, processing, atau success tetap mengembalikan already_reconciled dan command sukses', function (string $orderStatus) {
    Queue::fake();
    [$order, $payment] = createReconciliationFixture(
        "ORD-RECON-PAID-{$orderStatus}",
        38000,
        $orderStatus,
        PaymentStatus::PAID
    );
    $payment->update([
        'provider_status' => 'settlement',
        'paid_at' => now()->subMinutes(5),
    ]);

    $this->mock(MidtransSnapClient::class, function ($mock) {
        $mock->shouldNotReceive('getTransactionStatus');
    });

    $result = app(PaymentReconciliationService::class)->reconcile(paymentId: $payment->id);
    expect($result['outcome'])->toBe('already_reconciled');

    $this->artisan('payments:reconcile', ['--payment' => (string) $payment->id])
        ->expectsOutputToContain('already_reconciled')
        ->assertSuccessful();

    expect($payment->fresh()->status)->toBe(PaymentStatus::PAID)
        ->and($order->fresh()->status)->toBe($orderStatus);

    Queue::assertNothingPushed();
})->with([
    'paid order' => ['paid'],
    'processing order' => ['processing'],
    'success order' => ['success'],
]);

it('MidtransSnapClient::getSnapToken dan getTransactionStatus menerapkan timeout eksplisit pada SDK tanpa menghilangkan header autentikasi dan merestorasi Config', function () {
    require_once base_path('vendor/midtrans/midtrans-php/tests/MT_Tests.php');

    config([
        'services.midtrans.server_key' => 'SB-Mid-server-sdk-stub',
        'services.midtrans.is_production' => false,
    ]);

    $previousServerKey = Config::$serverKey;
    $previousIsProduction = Config::$isProduction;
    $previousIsSanitized = Config::$isSanitized;
    $previousIs3ds = Config::$is3ds;
    $previousCurlOptions = Config::$curlOptions;

    try {
        Config::$serverKey = 'OUTSIDE-KEY';
        Config::$isProduction = true;
        Config::$curlOptions = [];

        MT_Tests::reset();
        MT_Tests::$stubHttp = true;
        MT_Tests::$stubHttpResponse = json_encode(['token' => 'sdk-stub-snap-token']);

        $client = new MidtransSnapClient;
        $snapToken = $client->getSnapToken([
            'transaction_details' => [
                'order_id' => 'ORD-SDK-TIMEOUT-1',
                'gross_amount' => 38000,
            ],
        ]);

        $snapCurl = MT_Tests::$lastHttpRequest['curl'] ?? [];

        expect($snapToken)->toBe('sdk-stub-snap-token')
            ->and($snapCurl[CURLOPT_CONNECTTIMEOUT] ?? null)->toBe(10)
            ->and($snapCurl[CURLOPT_TIMEOUT] ?? null)->toBe(30)
            ->and($snapCurl[CURLOPT_HTTPHEADER] ?? [])->toContain('Content-Type: application/json')
            ->and(collect($snapCurl[CURLOPT_HTTPHEADER] ?? [])->contains(
                fn (string $header): bool => str_starts_with($header, 'Authorization: Basic ')
            ))->toBeTrue()
            ->and(Config::$serverKey)->toBe('OUTSIDE-KEY')
            ->and(Config::$isProduction)->toBeTrue()
            ->and(Config::$curlOptions)->toBe([]);

        MT_Tests::$stubHttpResponse = json_encode([
            'status_code' => '200',
            'order_id' => 'ORD-SDK-TIMEOUT-1',
            'gross_amount' => '38000.00',
            'currency' => 'IDR',
            'transaction_status' => 'settlement',
        ]);

        $status = $client->getTransactionStatus('ORD-SDK-TIMEOUT-1');
        $statusCurl = MT_Tests::$lastHttpRequest['curl'] ?? [];

        expect($status['transaction_status'])->toBe('settlement')
            ->and($statusCurl[CURLOPT_CONNECTTIMEOUT] ?? null)->toBe(10)
            ->and($statusCurl[CURLOPT_TIMEOUT] ?? null)->toBe(15)
            ->and(Config::$curlOptions)->toBe([]);
    } finally {
        MT_Tests::reset();
        Config::$serverKey = $previousServerKey;
        Config::$isProduction = $previousIsProduction;
        Config::$isSanitized = $previousIsSanitized;
        Config::$is3ds = $previousIs3ds;
        Config::$curlOptions = $previousCurlOptions;
    }
});

it('MidtransSandboxConfig menerima Sandbox key format lama maupun dashboard terbaru saat is_production false serta menolak Production mode atau Client Key nyasar', function () {
    $originalKey = config('services.midtrans.server_key');
    $originalIsProd = config('services.midtrans.is_production');

    try {
        $validator = new MidtransSandboxConfig;

        config([
            'services.midtrans.server_key' => 'SB-Mid-server-sandbox-demo-123',
            'services.midtrans.is_production' => false,
        ]);
        expect($validator->isProductionFlagEnabled())->toBeFalse()
            ->and($validator->validatedSandboxServerKey())->toBe('SB-Mid-server-sandbox-demo-123');

        // New Midtrans Sandbox Dashboard format (Mid-server-... or generated Server Key)
        config(['services.midtrans.server_key' => 'Mid-server-new-sandbox-demo-123']);
        expect($validator->validatedSandboxServerKey())->toBe('Mid-server-new-sandbox-demo-123');

        config(['services.midtrans.server_key' => 'generated-sandbox-server-key-xyz']);
        expect($validator->validatedSandboxServerKey())->toBe('generated-sandbox-server-key-xyz');

        config([
            'services.midtrans.server_key' => 'SB-Mid-server-sandbox-demo-123',
            'services.midtrans.is_production' => 'false',
        ]);
        expect($validator->isProductionFlagEnabled())->toBeFalse()
            ->and($validator->validatedSandboxServerKey())->toBe('SB-Mid-server-sandbox-demo-123');

        config(['services.midtrans.is_production' => true]);
        expect(fn () => $validator->validatedSandboxServerKey())
            ->toThrow(PaymentGatewayException::class);

        config(['services.midtrans.is_production' => 'true']);
        expect(fn () => $validator->validatedSandboxServerKey())
            ->toThrow(PaymentGatewayException::class);

        // Misplaced Client Key on backend must be rejected without leaking the key
        $misplacedClientKey = 'Mid-client-should-not-be-server-key';
        config([
            'services.midtrans.is_production' => false,
            'services.midtrans.server_key' => $misplacedClientKey,
        ]);
        try {
            $validator->validatedSandboxServerKey();
            $this->fail('Expected PaymentGatewayException for misplaced Client Key.');
        } catch (PaymentGatewayException $e) {
            expect($e->getMessage())->not->toContain($misplacedClientKey);
        }
    } finally {
        config([
            'services.midtrans.server_key' => $originalKey,
            'services.midtrans.is_production' => $originalIsProd,
        ]);
    }
});

it('MidtransSnapClient menolak konfigurasi Production dan Client Key nyasar sebelum memanggil SDK atau mengirim request HTTP', function () {
    $originalKey = config('services.midtrans.server_key');
    $originalIsProd = config('services.midtrans.is_production');

    $client = new class extends MidtransSnapClient
    {
        public int $httpCalls = 0;

        protected function createRawSnapToken(array $params): string
        {
            $this->httpCalls++;

            return 'should-not-be-called';
        }

        protected function fetchRawTransactionStatus(string $midtransOrderId): mixed
        {
            $this->httpCalls++;

            return [];
        }
    };

    try {
        config([
            'services.midtrans.server_key' => 'Mid-server-new-sandbox-demo-123',
            'services.midtrans.is_production' => true,
        ]);

        expect(fn () => $client->getSnapToken(['transaction_details' => ['order_id' => 'ORD-1', 'gross_amount' => 10000]]))
            ->toThrow(PaymentGatewayException::class);
        expect(fn () => $client->getTransactionStatus('ORD-1'))
            ->toThrow(PaymentGatewayException::class);

        config([
            'services.midtrans.server_key' => 'Mid-client-misplaced-key-999',
            'services.midtrans.is_production' => false,
        ]);

        expect(fn () => $client->getSnapToken(['transaction_details' => ['order_id' => 'ORD-1', 'gross_amount' => 10000]]))
            ->toThrow(PaymentGatewayException::class);
        expect(fn () => $client->getTransactionStatus('ORD-1'))
            ->toThrow(PaymentGatewayException::class);

        expect($client->httpCalls)->toBe(0);
    } finally {
        config([
            'services.midtrans.server_key' => $originalKey,
            'services.midtrans.is_production' => $originalIsProd,
        ]);
    }
});

it('MidtransSandboxConfig mendukung signature_key terpisah (opaque atau Mid-server-) serta fallback ke Server Key, sementara API client tetap memakai Server Key', function () {
    $originalKey = config('services.midtrans.server_key');
    $originalSigKey = config('services.midtrans.signature_key');
    $originalIsProd = config('services.midtrans.is_production');

    try {
        $validator = new MidtransSandboxConfig;

        config([
            'services.midtrans.server_key' => 'generated-sandbox-api-key-111',
            'services.midtrans.signature_key' => 'Mid-server-sandbox-signature-222',
            'services.midtrans.is_production' => false,
        ]);

        expect($validator->validatedSandboxServerKey())->toBe('generated-sandbox-api-key-111')
            ->and($validator->validatedSandboxSignatureSecret())->toBe('Mid-server-sandbox-signature-222');

        // Empty signature_key falls back to validatedSandboxServerKey()
        config(['services.midtrans.signature_key' => '   ']);
        expect($validator->validatedSandboxSignatureSecret())->toBe('generated-sandbox-api-key-111');

        // Production mode rejects even when signature_key is set and never leaks secret
        $secret = 'Mid-server-secret-should-not-leak';
        config([
            'services.midtrans.is_production' => true,
            'services.midtrans.signature_key' => $secret,
        ]);
        try {
            $validator->validatedSandboxSignatureSecret();
            $this->fail('Expected PaymentGatewayException when is_production is true.');
        } catch (PaymentGatewayException $e) {
            expect($e->getMessage())->not->toContain($secret);
        }

        // Empty signature_key + misplaced client key rejects
        config([
            'services.midtrans.is_production' => false,
            'services.midtrans.signature_key' => '',
            'services.midtrans.server_key' => 'Mid-client-misplaced-999',
        ]);
        expect(fn () => $validator->validatedSandboxSignatureSecret())
            ->toThrow(PaymentGatewayException::class);

        // Verify MidtransSnapClient still uses Server Key, NOT signature_key, for Status API
        config([
            'services.midtrans.server_key' => 'generated-sandbox-api-key-111',
            'services.midtrans.signature_key' => 'Mid-server-sandbox-signature-222',
            'services.midtrans.is_production' => false,
        ]);

        $client = new class extends MidtransSnapClient
        {
            public ?string $capturedServerKey = null;

            protected function fetchRawTransactionStatus(string $midtransOrderId): mixed
            {
                $this->capturedServerKey = Config::$serverKey;

                return [
                    'status_code' => '200',
                    'order_id' => $midtransOrderId,
                    'gross_amount' => '38000.00',
                    'currency' => 'IDR',
                    'transaction_status' => 'settlement',
                ];
            }
        };

        $client->getTransactionStatus('ORD-API-KEY-CHECK');
        expect($client->capturedServerKey)->toBe('generated-sandbox-api-key-111');
    } finally {
        config([
            'services.midtrans.server_key' => $originalKey,
            'services.midtrans.signature_key' => $originalSigKey,
            'services.midtrans.is_production' => $originalIsProd,
        ]);
    }
});
