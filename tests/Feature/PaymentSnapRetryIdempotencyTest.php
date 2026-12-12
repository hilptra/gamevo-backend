<?php

use App\Enums\PaymentStatus;
use App\Exceptions\PaymentGatewayException;
use App\Exceptions\PaymentInFlightException;
use App\Jobs\ProcessTopUp;
use App\Models\Game;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentWebhookLog;
use App\Models\Product;
use App\Models\User;
use App\Services\Midtrans\MidtransSnapClient;
use App\Services\PaymentReconciliationService;
use App\Services\PaymentService;
use App\Services\PaymentWebhookService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;

function createSnapRetryOrder(User $user, float $price = 45000, string $orderNumber = ''): Order
{
    $game = Game::factory()->create(['requires_server_id' => false]);
    $product = Product::factory()->create(['game_id' => $game->id, 'price' => $price]);

    return Order::create([
        'order_number' => $orderNumber !== '' ? $orderNumber : 'ORD-SNAP-'.uniqid(),
        'user_id' => $user->id,
        'product_id' => $product->id,
        'game_account_id' => '987654321',
        'product_name_snapshot' => $product->name,
        'price_snapshot' => $price,
        'status' => 'pending',
    ]);
}

it('checkout pertama berhasil menyimpan snap token dan checkout berulang memakai token tersimpan', function () {
    $user = User::factory()->create(['name' => 'Raka Pratama', 'email' => 'raka@example.com']);
    $order = createSnapRetryOrder($user, 50000, 'ORD-SNAP-FIRST-1');

    $this->mock(MidtransSnapClient::class, function ($mock) use ($order, $user) {
        $mock->shouldReceive('getSnapToken')
            ->once()
            ->withArgs(fn (array $params): bool => $params['transaction_details']['order_id'] === $order->order_number
                && $params['transaction_details']['gross_amount'] === 50000
                && $params['customer_details']['email'] === $user->email)
            ->andReturn('snap-token-first-001');
    });

    $firstResponse = $this->actingAs($user, 'sanctum')->postJson('/api/payments', [
        'order_id' => $order->id,
    ]);

    $firstResponse->assertStatus(201)
        ->assertJsonPath('data.snap_token', 'snap-token-first-001')
        ->assertJsonPath('data.payment.midtrans_order_id', $order->order_number)
        ->assertJsonPath('data.payment.attempt_number', 1);

    $secondResponse = $this->actingAs($user, 'sanctum')->postJson('/api/payments', [
        'order_id' => $order->id,
    ]);

    $secondResponse->assertStatus(200)
        ->assertJsonPath('data.snap_token', 'snap-token-first-001')
        ->assertJsonPath('data.payment.id', $firstResponse->json('data.payment.id'));

    expect(Payment::where('order_id', $order->id)->count())->toBe(1);
});

it('dua request checkout bersamaan pada order sama tidak memanggil Midtrans dua kali', function () {
    $user = User::factory()->create();
    $order = createSnapRetryOrder($user, 35000, 'ORD-SNAP-CONC-1');
    $secondRequestBlocked = false;

    $this->mock(MidtransSnapClient::class, function ($mock) use ($order, &$secondRequestBlocked) {
        $mock->shouldReceive('getSnapToken')
            ->once()
            ->andReturnUsing(function () use ($order, &$secondRequestBlocked): string {
                try {
                    app(PaymentService::class)->createPayment($order);
                } catch (PaymentInFlightException) {
                    $secondRequestBlocked = true;
                }

                return 'snap-concurrent-winner';
            });
    });

    $result = app(PaymentService::class)->createPayment($order);

    expect($secondRequestBlocked)->toBeTrue()
        ->and($result['snap_token'])->toBe('snap-concurrent-winner')
        ->and($result['reused'])->toBeFalse()
        ->and(Payment::where('order_id', $order->id)->count())->toBe(1);
});

