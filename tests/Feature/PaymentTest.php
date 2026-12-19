<?php

use App\Enums\PaymentStatus;
use App\Exceptions\PaymentInFlightException;
use App\Models\Game;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\User;
use App\Services\Midtrans\MidtransSnapClient;
use App\Services\PaymentService;

function createPendingOrder(User $user, float $price = 20000): Order
{
    $game = Game::factory()->create(['requires_server_id' => false]);
    $product = Product::factory()->create(['game_id' => $game->id, 'price' => $price]);

    return Order::create([
        'order_number' => 'ORD-PAY-'.uniqid(),
        'user_id' => $user->id,
        'product_id' => $product->id,
        'game_account_id' => '123456789',
        'product_name_snapshot' => $product->name,
        'price_snapshot' => $price,
        'status' => 'pending',
    ]);
}

it('membuat pembayaran valid dan menyimpan snap token serta expiry', function () {
    $user = User::factory()->create();
    $order = createPendingOrder($user, 25000);

    $this->mock(MidtransSnapClient::class, function ($mock) {
        $mock->shouldReceive('getSnapToken')
            ->once()
            ->withArgs(fn (array $params) => $params['transaction_details']['gross_amount'] === 25000)
            ->andReturn('snap-token-123');
    });

    $response = $this->actingAs($user, 'sanctum')->postJson('/api/payments', [
        'order_id' => $order->id,
    ]);

    $response->assertStatus(201)
        ->assertJsonPath('data.snap_token', 'snap-token-123')
        ->assertJsonPath('data.payment.status', 'pending')
        ->assertJsonPath('data.payment.attempt_number', 1);

    $payment = Payment::where('order_id', $order->id)->first();
    expect($payment)->not->toBeNull();
    expect($payment->snap_token)->toBe('snap-token-123');
    expect($payment->snap_expires_at)->not->toBeNull();
    expect($payment->snap_requested_at)->not->toBeNull();
    expect($payment->provider_status)->toBe('pending');
});

it('menolak request pembayaran tanpa autentikasi', function () {
    $user = User::factory()->create();
    $order = createPendingOrder($user);

    $this->postJson('/api/payments', ['order_id' => $order->id])
        ->assertStatus(401);
});

it('menolak pembayaran untuk order milik user lain', function () {
    $owner = User::factory()->create();
    $other = User::factory()->create();
    $order = createPendingOrder($owner);

    $this->actingAs($other, 'sanctum')
        ->postJson('/api/payments', ['order_id' => $order->id])
        ->assertStatus(403);
});

it('selalu menghitung nominal pembayaran dari server-side order snapshot', function () {
    $user = User::factory()->create();
    $order = createPendingOrder($user, 50000);

    $this->mock(MidtransSnapClient::class, function ($mock) {
        $mock->shouldReceive('getSnapToken')
            ->once()
            ->withArgs(fn (array $params) => $params['transaction_details']['gross_amount'] === 50000)
            ->andReturn('snap-server-amount');
    });

    $response = $this->actingAs($user, 'sanctum')->postJson('/api/payments', [
        'order_id' => $order->id,
        'amount' => 1,
        'gross_amount' => 1,
    ]);

    $response->assertStatus(201)
        ->assertJsonPath('data.payment.amount', '50000.00');
});

it('menggunakan kembali snap token yang masih valid untuk pembayaran pending', function () {
    $user = User::factory()->create();
    $order = createPendingOrder($user);

    Payment::create([
        'order_id' => $order->id,
        'attempt_number' => 1,
        'midtrans_order_id' => $order->order_number,
        'snap_token' => 'existing-valid-token',
        'snap_expires_at' => now()->addHours(12),
        'amount' => $order->price_snapshot,
        'status' => PaymentStatus::PENDING,
    ]);

    $this->mock(MidtransSnapClient::class, function ($mock) {
        $mock->shouldNotReceive('getSnapToken');
    });

    $response = $this->actingAs($user, 'sanctum')->postJson('/api/payments', [
        'order_id' => $order->id,
    ]);

    $response->assertStatus(200)
        ->assertJsonPath('data.snap_token', 'existing-valid-token');

    expect(Payment::where('order_id', $order->id)->count())->toBe(1);
});