it('definitive failure sebelum snap token terbentuk dapat di-retry pada payment dan order yang sama dengan nominal konsisten', function () {
    $user = User::factory()->create(['name' => 'Bima Sakti', 'email' => 'bima@example.com']);
    $order = createSnapRetryOrder($user, 75000, 'ORD-SNAP-DEF-1');

    $capturedParams = [];

    $this->mock(MidtransSnapClient::class, function ($mock) use (&$capturedParams) {
        $mock->shouldReceive('getSnapToken')
            ->twice()
            ->withArgs(function (array $params) use (&$capturedParams): bool {
                $capturedParams[] = $params;

                return true;
            })
            ->andReturnUsing(function () use (&$capturedParams): string {
                if (count($capturedParams) === 1) {
                    throw new RuntimeException('Midtrans API is returning API error. HTTP status code: 400 Invalid parameter');
                }

                return 'snap-token-retry-ok';
            });
    });

    $failedAttempt = $this->actingAs($user, 'sanctum')->postJson('/api/payments', [
        'order_id' => $order->id,
        'amount' => 100,
    ]);

    $failedAttempt->assertStatus(502);

    $paymentAfterFailure = Payment::where('order_id', $order->id)->first();
    expect($paymentAfterFailure)->not->toBeNull()
        ->and($paymentAfterFailure->status)->toBe(PaymentStatus::FAILED)
        ->and($paymentAfterFailure->provider_status)->toBe('gateway_error')
        ->and($paymentAfterFailure->snap_token)->toBeNull()
        ->and($paymentAfterFailure->midtrans_order_id)->toBe('ORD-SNAP-DEF-1');

    $retryResponse = $this->actingAs($user, 'sanctum')->postJson('/api/payments', [
        'order_id' => $order->id,
        'amount' => 1,
        'gross_amount' => 1,
    ]);

    $retryResponse->assertStatus(201)
        ->assertJsonPath('data.snap_token', 'snap-token-retry-ok')
        ->assertJsonPath('data.payment.id', $paymentAfterFailure->id)
        ->assertJsonPath('data.payment.attempt_number', 1)
        ->assertJsonPath('data.payment.midtrans_order_id', 'ORD-SNAP-DEF-1')
        ->assertJsonPath('data.payment.amount', '75000.00');

    expect(Payment::where('order_id', $order->id)->count())->toBe(1)
        ->and($capturedParams)->toHaveCount(2)
        ->and($capturedParams[0]['transaction_details'])->toBe($capturedParams[1]['transaction_details'])
        ->and($capturedParams[1]['transaction_details']['gross_amount'])->toBe(75000)
        ->and($capturedParams[1]['customer_details']['email'])->toBe('bima@example.com')
        ->and($order->fresh()->order_number)->toBe('ORD-SNAP-DEF-1');
});

it('timeout, connection reset, 5xx, dan crash stale requesting_snap memblokir retry otomatis tanpa membuat transaksi duplikat', function (string $errorMessage, int $code) {
    $user = User::factory()->create();
    $order = createSnapRetryOrder($user, 30000);

    $this->mock(MidtransSnapClient::class, function ($mock) use ($errorMessage, $code) {
        $mock->shouldReceive('getSnapToken')
            ->once()
            ->andThrow(new RuntimeException($errorMessage, $code));
    });

    $this->actingAs($user, 'sanctum')
        ->postJson('/api/payments', ['order_id' => $order->id])
        ->assertStatus(502);

    $payment = Payment::where('order_id', $order->id)->first();
    expect($payment->status)->toBe(PaymentStatus::PENDING)
        ->and($payment->provider_status)->toBe('snap_uncertain')
        ->and($payment->snap_token)->toBeNull();

    $this->actingAs($user, 'sanctum')
        ->postJson('/api/payments', ['order_id' => $order->id])
        ->assertStatus(409);

    expect(Payment::where('order_id', $order->id)->count())->toBe(1);
})->with([
    'curl timeout' => ['cURL error 28: Operation timed out', 28],
    'connection reset' => ['cURL error 56: Recv failure: Connection reset by peer', 56],
    'empty reply' => ['cURL error 52: Empty reply from server', 52],
    'gateway 504' => ['Midtrans API is returning API error. HTTP status code: 504 Gateway Timeout', 504],
    'order_id collision' => ['Midtrans API is returning API error. HTTP status code: 400 transaction_details.order_id sudah digunakan', 400],
]);

it('crash aplikasi setelah request snap dikirim namun sebelum token tersimpan terdeteksi aman saat retry', function () {
    $user = User::factory()->create();
    $order = createSnapRetryOrder($user, 40000, 'ORD-SNAP-CRASH-1');

    $crashedPayment = Payment::create([
        'order_id' => $order->id,
        'attempt_number' => 1,
        'midtrans_order_id' => $order->order_number,
        'snap_token' => null,
        'snap_requested_at' => now()->subMinutes(5),
        'amount' => $order->price_snapshot,
        'status' => PaymentStatus::PENDING,
        'provider_status' => 'requesting_snap',
    ]);

    $this->mock(MidtransSnapClient::class, function ($mock) {
        $mock->shouldNotReceive('getSnapToken');
    });

    $this->actingAs($user, 'sanctum')
        ->postJson('/api/payments', ['order_id' => $order->id])
        ->assertStatus(409);

    expect($crashedPayment->fresh()->status)->toBe(PaymentStatus::PENDING)
        ->and($crashedPayment->fresh()->provider_status)->toBe('snap_uncertain')
        ->and($crashedPayment->fresh()->midtrans_order_id)->toBe($order->order_number)
        ->and(Payment::where('order_id', $order->id)->count())->toBe(1);

    $activeOrder = createSnapRetryOrder($user, 40000, 'ORD-SNAP-ACTIVE-1');
    $activeInFlightPayment = Payment::create([
        'order_id' => $activeOrder->id,
        'attempt_number' => 1,
        'midtrans_order_id' => $activeOrder->order_number,
        'snap_token' => null,
        'snap_requested_at' => now()->subSeconds(10),
        'amount' => $activeOrder->price_snapshot,
        'status' => PaymentStatus::PENDING,
        'provider_status' => 'requesting_snap',
    ]);

    $this->actingAs($user, 'sanctum')
        ->postJson('/api/payments', ['order_id' => $activeOrder->id])
        ->assertStatus(409);

    expect($activeInFlightPayment->fresh()->status)->toBe(PaymentStatus::PENDING)
        ->and($activeInFlightPayment->fresh()->provider_status)->toBe('requesting_snap')
        ->and(Payment::where('order_id', $activeOrder->id)->count())->toBe(1);
});

it('snap token kosong atau whitespace tidak dianggap sukses dan tidak disimpan', function () {
    $user = User::factory()->create();
    $order = createSnapRetryOrder($user, 25000, 'ORD-SNAP-EMPTY-1');

    $this->mock(MidtransSnapClient::class, function ($mock) {
        $mock->shouldReceive('getSnapToken')
            ->once()
            ->andReturn('   ');
    });

    $this->actingAs($user, 'sanctum')
        ->postJson('/api/payments', ['order_id' => $order->id])
        ->assertStatus(502);

    $payment = Payment::where('order_id', $order->id)->first();
    expect($payment->status)->toBe(PaymentStatus::PENDING)
        ->and($payment->provider_status)->toBe('snap_uncertain')
        ->and($payment->snap_token)->toBeNull();

    $this->actingAs($user, 'sanctum')
        ->postJson('/api/payments', ['order_id' => $order->id])
        ->assertStatus(409);

    $rawClient = new class extends MidtransSnapClient
    {
        protected function createRawSnapToken(array $params): string
        {
            return '   ';
        }
    };

    config(['services.midtrans.server_key' => 'SB-Mid-server-test-key']);

    expect(fn () => $rawClient->getSnapToken(['transaction_details' => ['order_id' => 'ORD-1', 'gross_amount' => 10000]]))
        ->toThrow(PaymentGatewayException::class);
});

it('payment yang sudah paid tidak bisa membuat snap token baru', function () {
    $user = User::factory()->create();
    $paidOrder = createSnapRetryOrder($user, 55000, 'ORD-SNAP-PAID-1');
    $paidOrder->update(['status' => 'paid']);

    Payment::create([
        'order_id' => $paidOrder->id,
        'attempt_number' => 1,
        'midtrans_order_id' => $paidOrder->order_number,
        'amount' => $paidOrder->price_snapshot,
        'status' => PaymentStatus::PAID,
        'provider_status' => 'settlement',
        'paid_at' => now(),
    ]);

    $this->mock(MidtransSnapClient::class, function ($mock) {
        $mock->shouldNotReceive('getSnapToken');
    });

    $this->actingAs($user, 'sanctum')
        ->postJson('/api/payments', ['order_id' => $paidOrder->id])
        ->assertStatus(422);
});