it('mengembalikan 409 dan tidak membuat attempt baru ketika snap token masih dalam proses pembuatan', function () {
    $user = User::factory()->create();
    $order = createPendingOrder($user);

    $inFlightPayment = Payment::create([
        'order_id' => $order->id,
        'attempt_number' => 1,
        'midtrans_order_id' => $order->order_number,
        'snap_token' => null,
        'snap_requested_at' => now(),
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

    expect(Payment::where('order_id', $order->id)->count())->toBe(1);
    expect($inFlightPayment->fresh()->status)->toBe(PaymentStatus::PENDING);
});

it('request bersamaan saat Midtrans sedang dipanggil ditolak dengan 409 tanpa menimpa payment pertama', function () {
    $user = User::factory()->create();
    $order = createPendingOrder($user);

    $concurrentExceptionCaught = false;

    $this->mock(MidtransSnapClient::class, function ($mock) use ($order, &$concurrentExceptionCaught) {
        $mock->shouldReceive('getSnapToken')
            ->once()
            ->andReturnUsing(function () use ($order, &$concurrentExceptionCaught) {
                try {
                    app(PaymentService::class)->createPayment($order);
                } catch (PaymentInFlightException) {
                    $concurrentExceptionCaught = true;
                }

                return 'snap-first-wins';
            });
    });

    $result = app(PaymentService::class)->createPayment($order);

    expect($concurrentExceptionCaught)->toBeTrue();
    expect($result['snap_token'])->toBe('snap-first-wins');
    expect($result['payment']->status)->toBe(PaymentStatus::PENDING);
    expect(Payment::where('order_id', $order->id)->count())->toBe(1);
});

it('mengganti snap token yang benar-benar expired dengan attempt baru tanpa menimpa histori', function () {
    $user = User::factory()->create();
    $order = createPendingOrder($user);

    $expiredSnapPayment = Payment::create([
        'order_id' => $order->id,
        'attempt_number' => 1,
        'midtrans_order_id' => $order->order_number,
        'snap_token' => 'old-expired-token',
        'snap_requested_at' => now()->subHours(25),
        'snap_expires_at' => now()->subHour(),
        'amount' => $order->price_snapshot,
        'status' => PaymentStatus::PENDING,
        'provider_status' => 'pending',
    ]);

    $this->mock(MidtransSnapClient::class, function ($mock) use ($order) {
        $mock->shouldReceive('getSnapToken')
            ->once()
            ->withArgs(fn (array $params) => $params['transaction_details']['order_id'] === "{$order->order_number}-2")
            ->andReturn('new-fresh-token');
    });

    $response = $this->actingAs($user, 'sanctum')->postJson('/api/payments', [
        'order_id' => $order->id,
    ]);

    $response->assertStatus(201)
        ->assertJsonPath('data.snap_token', 'new-fresh-token')
        ->assertJsonPath('data.payment.attempt_number', 2);

    expect($expiredSnapPayment->fresh()->status)->toBe(PaymentStatus::EXPIRED);
    expect(Payment::where('order_id', $order->id)->count())->toBe(2);
});

it('mencegah pembuatan pembayaran duplikat untuk order yang sudah dibayar', function () {
    $user = User::factory()->create();
    $order = createPendingOrder($user);
    $order->update(['status' => 'paid']);

    Payment::create([
        'order_id' => $order->id,
        'attempt_number' => 1,
        'midtrans_order_id' => $order->order_number,
        'amount' => $order->price_snapshot,
        'status' => PaymentStatus::PAID,
    ]);

    $this->mock(MidtransSnapClient::class, function ($mock) {
        $mock->shouldNotReceive('getSnapToken');
    });

    $this->actingAs($user, 'sanctum')
        ->postJson('/api/payments', ['order_id' => $order->id])
        ->assertStatus(422);
});

it('mendukung retry pembayaran ketika attempt sebelumnya expired tanpa menimpa histori', function () {
    $user = User::factory()->create();
    $order = createPendingOrder($user);
    $order->update(['status' => 'expired']);

    $expiredPayment = Payment::create([
        'order_id' => $order->id,
        'attempt_number' => 1,
        'midtrans_order_id' => $order->order_number,
        'snap_token' => 'old-expired-token',
        'snap_expires_at' => now()->subHour(),
        'amount' => $order->price_snapshot,
        'status' => PaymentStatus::EXPIRED,
        'provider_status' => 'expire',
    ]);

    $this->mock(MidtransSnapClient::class, function ($mock) use ($order) {
        $mock->shouldReceive('getSnapToken')
            ->once()
            ->withArgs(fn (array $params) => $params['transaction_details']['order_id'] === "{$order->order_number}-2")
            ->andReturn('new-retry-token');
    });

    $response = $this->actingAs($user, 'sanctum')->postJson('/api/payments', [
        'order_id' => $order->id,
    ]);

    $response->assertStatus(201)
        ->assertJsonPath('data.snap_token', 'new-retry-token')
        ->assertJsonPath('data.payment.attempt_number', 2)
        ->assertJsonPath('data.payment.midtrans_order_id', "{$order->order_number}-2");

    expect(Payment::where('order_id', $order->id)->count())->toBe(2);
    expect($expiredPayment->fresh()->status)->toBe(PaymentStatus::EXPIRED);
    expect($order->fresh()->status)->toBe('pending');
});

it('timeout Midtrans menandai snap_uncertain dan mencegah pembuatan attempt baru secara membabi buta', function () {
    $user = User::factory()->create();
    $order = createPendingOrder($user);

    $this->mock(MidtransSnapClient::class, function ($mock) {
        $mock->shouldReceive('getSnapToken')
            ->once()
            ->andThrow(new RuntimeException('cURL error 28: Operation timed out'));
    });

    $this->actingAs($user, 'sanctum')
        ->postJson('/api/payments', ['order_id' => $order->id])
        ->assertStatus(502);

    $payment = Payment::where('order_id', $order->id)->first();
    expect($payment->status)->toBe(PaymentStatus::PENDING);
    expect($payment->provider_status)->toBe('snap_uncertain');

    // Subsequent call must NOT create a second attempt blindly
    $this->actingAs($user, 'sanctum')
        ->postJson('/api/payments', ['order_id' => $order->id])
        ->assertStatus(409);

    expect(Payment::where('order_id', $order->id)->count())->toBe(1);
});

it('menangani kegagalan Midtrans SDK secara aman tanpa membocorkan error internal', function () {
    $user = User::factory()->create();
    $order = createPendingOrder($user);

    $this->mock(MidtransSnapClient::class, function ($mock) {
        $mock->shouldReceive('getSnapToken')
            ->once()
            ->andThrow(new RuntimeException('Midtrans internal error with secret SB-Mid-server-XYZ'));
    });

    $response = $this->actingAs($user, 'sanctum')->postJson('/api/payments', [
        'order_id' => $order->id,
    ]);

    $response->assertStatus(502)
        ->assertJsonMissing(['SB-Mid-server-XYZ']);

    expect($response->json('message'))->not->toContain('SB-Mid-server-XYZ');

    $payment = Payment::where('order_id', $order->id)->first();
    expect($payment->status)->toBe(PaymentStatus::FAILED);
});

it('menolak manipulasi order_id negatif, non-numeric, atau tidak ditemukan dengan 422', function () {
    $user = User::factory()->create();

    $this->actingAs($user, 'sanctum')
        ->postJson('/api/payments', ['order_id' => -1])
        ->assertStatus(422)
        ->assertJsonValidationErrors('order_id');

    $this->actingAs($user, 'sanctum')
        ->postJson('/api/payments', ['order_id' => 'abc'])
        ->assertStatus(422)
        ->assertJsonValidationErrors('order_id');

    $this->actingAs($user, 'sanctum')
        ->postJson('/api/payments', ['order_id' => 999999])
        ->assertStatus(422)
        ->assertJsonValidationErrors('order_id');
});

it('menolak pembuatan payment baru pada order berstatus failed atau pending yang memiliki riwayat payment REFUNDED', function (string $orderStatus) {
    $user = User::factory()->create();
    $order = createPendingOrder($user, 45000);
    $order->update(['status' => $orderStatus]);

    $refundedPayment = Payment::create([
        'order_id' => $order->id,
        'attempt_number' => 1,
        'midtrans_order_id' => $order->order_number,
        'snap_token' => 'refunded-snap-token',
        'amount' => $order->price_snapshot,
        'status' => PaymentStatus::REFUNDED,
        'provider_status' => 'refund',
        'paid_at' => now()->subHour(),
    ]);

    $this->mock(MidtransSnapClient::class, function ($mock) {
        $mock->shouldNotReceive('getSnapToken');
    });

    $this->actingAs($user, 'sanctum')
        ->postJson('/api/payments', ['order_id' => $order->id])
        ->assertStatus(422)
        ->assertJsonPath(
            'errors.order_id.0',
            'Order ini sudah di-refund dan tidak dapat dibayar ulang. Silakan buat pesanan baru.'
        );

    expect(Payment::where('order_id', $order->id)->count())->toBe(1)
        ->and($refundedPayment->fresh()->status)->toBe(PaymentStatus::REFUNDED)
        ->and($order->fresh()->status)->toBe($orderStatus);
})->with([
    'failed order after refund' => ['failed'],
    'pending order with refunded payment' => ['pending'],
]);

it('tetap mengizinkan retry pembayaran untuk order failed yang tidak memiliki riwayat payment REFUNDED', function () {
    $user = User::factory()->create();
    $order = createPendingOrder($user, 45000);
    $order->update(['status' => 'failed']);

    $failedPayment = Payment::create([
        'order_id' => $order->id,
        'attempt_number' => 1,
        'midtrans_order_id' => $order->order_number,
        'snap_token' => 'consumed-token-1',
        'amount' => $order->price_snapshot,
        'status' => PaymentStatus::FAILED,
        'provider_status' => 'deny',
    ]);

    $this->mock(MidtransSnapClient::class, function ($mock) use ($order) {
        $mock->shouldReceive('getSnapToken')
            ->once()
            ->withArgs(fn (array $params): bool => $params['transaction_details']['order_id'] === "{$order->order_number}-2")
            ->andReturn('retry-non-refunded-token');
    });

    $this->actingAs($user, 'sanctum')
        ->postJson('/api/payments', ['order_id' => $order->id])
        ->assertStatus(201)
        ->assertJsonPath('data.snap_token', 'retry-non-refunded-token')
        ->assertJsonPath('data.payment.attempt_number', 2);

    expect(Payment::where('order_id', $order->id)->count())->toBe(2)
        ->and($failedPayment->fresh()->status)->toBe(PaymentStatus::FAILED)
        ->and($order->fresh()->status)->toBe('pending');
});