it('webhook settlement saat request snap timeout tidak ter-downgrade dan merespons konsisten', function () {
    Queue::fake();
    $user = User::factory()->create();
    $racedOrder = createSnapRetryOrder($user, 60000, 'ORD-SNAP-RACE-TIMEOUT');

    $this->mock(MidtransSnapClient::class, function ($mock) use ($racedOrder) {
        $mock->shouldReceive('getSnapToken')
            ->once()
            ->andReturnUsing(function () use ($racedOrder): string {
                $payload = [
                    'order_id' => $racedOrder->order_number,
                    'status_code' => '200',
                    'gross_amount' => '60000.00',
                    'currency' => 'IDR',
                    'transaction_status' => 'settlement',
                    'transaction_id' => 'midtrans-race-timeout-1',
                    'payment_type' => 'qris',
                ];
                $log = PaymentWebhookLog::create([
                    'midtrans_order_id' => $racedOrder->order_number,
                    'payload' => $payload,
                    'processed' => false,
                ]);

                $outcome = app(PaymentWebhookService::class)->process($payload, $log);
                expect($outcome)->toBe('processed');

                throw new RuntimeException('cURL error 28: Operation timed out');
            });
    });

    $this->actingAs($user, 'sanctum')
        ->postJson('/api/payments', ['order_id' => $racedOrder->id])
        ->assertStatus(422)
        ->assertJsonValidationErrors('order_id');

    $racedPayment = Payment::where('order_id', $racedOrder->id)->first();
    expect($racedPayment->status)->toBe(PaymentStatus::PAID)
        ->and($racedPayment->provider_status)->toBe('settlement')
        ->and($racedPayment->paid_at)->not->toBeNull()
        ->and($racedPayment->snap_token)->toBeNull()
        ->and($racedOrder->fresh()->status)->toBe('paid');
});

it('webhook settlement saat request snap sukses terlambat tidak tertimpa snap token baru', function () {
    Queue::fake();
    $user = User::factory()->create();
    $racedOrder = createSnapRetryOrder($user, 65000, 'ORD-SNAP-RACE-SUCCESS');

    $this->mock(MidtransSnapClient::class, function ($mock) use ($racedOrder) {
        $mock->shouldReceive('getSnapToken')
            ->once()
            ->andReturnUsing(function () use ($racedOrder): string {
                $payload = [
                    'order_id' => $racedOrder->order_number,
                    'status_code' => '200',
                    'gross_amount' => '65000.00',
                    'currency' => 'IDR',
                    'transaction_status' => 'settlement',
                    'transaction_id' => 'midtrans-race-success-1',
                    'payment_type' => 'qris',
                ];
                $log = PaymentWebhookLog::create([
                    'midtrans_order_id' => $racedOrder->order_number,
                    'payload' => $payload,
                    'processed' => false,
                ]);

                $outcome = app(PaymentWebhookService::class)->process($payload, $log);
                expect($outcome)->toBe('processed');

                return 'late-snap-token-should-not-overwrite';
            });
    });

    $this->actingAs($user, 'sanctum')
        ->postJson('/api/payments', ['order_id' => $racedOrder->id])
        ->assertStatus(422)
        ->assertJsonValidationErrors('order_id');

    $racedPayment = Payment::where('order_id', $racedOrder->id)->first();
    expect($racedPayment->status)->toBe(PaymentStatus::PAID)
        ->and($racedPayment->provider_status)->toBe('settlement')
        ->and($racedPayment->paid_at)->not->toBeNull()
        ->and($racedPayment->snap_token)->toBeNull()
        ->and($racedOrder->fresh()->status)->toBe('paid');
});

it('payment expired, cancelled, dan deny Midtrans mengikuti aturan lifecycle attempt baru', function (PaymentStatus $terminalStatus, string $providerStatus, string $orderStatus) {
    $user = User::factory()->create();
    $order = createSnapRetryOrder($user, 42000);
    $order->update(['status' => $orderStatus]);

    $oldPayment = Payment::create([
        'order_id' => $order->id,
        'attempt_number' => 1,
        'midtrans_order_id' => $order->order_number,
        'snap_token' => 'consumed-snap-token',
        'snap_expires_at' => now()->subMinute(),
        'amount' => $order->price_snapshot,
        'status' => $terminalStatus,
        'provider_status' => $providerStatus,
    ]);

    $this->mock(MidtransSnapClient::class, function ($mock) use ($order) {
        $mock->shouldReceive('getSnapToken')
            ->once()
            ->withArgs(fn (array $params): bool => $params['transaction_details']['order_id'] === "{$order->order_number}-2")
            ->andReturn('new-attempt-token-2');
    });

    $response = $this->actingAs($user, 'sanctum')
        ->postJson('/api/payments', ['order_id' => $order->id]);

    $response->assertStatus(201)
        ->assertJsonPath('data.snap_token', 'new-attempt-token-2')
        ->assertJsonPath('data.payment.attempt_number', 2)
        ->assertJsonPath('data.payment.midtrans_order_id', "{$order->order_number}-2");

    expect(Payment::where('order_id', $order->id)->count())->toBe(2)
        ->and($oldPayment->fresh()->status)->toBe($terminalStatus)
        ->and($order->fresh()->status)->toBe('pending');
})->with([
    'expired payment' => [PaymentStatus::EXPIRED, 'expire', 'expired'],
    'cancelled payment' => [PaymentStatus::CANCELLED, 'cancel', 'failed'],
    'midtrans deny payment' => [PaymentStatus::FAILED, 'deny', 'failed'],
]);

it('webhook dan reconciliation tetap kompatibel setelah retry definitive failure dan kondisi snap_uncertain', function () {
    Queue::fake();
    config(['services.midtrans.server_key' => 'SB-Mid-server-test-key']);

    $user = User::factory()->create();
    $order = createSnapRetryOrder($user, 38000, 'ORD-SNAP-WH-1');

    // Simulate definitive failure retry -> success -> webhook settlement
    $calls = 0;
    $this->mock(MidtransSnapClient::class, function ($mock) use (&$calls, $order) {
        $mock->shouldReceive('getSnapToken')
            ->twice()
            ->andReturnUsing(function () use (&$calls): string {
                $calls++;
                if ($calls === 1) {
                    throw new RuntimeException('Midtrans API is returning API error. HTTP status code: 400');
                }

                return 'snap-wh-ready';
            });

        $mock->shouldReceive('getTransactionStatus')
            ->once()
            ->with("{$order->order_number}-UNC")
            ->andReturn([
                'status_code' => '200',
                'order_id' => "{$order->order_number}-UNC",
                'gross_amount' => '38000.00',
                'currency' => 'IDR',
                'transaction_status' => 'expire',
                'transaction_id' => 'midtrans-unc-exp-1',
                'payment_type' => 'qris',
            ]);
    });

    $this->actingAs($user, 'sanctum')
        ->postJson('/api/payments', ['order_id' => $order->id])
        ->assertStatus(502);

    $this->actingAs($user, 'sanctum')
        ->postJson('/api/payments', ['order_id' => $order->id])
        ->assertStatus(201)
        ->assertJsonPath('data.payment.midtrans_order_id', 'ORD-SNAP-WH-1');

    $signature = hash('sha512', 'ORD-SNAP-WH-120038000.00SB-Mid-server-test-key');

    $this->postJson('/api/webhooks/payment', [
        'order_id' => 'ORD-SNAP-WH-1',
        'status_code' => '200',
        'gross_amount' => '38000.00',
        'currency' => 'IDR',
        'transaction_status' => 'settlement',
        'transaction_id' => 'midtrans-tx-wh-1',
        'payment_type' => 'qris',
        'signature_key' => $signature,
    ])->assertStatus(200);

    expect($order->fresh()->status)->toBe('paid')
        ->and(Payment::where('order_id', $order->id)->first()->status)->toBe(PaymentStatus::PAID);

    Queue::assertPushed(ProcessTopUp::class, 1);

    // Simulate snap_uncertain resolved via PaymentReconciliationService
    $uncertainOrder = createSnapRetryOrder($user, 38000, "{$order->order_number}-UNC");
    $uncertainPayment = Payment::create([
        'order_id' => $uncertainOrder->id,
        'attempt_number' => 1,
        'midtrans_order_id' => $uncertainOrder->order_number,
        'snap_token' => null,
        'snap_requested_at' => now()->subMinutes(5),
        'amount' => $uncertainOrder->price_snapshot,
        'status' => PaymentStatus::PENDING,
        'provider_status' => 'snap_uncertain',
    ]);

    $reconcileResult = app(PaymentReconciliationService::class)->reconcile(paymentId: $uncertainPayment->id);

    expect($reconcileResult['outcome'])->toBe('processed')
        ->and($uncertainPayment->fresh()->status)->toBe(PaymentStatus::EXPIRED)
        ->and($uncertainOrder->fresh()->status)->toBe('expired');
});

it('snap token belum kedaluwarsa saat snap_expires_at lebih besar dari now() dapat digunakan kembali', function () {
    $frozenNow = Carbon::create(2026, 12, 12, 15, 0, 0);
    Carbon::setTestNow($frozenNow);

    try {
        $user = User::factory()->create();
        $order = createSnapRetryOrder($user, 45000, 'ORD-SNAP-BOUND-VALID');

        $payment = Payment::create([
            'order_id' => $order->id,
            'attempt_number' => 1,
            'midtrans_order_id' => $order->order_number,
            'snap_token' => 'still-valid-token',
            'snap_expires_at' => $frozenNow->copy()->addSecond(),
            'amount' => $order->price_snapshot,
            'status' => PaymentStatus::PENDING,
            'provider_status' => 'pending',
        ]);

        expect($payment->hasValidSnapToken())->toBeTrue()
            ->and($payment->isSnapTokenExpired())->toBeFalse();

        $this->mock(MidtransSnapClient::class, function ($mock) {
            $mock->shouldNotReceive('getSnapToken');
        });

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/payments', ['order_id' => $order->id])
            ->assertStatus(200)
            ->assertJsonPath('data.snap_token', 'still-valid-token');

        expect(Payment::where('order_id', $order->id)->count())->toBe(1);
    } finally {
        Carbon::setTestNow();
    }
});

it('batas kedaluwarsa snap_expires_at inklusif pada == now() sehingga memicu attempt baru bukan 409 snap_uncertain', function () {
    $frozenNow = Carbon::create(2026, 12, 12, 15, 0, 0);
    Carbon::setTestNow($frozenNow);

    try {
        $user = User::factory()->create();

        $pastOrder = createSnapRetryOrder($user, 45000, 'ORD-SNAP-BOUND-PAST');
        $pastPayment = Payment::create([
            'order_id' => $pastOrder->id,
            'attempt_number' => 1,
            'midtrans_order_id' => $pastOrder->order_number,
            'snap_token' => 'past-token',
            'snap_expires_at' => $frozenNow->copy()->subSecond(),
            'amount' => $pastOrder->price_snapshot,
            'status' => PaymentStatus::PENDING,
            'provider_status' => 'pending',
        ]);

        expect($pastPayment->hasValidSnapToken())->toBeFalse()
            ->and($pastPayment->isSnapTokenExpired())->toBeTrue();

        $exactOrder = createSnapRetryOrder($user, 45000, 'ORD-SNAP-BOUND-EXACT');
        $exactPayment = Payment::create([
            'order_id' => $exactOrder->id,
            'attempt_number' => 1,
            'midtrans_order_id' => $exactOrder->order_number,
            'snap_token' => 'exact-boundary-token',
            'snap_expires_at' => $frozenNow->copy(),
            'amount' => $exactOrder->price_snapshot,
            'status' => PaymentStatus::PENDING,
            'provider_status' => 'pending',
        ]);

        expect($exactPayment->hasValidSnapToken())->toBeFalse()
            ->and($exactPayment->isSnapTokenExpired())->toBeTrue();

        $this->mock(MidtransSnapClient::class, function ($mock) use ($exactOrder) {
            $mock->shouldReceive('getSnapToken')
                ->once()
                ->withArgs(fn (array $params): bool => $params['transaction_details']['order_id'] === "{$exactOrder->order_number}-2")
                ->andReturn('fresh-after-exact-expiry');
        });

        $response = $this->actingAs($user, 'sanctum')
            ->postJson('/api/payments', ['order_id' => $exactOrder->id]);

        $response->assertStatus(201)
            ->assertJsonPath('data.snap_token', 'fresh-after-exact-expiry')
            ->assertJsonPath('data.payment.attempt_number', 2)
            ->assertJsonPath('data.payment.midtrans_order_id', "{$exactOrder->order_number}-2");

        expect($exactPayment->fresh()->status)->toBe(PaymentStatus::EXPIRED)
            ->and($exactPayment->fresh()->provider_status)->toBe('pending')
            ->and(Payment::where('order_id', $exactOrder->id)->count())->toBe(2);
    } finally {
        Carbon::setTestNow();
    }
});
