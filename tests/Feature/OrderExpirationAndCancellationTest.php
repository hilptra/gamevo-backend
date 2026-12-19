<?php

use App\Enums\PaymentStatus;
use App\Exceptions\OrderCancellationException;
use App\Jobs\ProcessTopUp;
use App\Models\Game;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentWebhookLog;
use App\Models\Product;
use App\Models\TopUpTransaction;
use App\Models\User;
use App\Services\Midtrans\MidtransSnapClient;
use App\Services\OrderService;
use App\Services\PaymentReconciliationService;
use App\Services\PaymentService;
use App\Services\PaymentWebhookService;
use App\Services\TopUp\TopUpProviderInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;

function makePhase108Product(float $price = 25000): Product
{
    $game = Game::factory()->create([
        'is_active' => true,
        'requires_server_id' => false,
    ]);

    return Product::factory()->create([
        'game_id' => $game->id,
        'price' => $price,
        'is_active' => true,
    ]);
}

function makePhase108Order(
    User $user,
    Product $product,
    array $overrides = []
): Order {
    return Order::create(array_merge([
        'order_number' => 'ORD-108-'.uniqid(),
        'user_id' => $user->id,
        'product_id' => $product->id,
        'game_account_id' => '123456789',
        'product_name_snapshot' => $product->name,
        'price_snapshot' => $product->price,
        'status' => 'pending',
        'expires_at' => now()->addMinutes(15),
    ], $overrides));
}

afterEach(function (): void {
    Carbon::setTestNow();
});

it('memberikan batas waktu expires_at sesuai ORDER_PAYMENT_EXPIRY_MINUTES pada order baru dan menampilkannya di API', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-18 15:00:00', config('app.timezone')));

    $user = User::factory()->create();
    $product = makePhase108Product();

    config(['orders.payment_expiry_minutes' => 15]);
    $defaultRes = $this->actingAs($user, 'sanctum')
        ->postJson('/api/orders', [
            'product_id' => $product->id,
            'game_account_id' => '123456789',
        ])
        ->assertStatus(201);

    $defaultOrder = Order::findOrFail((int) $defaultRes->json('data.id'));
    expect($defaultOrder->expires_at?->equalTo(now()->addMinutes(15)))->toBeTrue()
        ->and($defaultRes->json('data.expires_at'))->toBe($defaultOrder->expires_at?->toIso8601String())
        ->and($defaultRes->json('data.can_cancel'))->toBeTrue()
        ->and($defaultRes->json('data.cancelled_at'))->toBeNull()
        ->and($defaultRes->json('data.cancellation_reason'))->toBeNull();

    config(['orders.payment_expiry_minutes' => 30]);
    $customRes = $this->actingAs($user, 'sanctum')
        ->postJson('/api/orders', [
            'product_id' => $product->id,
            'game_account_id' => '987654321',
        ])
        ->assertStatus(201);

    $customOrder = Order::findOrFail((int) $customRes->json('data.id'));
    expect($customOrder->expires_at?->equalTo(now()->addMinutes(30)))->toBeTrue();
});

it('membiarkan order yang belum melewati batas waktu tetap pending saat orders:expire-unpaid dijalankan', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-18 15:00:00', config('app.timezone')));

    $user = User::factory()->create();
    $product = makePhase108Product();
    $order = makePhase108Order($user, $product, [
        'expires_at' => now()->addMinutes(5),
    ]);
    $payment = Payment::create([
        'order_id' => $order->id,
        'attempt_number' => 1,
        'midtrans_order_id' => $order->order_number,
        'snap_token' => 'active-snap-token',
        'snap_expires_at' => now()->addMinutes(5),
        'amount' => $product->price,
        'status' => PaymentStatus::PENDING,
        'provider_status' => 'pending',
    ]);

    $this->artisan('orders:expire-unpaid')
        ->expectsOutputToContain('scanned=0 expired=0 skipped=0')
        ->assertExitCode(0);

    expect($order->fresh()->status)->toBe('pending')
        ->and($order->fresh()->cancelled_at)->toBeNull()
        ->and($payment->fresh()->status)->toBe(PaymentStatus::PENDING);
});

it('mengkedaluwarsakan order belum dibayar yang melewati deadline dan command bersifat idempotent saat diulang', function () {
    $now = Carbon::parse('2026-12-18 15:30:00', config('app.timezone'));
    Carbon::setTestNow($now);

    $user = User::factory()->create();
    $product = makePhase108Product();
    $expiredOrder = makePhase108Order($user, $product, [
        'expires_at' => $now->copy()->subSecond(),
    ]);
    $pendingPayment = Payment::create([
        'order_id' => $expiredOrder->id,
        'attempt_number' => 1,
        'midtrans_order_id' => $expiredOrder->order_number,
        'snap_token' => 'expired-snap-token',
        'snap_expires_at' => $now->copy()->subSecond(),
        'snap_session_expires_at' => $now->copy()->subMinutes(3),
        'amount' => $product->price,
        'status' => PaymentStatus::PENDING,
        'provider_status' => 'pending',
    ]);

    $this->artisan('orders:expire-unpaid', ['--batch-size' => 1])
        ->expectsOutputToContain('scanned=1 expired=1 skipped=0')
        ->assertExitCode(0);

    $freshOrder = $expiredOrder->fresh();
    expect($freshOrder->status)->toBe('expired')
        ->and($freshOrder->cancellation_reason)->toBe(Order::CANCELLATION_REASON_PAYMENT_EXPIRED)
        ->and($freshOrder->cancelled_at)->not->toBeNull()
        ->and($pendingPayment->fresh()->status)->toBe(PaymentStatus::EXPIRED)
        ->and($pendingPayment->fresh()->provider_status)->toBe('order_expired');

    $firstCancelledAt = $freshOrder->cancelled_at;

    // Repeated execution 2 minutes later produces zero duplicate mutations.
    Carbon::setTestNow($now->copy()->addMinutes(2));
    $this->artisan('orders:expire-unpaid')
        ->expectsOutputToContain('scanned=0 expired=0 skipped=0')
        ->assertExitCode(0);

    expect($expiredOrder->fresh()->status)->toBe('expired')
        ->and($expiredOrder->fresh()->cancelled_at?->equalTo($firstCancelledAt))->toBeTrue()
        ->and($expiredOrder->fresh()->cancellation_reason)->toBe(Order::CANCELLATION_REASON_PAYMENT_EXPIRED);
});

it('mengizinkan pemilik order membatalkan order pending tanpa sesi Snap aktif secara idempotent', function () {
    $owner = User::factory()->create();
    $product = makePhase108Product();
    $order = makePhase108Order($owner, $product, [
        'expires_at' => now()->addMinutes(10),
    ]);

    $firstResponse = $this->actingAs($owner, 'sanctum')
        ->postJson("/api/orders/{$order->id}/cancel")
        ->assertStatus(200)
        ->assertJsonPath('data.status', 'cancelled')
        ->assertJsonPath('data.payment_status', null)
        ->assertJsonPath('data.cancellation_reason', Order::CANCELLATION_REASON_CUSTOMER_CANCELLED)
        ->assertJsonPath('data.can_cancel', false);

    $cancelledAt = $order->fresh()->cancelled_at;
    expect($cancelledAt)->not->toBeNull()
        ->and($firstResponse->json('data.cancelled_at'))->toBe($cancelledAt->toIso8601String());

    // Repeated manual cancel returns 200 idempotently without modifying timestamps.
    $this->actingAs($owner, 'sanctum')
        ->postJson("/api/orders/{$order->id}/cancel")
        ->assertStatus(200)
        ->assertJsonPath('data.status', 'cancelled')
        ->assertJsonPath('data.cancelled_at', $cancelledAt->toIso8601String());

    // Eligible FAILED gateway_error payment without Snap token is also cancellable.
    $failedOrder = makePhase108Order($owner, $product, [
        'expires_at' => now()->addMinutes(10),
    ]);
    $failedPayment = Payment::create([
        'order_id' => $failedOrder->id,
        'attempt_number' => 1,
        'midtrans_order_id' => $failedOrder->order_number,
        'snap_token' => null,
        'amount' => $product->price,
        'status' => PaymentStatus::FAILED,
        'provider_status' => 'gateway_error',
    ]);

    $this->actingAs($owner, 'sanctum')
        ->postJson("/api/orders/{$failedOrder->id}/cancel")
        ->assertStatus(200)
        ->assertJsonPath('data.status', 'cancelled')
        ->assertJsonPath('data.cancellation_reason', Order::CANCELLATION_REASON_CUSTOMER_CANCELLED);

    expect($failedPayment->fresh()->status)->toBe(PaymentStatus::FAILED);
});

it('menolak pembatalan oleh user lain atau guest', function () {
    $owner = User::factory()->create();
    $otherUser = User::factory()->create();
    $product = makePhase108Product();
    $order = makePhase108Order($owner, $product);

    $this->postJson("/api/orders/{$order->id}/cancel")
        ->assertStatus(401);

    $this->actingAs($otherUser, 'sanctum')
        ->postJson("/api/orders/{$order->id}/cancel")
        ->assertStatus(403);

    expect($order->fresh()->status)->toBe('pending')
        ->and($order->fresh()->cancelled_at)->toBeNull();
});

it('menolak pembatalan maupun kedaluwarsa otomatis pada order yang sudah paid atau refunded', function () {
    $user = User::factory()->create();
    $product = makePhase108Product();

    // Paid order (even if expires_at somehow lapsed)
    $paidOrder = makePhase108Order($user, $product, [
        'status' => 'paid',
        'expires_at' => now()->subMinute(),
    ]);
    $paidPayment = Payment::create([
        'order_id' => $paidOrder->id,
        'attempt_number' => 1,
        'midtrans_order_id' => $paidOrder->order_number,
        'amount' => $product->price,
        'status' => PaymentStatus::PAID,
        'paid_at' => now()->subMinutes(2),
    ]);

    $this->actingAs($user, 'sanctum')
        ->postJson("/api/orders/{$paidOrder->id}/cancel")
        ->assertStatus(409);

    // Order still marked pending in stale state, but Payment is PAID -> must NOT be cancelled or expired.
    $stalePendingWithPaidPayment = makePhase108Order($user, $product, [
        'status' => 'pending',
        'expires_at' => now()->subMinute(),
    ]);
    Payment::create([
        'order_id' => $stalePendingWithPaidPayment->id,
        'attempt_number' => 1,
        'midtrans_order_id' => $stalePendingWithPaidPayment->order_number,
        'amount' => $product->price,
        'status' => PaymentStatus::PAID,
        'paid_at' => now()->subMinutes(2),
    ]);

    $this->actingAs($user, 'sanctum')
        ->postJson("/api/orders/{$stalePendingWithPaidPayment->id}/cancel")
        ->assertStatus(409);

    $this->artisan('orders:expire-unpaid')->assertExitCode(0);

    expect($paidOrder->fresh()->status)->toBe('paid')
        ->and($paidPayment->fresh()->status)->toBe(PaymentStatus::PAID)
        ->and($stalePendingWithPaidPayment->fresh()->status)->toBe('pending');
});

it('tidak membatalkan atau mengkedaluwarsakan payment dalam status uncertain, in-flight, challenged, atau sudah disubmit ke Midtrans', function (string $scenario, array $paymentAttributes) {
    $user = User::factory()->create();
    $product = makePhase108Product();
    $order = makePhase108Order($user, $product, [
        'expires_at' => now()->addMinutes(10),
    ]);

    Payment::create(array_merge([
        'order_id' => $order->id,
        'attempt_number' => 1,
        'midtrans_order_id' => $order->order_number,
        'amount' => $product->price,
        'status' => PaymentStatus::PENDING,
    ], $paymentAttributes));

    $detail = $this->actingAs($user, 'sanctum')
        ->getJson("/api/orders/{$order->id}")
        ->assertOk();
    expect($detail->json('data.can_cancel'))->toBeFalse();

    $this->actingAs($user, 'sanctum')
        ->postJson("/api/orders/{$order->id}/cancel")
        ->assertStatus(409);

    // Move order past expiration deadline -> automatic expiration must ALSO skip it!
    $order->update(['expires_at' => now()->subMinute()]);
    $this->artisan('orders:expire-unpaid')->assertExitCode(0);

    expect($order->fresh()->status)->toBe('pending')
        ->and($order->fresh()->cancelled_at)->toBeNull();
})->with([
    'snap_uncertain' => ['snap_uncertain', ['provider_status' => 'snap_uncertain', 'snap_token' => null]],
    'requesting_snap in flight' => ['requesting_snap', ['provider_status' => 'requesting_snap', 'snap_requested_at' => '2026-12-18 15:00:00', 'snap_token' => null]],
    'challenged payment' => ['challenged', ['status' => PaymentStatus::CHALLENGED, 'provider_status' => 'capture', 'fraud_status' => 'challenge']],
    'midtrans transaction started' => ['submitted_tx', ['snap_token' => 'tok-123', 'midtrans_transaction_id' => 'mid-tx-999', 'provider_status' => 'pending']],
    'midtrans authorize' => ['authorize', ['snap_token' => 'tok-123', 'provider_status' => 'authorize']],
]);

it('menolak pembatalan maupun kedaluwarsa otomatis bila fulfillment top-up sudah dimulai atau tercatat', function () {
    $user = User::factory()->create();
    $product = makePhase108Product();
    $order = makePhase108Order($user, $product, [
        'expires_at' => now()->addMinutes(5),
    ]);

    TopUpTransaction::create([
        'order_id' => $order->id,
        'provider' => 'mock',
        'idempotency_key' => "TOPUP-{$order->order_number}",
        'status' => 'in_flight',
        'attempt_count' => 1,
        'submitted_at' => now(),
    ]);

    $this->actingAs($user, 'sanctum')
        ->getJson("/api/orders/{$order->id}")
        ->assertOk()
        ->assertJsonPath('data.can_cancel', false);

    $this->actingAs($user, 'sanctum')
        ->postJson("/api/orders/{$order->id}/cancel")
        ->assertStatus(409);

    $order->update(['expires_at' => now()->subMinute()]);
    $this->artisan('orders:expire-unpaid')->assertExitCode(0);

    expect($order->fresh()->status)->toBe('pending');
});

it('menjaga race condition antara webhook Midtrans settlement dengan expiration dan manual cancellation', function () {
    Queue::fake();
    $user = User::factory()->create();
    $product = makePhase108Product(30000);
    $webhookService = app(PaymentWebhookService::class);

    // Case A: Settlement webhook wins before expiration command runs -> expiration skips order.
    $orderA = makePhase108Order($user, $product, [
        'order_number' => 'ORD-RACE-WH-FIRST',
        'expires_at' => now()->subSecond(),
    ]);
    $paymentA = Payment::create([
        'order_id' => $orderA->id,
        'attempt_number' => 1,
        'midtrans_order_id' => $orderA->order_number,
        'amount' => 30000,
        'status' => PaymentStatus::PENDING,
    ]);
    $logA = PaymentWebhookLog::create([
        'midtrans_order_id' => $orderA->order_number,
        'transaction_status' => 'settlement',
        'signature_key' => str_repeat('a', 64),
        'payload' => ['order_id' => $orderA->order_number],
        'processed' => false,
    ]);

    $resA = $webhookService->process([
        'order_id' => $orderA->order_number,
        'status_code' => '200',
        'gross_amount' => '30000.00',
        'transaction_status' => 'settlement',
        'payment_type' => 'qris',
        'transaction_id' => 'trx-race-a',
    ], $logA);

    expect($resA)->toBe('processed');
    $this->artisan('orders:expire-unpaid')->assertExitCode(0);
    expect($orderA->fresh()->status)->toBe('paid')
        ->and($paymentA->fresh()->status)->toBe(PaymentStatus::PAID);

    // Case B: Expiration wins before late settlement webhook -> webhook marks late_settlement_requires_review and NEVER dispatches top-up.
    $orderB = makePhase108Order($user, $product, [
        'order_number' => 'ORD-RACE-EXP-FIRST',
        'expires_at' => now()->subMinute(),
    ]);
    $paymentB = Payment::create([
        'order_id' => $orderB->id,
        'attempt_number' => 1,
        'midtrans_order_id' => $orderB->order_number,
        'snap_token' => 'snap-token-race-b',
        'snap_session_expires_at' => now()->subMinutes(5),
        'amount' => 30000,
        'status' => PaymentStatus::PENDING,
        'provider_status' => 'pending',
    ]);

    $this->artisan('orders:expire-unpaid')->assertExitCode(0);

    $logB = PaymentWebhookLog::create([
        'midtrans_order_id' => $orderB->order_number,
        'transaction_status' => 'settlement',
        'signature_key' => str_repeat('b', 64),
        'payload' => ['order_id' => $orderB->order_number],
        'processed' => false,
    ]);

    $resB = $webhookService->process([
        'order_id' => $orderB->order_number,
        'status_code' => '200',
        'gross_amount' => '30000.00',
        'transaction_status' => 'settlement',
        'payment_type' => 'qris',
        'transaction_id' => 'trx-race-b',
    ], $logB);

    expect($resB)->toBe('late_settlement_requires_review')
        ->and($orderB->fresh()->status)->toBe('expired')
        ->and($paymentB->fresh()->status)->toBe(PaymentStatus::EXPIRED)
        ->and($paymentB->fresh()->provider_status)->toBe(Payment::PROVIDER_STATUS_LATE_SETTLEMENT);

    // Case C: Manual cancellation wins before late settlement webhook -> webhook persists late_settlement_requires_review and NEVER dispatches top-up.
    $orderC = makePhase108Order($user, $product, [
        'order_number' => 'ORD-RACE-CAN-FIRST',
        'expires_at' => now()->addMinutes(10),
    ]);
    $paymentC = Payment::create([
        'order_id' => $orderC->id,
        'attempt_number' => 1,
        'midtrans_order_id' => $orderC->order_number,
        'snap_token' => null,
        'amount' => 30000,
        'status' => PaymentStatus::FAILED,
        'provider_status' => 'gateway_error',
    ]);

    app(OrderService::class)->cancelOrder($orderC, $user);

    $logC = PaymentWebhookLog::create([
        'midtrans_order_id' => $orderC->order_number,
        'transaction_status' => 'settlement',
        'signature_key' => str_repeat('c', 64),
        'payload' => ['order_id' => $orderC->order_number],
        'processed' => false,
    ]);

    $resC = $webhookService->process([
        'order_id' => $orderC->order_number,
        'status_code' => '200',
        'gross_amount' => '30000.00',
        'transaction_status' => 'settlement',
        'payment_type' => 'qris',
        'transaction_id' => 'trx-race-c',
    ], $logC);

    expect($resC)->toBe('late_settlement_requires_review')
        ->and($orderC->fresh()->status)->toBe('cancelled')
        ->and($paymentC->fresh()->status)->toBe(PaymentStatus::FAILED);

    Queue::assertPushed(ProcessTopUp::class, 1);
});

it('menjaga race condition antara manual cancellation dan expiration', function () {
    $user = User::factory()->create();
    $product = makePhase108Product();

    // Expired order cannot be overwritten by manual cancel
    $overdueOrder = makePhase108Order($user, $product, [
        'expires_at' => now()->subSecond(),
    ]);
    $this->actingAs($user, 'sanctum')
        ->postJson("/api/orders/{$overdueOrder->id}/cancel")
        ->assertStatus(409);

    $this->artisan('orders:expire-unpaid')->assertExitCode(0);
    expect($overdueOrder->fresh()->status)->toBe('expired')
        ->and($overdueOrder->fresh()->cancellation_reason)->toBe(Order::CANCELLATION_REASON_PAYMENT_EXPIRED);

    // Cancelled order cannot be overwritten by expiration command
    $cancelledOrder = makePhase108Order($user, $product, [
        'expires_at' => now()->addMinutes(5),
    ]);
    app(OrderService::class)->cancelOrder($cancelledOrder, $user);
    $cancelledOrder->update(['expires_at' => now()->subMinute()]);

    $this->artisan('orders:expire-unpaid')->assertExitCode(0);
    expect($cancelledOrder->fresh()->status)->toBe('cancelled')
        ->and($cancelledOrder->fresh()->cancellation_reason)->toBe(Order::CANCELLATION_REASON_CUSTOMER_CANCELLED);
});

it('melindungi race antara Snap payment creation atau retry dengan expiration dan manual cancellation', function () {
    $user = User::factory()->create();
    $product = makePhase108Product(40000);
    $paymentService = app(PaymentService::class);

    // 1. Cancelled order cannot initiate Snap payment
    $cancelledOrder = makePhase108Order($user, $product);
    app(OrderService::class)->cancelOrder($cancelledOrder, $user);

    expect(fn () => $paymentService->createPayment($cancelledOrder->fresh()))
        ->toThrow(ValidationException::class);

    // 2. Overdue order cannot initiate or retry Snap payment (even after failed gateway attempt)
    $overdueOrder = makePhase108Order($user, $product, [
        'expires_at' => now()->subSecond(),
    ]);
    Payment::create([
        'order_id' => $overdueOrder->id,
        'attempt_number' => 1,
        'midtrans_order_id' => $overdueOrder->order_number,
        'amount' => 40000,
        'status' => PaymentStatus::FAILED,
        'provider_status' => 'gateway_error',
    ]);

    expect(fn () => $paymentService->createPayment($overdueOrder))
        ->toThrow(ValidationException::class);

    // 3. In-flight Snap creation blocks both manual cancel and automatic expiration during Midtrans HTTP call
    $raceOrder = makePhase108Order($user, $product, [
        'expires_at' => now()->addMinutes(10),
    ]);
    $cancelBlockedDuringSnap = false;

    $this->mock(MidtransSnapClient::class, function ($mock) use ($raceOrder, $user, &$cancelBlockedDuringSnap) {
        $mock->shouldReceive('getSnapToken')
            ->once()
            ->andReturnUsing(function () use ($raceOrder, $user, &$cancelBlockedDuringSnap): string {
                try {
                    app(OrderService::class)->cancelOrder($raceOrder, $user);
                } catch (OrderCancellationException) {
                    $cancelBlockedDuringSnap = true;
                }

                return 'snap-token-after-race';
            });
    });

    $created = app(PaymentService::class)->createPayment($raceOrder);
    expect($cancelBlockedDuringSnap)->toBeTrue()
        ->and($created['snap_token'])->toBe('snap-token-after-race')
        ->and($raceOrder->fresh()->status)->toBe('pending')
        ->and($created['payment']->snap_expires_at?->lte($raceOrder->expires_at))->toBeTrue();
});

it('tetap aman terhadap historical order tanpa metadata expires_at dan tidak menambah N+1 pada OrderResource', function () {
    $user = User::factory()->create();
    $product = makePhase108Product();

    $legacyPending = makePhase108Order($user, $product, [
        'status' => 'pending',
        'expires_at' => null,
    ]);
    $legacyPaid = makePhase108Order($user, $product, [
        'status' => 'success',
        'expires_at' => null,
    ]);

    // Legacy orders with expires_at = null are NOT auto-expired by scheduler.
    $this->artisan('orders:expire-unpaid')->assertExitCode(0);
    expect($legacyPending->fresh()->status)->toBe('pending')
        ->and($legacyPaid->fresh()->status)->toBe('success');

    DB::flushQueryLog();
    DB::enableQueryLog();

    $res = $this->actingAs($user, 'sanctum')->getJson('/api/orders')->assertOk();

    $queryCount = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($queryCount)->toBeLessThanOrEqual(8)
        ->and($res->json('data.0.expires_at'))->toBeNull()
        ->and($res->json('data.1.can_cancel'))->toBeTrue();
});

it('HIGH-1 fail-closed memblokir pembatalan untuk payment pending tanpa snap_token maupun bertoken saat transaction_id/payment_method null', function (?string $snapToken, ?string $providerStatus) {
    $user = User::factory()->create();
    $product = makePhase108Product();

    $blockedOrder = makePhase108Order($user, $product, [
        'expires_at' => now()->addMinutes(10),
    ]);
    $blockedPayment = Payment::create([
        'order_id' => $blockedOrder->id,
        'attempt_number' => 1,
        'midtrans_order_id' => $blockedOrder->order_number,
        'snap_token' => $snapToken,
        'snap_expires_at' => $snapToken !== null ? now()->addMinutes(10) : null,
        'snap_session_expires_at' => null,
        'midtrans_transaction_id' => null,
        'payment_method' => null,
        'amount' => $product->price,
        'status' => PaymentStatus::PENDING,
        'provider_status' => $providerStatus,
    ]);

    expect($blockedPayment->blocksOrderCancellation())->toBeTrue();

    $this->actingAs($user, 'sanctum')
        ->getJson("/api/orders/{$blockedOrder->id}")
        ->assertOk()
        ->assertJsonPath('data.can_cancel', false);

    $this->actingAs($user, 'sanctum')
        ->postJson("/api/orders/{$blockedOrder->id}/cancel")
        ->assertStatus(409);

    $blockedOrder->update(['expires_at' => now()->subMinute()]);
    $this->artisan('orders:expire-unpaid')->assertExitCode(0);
    expect($blockedOrder->fresh()->status)->toBe('pending')
        ->and($blockedPayment->fresh()->status)->toBe(PaymentStatus::PENDING);
})->with([
    'no token, provider_status null' => [null, null],
    'no token, provider_status pending' => [null, 'pending'],
    'no token, provider_status unrecognized' => [null, 'unknown_provider_state'],
    'issued token, null tx id & method' => ['valid-unused-snap-token', 'pending'],
    'issued token, provider_status null' => ['valid-unused-snap-token', null],
]);

it('HIGH-2 menyimpan snap_uncertain secara persisten dan mengembalikan 409 tanpa token saat order ditutup di tengah panggilan Midtrans', function (string $closeMode) {
    Log::spy();

    $now = Carbon::parse('2026-12-18 15:00:00', config('app.timezone'));
    Carbon::setTestNow($now);

    $user = User::factory()->create();
    $product = makePhase108Product(35000);
    $order = makePhase108Order($user, $product, [
        'expires_at' => $now->copy()->addMinutes(10),
    ]);

    $this->mock(MidtransSnapClient::class, function ($mock) use ($order, $now, $closeMode) {
        $mock->shouldReceive('getSnapToken')
            ->once()
            ->andReturnUsing(function () use ($order, $now, $closeMode): string {
                if ($closeMode === 'cancelled') {
                    Order::whereKey($order->id)->update([
                        'status' => 'cancelled',
                        'cancelled_at' => $now,
                        'cancellation_reason' => Order::CANCELLATION_REASON_CUSTOMER_CANCELLED,
                    ]);
                } else {
                    Carbon::setTestNow($now->copy()->addMinutes(11));
                }

                return 'secret-late-snap-token';
            });

        $mock->shouldReceive('getTransactionStatus')
            ->once()
            ->with($order->order_number)
            ->andReturn([
                'order_id' => $order->order_number,
                'status_code' => '200',
                'gross_amount' => '35000.00',
                'currency' => 'IDR',
                'transaction_status' => 'expire',
                'payment_type' => 'qris',
                'transaction_id' => 'mid-late-tx-'.$closeMode,
            ]);
    });

    $response = $this->actingAs($user, 'sanctum')
        ->postJson('/api/payments', ['order_id' => $order->id]);

    $response->assertStatus(409);
    expect($response->json('data.snap_token'))->toBeNull()
        ->and($response->getContent())->not->toContain('secret-late-snap-token');

    $payment = Payment::where('order_id', $order->id)->firstOrFail();
    expect($payment->status)->toBe(PaymentStatus::PENDING)
        ->and($payment->provider_status)->toBe('snap_uncertain')
        ->and($payment->snap_token)->toBeNull()
        ->and($payment->midtrans_order_id)->toBe($order->order_number);

    Log::shouldHaveReceived('warning')
        ->once()
        ->withArgs(function (string $message, array $context) use ($order, $payment): bool {
            return str_contains($message, 'marked payment uncertain')
                && ($context['order_id'] ?? null) === $order->id
                && ($context['payment_id'] ?? null) === $payment->id
                && ($context['midtrans_order_id'] ?? null) === $payment->midtrans_order_id
                && ! array_key_exists('snap_token', $context);
        });

    // Payment remains safely reconcilable via PaymentReconciliationService.
    $reconcileResult = app(PaymentReconciliationService::class)->reconcile(paymentId: $payment->id);
    expect($reconcileResult['outcome'])->toBe('processed')
        ->and($payment->fresh()->status)->toBe(PaymentStatus::EXPIRED);
})->with([
    'cancelled during http call' => ['cancelled'],
    'expired during http call' => ['expired'],
]);

it('HIGH-3 menyelaraskan Midtrans Snap expiry dan page_expiry dengan Order.expires_at 15 menit serta menyimpan snap_session_expires_at', function () {
    $now = Carbon::parse('2026-12-18 15:00:00', config('app.timezone'));
    Carbon::setTestNow($now);

    $user = User::factory()->create();
    $product = makePhase108Product(30000);
    $order15 = makePhase108Order($user, $product, [
        'expires_at' => $now->copy()->addMinutes(15),
    ]);
    $captured15 = null;

    $this->mock(MidtransSnapClient::class, function ($mock) use (&$captured15) {
        $mock->shouldReceive('getSnapToken')
            ->once()
            ->withArgs(function (array $params) use (&$captured15): bool {
                $captured15 = $params;

                return true;
            })
            ->andReturn('tok-15m');
    });

    $this->actingAs($user, 'sanctum')
        ->postJson('/api/payments', ['order_id' => $order15->id])
        ->assertStatus(201);

    expect($captured15['expiry'])->toBe([
        'start_time' => $now->format('Y-m-d H:i:s O'),
        'unit' => 'minute',
        'duration' => 15,
    ])->and($captured15['page_expiry'])->toBe([
        'unit' => 'minute',
        'duration' => 15,
    ]);
    $payment15 = Payment::where('order_id', $order15->id)->firstOrFail();
    expect($payment15->snap_expires_at?->lte($order15->expires_at))->toBeTrue()
        ->and($payment15->snap_session_expires_at?->equalTo($now->copy()->addMinutes(15)))->toBeTrue();
});

it('HIGH-3 membulatkan ke bawah sisa waktu non-kelipatan menit agar Midtrans expiry dan page_expiry tidak melewati Order.expires_at', function () {
    $now = Carbon::parse('2026-12-18 15:00:00', config('app.timezone'));
    Carbon::setTestNow($now);

    $user = User::factory()->create();
    $product = makePhase108Product(30000);
    $orderFrac = makePhase108Order($user, $product, [
        'expires_at' => $now->copy()->addSeconds(9 * 60 + 45),
    ]);
    $capturedFrac = null;

    $this->mock(MidtransSnapClient::class, function ($mock) use (&$capturedFrac) {
        $mock->shouldReceive('getSnapToken')
            ->once()
            ->withArgs(function (array $params) use (&$capturedFrac): bool {
                $capturedFrac = $params;

                return true;
            })
            ->andReturn('tok-9m');
    });

    $this->actingAs($user, 'sanctum')
        ->postJson('/api/payments', ['order_id' => $orderFrac->id])
        ->assertStatus(201);

    expect($capturedFrac['expiry'])->toBe([
        'start_time' => $now->format('Y-m-d H:i:s O'),
        'unit' => 'minute',
        'duration' => 9,
    ])->and($capturedFrac['page_expiry'])->toBe([
        'unit' => 'minute',
        'duration' => 9,
    ]);
});

it('HIGH-3 menolak pembuatan token Snap baru di bawah minimum 5 menit dan membatasi maksimum 24 jam', function () {
    $now = Carbon::parse('2026-12-18 15:00:00', config('app.timezone'));
    Carbon::setTestNow($now);

    $user = User::factory()->create();
    $product = makePhase108Product(30000);
    $shortOrder = makePhase108Order($user, $product, [
        'expires_at' => $now->copy()->addSeconds(4 * 60 + 59),
    ]);

    $this->mock(MidtransSnapClient::class, function ($mock) {
        $mock->shouldNotReceive('getSnapToken');
    });

    $this->actingAs($user, 'sanctum')
        ->postJson('/api/payments', ['order_id' => $shortOrder->id])
        ->assertStatus(422);

    expect(Payment::where('order_id', $shortOrder->id)->count())->toBe(0);

    // Near-expiry reuse guard rejects token when <= 60s left, allows when > 60s left.
    Payment::create([
        'order_id' => $shortOrder->id,
        'attempt_number' => 1,
        'midtrans_order_id' => $shortOrder->order_number,
        'snap_token' => 'existing-valid-token',
        'snap_expires_at' => $now->copy()->addSeconds(4 * 60 + 59),
        'snap_session_expires_at' => $now->copy()->addSeconds(4 * 60 + 59),
        'amount' => $product->price,
        'status' => PaymentStatus::PENDING,
        'provider_status' => 'pending',
    ]);

    $this->actingAs($user, 'sanctum')
        ->postJson('/api/payments', ['order_id' => $shortOrder->id])
        ->assertStatus(200)
        ->assertJsonPath('data.snap_token', 'existing-valid-token');

    Carbon::setTestNow($now->copy()->addMinutes(4));
    $this->actingAs($user, 'sanctum')
        ->postJson('/api/payments', ['order_id' => $shortOrder->id])
        ->assertStatus(422);
});

it('HIGH-3 tidak mengirim expiry maupun page_expiry ke Midtrans untuk order legacy dengan expires_at null', function () {
    $now = Carbon::parse('2026-12-18 15:00:00', config('app.timezone'));
    Carbon::setTestNow($now);

    $user = User::factory()->create();
    $product = makePhase108Product(30000);
    $legacyOrder = makePhase108Order($user, $product, [
        'expires_at' => null,
    ]);
    $capturedLegacy = null;

    $this->mock(MidtransSnapClient::class, function ($mock) use (&$capturedLegacy) {
        $mock->shouldReceive('getSnapToken')
            ->once()
            ->withArgs(function (array $params) use (&$capturedLegacy): bool {
                $capturedLegacy = $params;

                return true;
            })
            ->andReturn('tok-legacy');
    });

    $this->actingAs($user, 'sanctum')
        ->postJson('/api/payments', ['order_id' => $legacyOrder->id])
        ->assertStatus(201);

    expect($capturedLegacy)->not->toHaveKey('expiry')
        ->and($capturedLegacy)->not->toHaveKey('page_expiry');
    $legacyPayment = Payment::where('order_id', $legacyOrder->id)->firstOrFail();
    expect($legacyPayment->snap_expires_at?->equalTo($now->copy()->addHours(24)))->toBeTrue()
        ->and($legacyPayment->snap_session_expires_at)->toBeNull();
});

it('Phase 10.8.4 automatic expiration menunggu snap_session_expires_at ditambah grace period', function () {
    $now = Carbon::parse('2026-12-18 15:30:00', config('app.timezone'));
    Carbon::setTestNow($now);
    config(['orders.expire_snap_grace_seconds' => 120]);

    $user = User::factory()->create();
    $product = makePhase108Product(20000);

    // 1. Unknown external expiry (snap_session_expires_at = null) -> skipped
    $unknownOrder = makePhase108Order($user, $product, ['expires_at' => $now->copy()->subMinutes(10)]);
    Payment::create([
        'order_id' => $unknownOrder->id,
        'attempt_number' => 1,
        'midtrans_order_id' => $unknownOrder->order_number,
        'snap_token' => 'tok-unknown',
        'snap_expires_at' => $now->copy()->subMinutes(10),
        'snap_session_expires_at' => null,
        'amount' => 20000,
        'status' => PaymentStatus::PENDING,
        'provider_status' => 'pending',
    ]);

    // 2. External expiry still in future -> skipped
    $futureSessionOrder = makePhase108Order($user, $product, ['expires_at' => $now->copy()->subMinute()]);
    Payment::create([
        'order_id' => $futureSessionOrder->id,
        'attempt_number' => 1,
        'midtrans_order_id' => $futureSessionOrder->order_number,
        'snap_token' => 'tok-future',
        'snap_expires_at' => $now->copy()->subMinute(),
        'snap_session_expires_at' => $now->copy()->addMinute(),
        'amount' => 20000,
        'status' => PaymentStatus::PENDING,
        'provider_status' => 'pending',
    ]);

    // 3. Inside grace period (60s past session expiry, grace=120s) -> skipped
    $graceOrder = makePhase108Order($user, $product, ['expires_at' => $now->copy()->subMinutes(5)]);
    Payment::create([
        'order_id' => $graceOrder->id,
        'attempt_number' => 1,
        'midtrans_order_id' => $graceOrder->order_number,
        'snap_token' => 'tok-grace',
        'snap_expires_at' => $now->copy()->subMinutes(5),
        'snap_session_expires_at' => $now->copy()->subSeconds(60),
        'amount' => 20000,
        'status' => PaymentStatus::PENDING,
        'provider_status' => 'pending',
    ]);

    // 4. Past external expiry + grace period (121s past) -> expired
    $readyOrder = makePhase108Order($user, $product, ['expires_at' => $now->copy()->subMinutes(5)]);
    $readyPayment = Payment::create([
        'order_id' => $readyOrder->id,
        'attempt_number' => 1,
        'midtrans_order_id' => $readyOrder->order_number,
        'snap_token' => 'tok-ready',
        'snap_expires_at' => $now->copy()->subMinutes(5),
        'snap_session_expires_at' => $now->copy()->subSeconds(121),
        'amount' => 20000,
        'status' => PaymentStatus::PENDING,
        'provider_status' => 'pending',
    ]);

    // 5. No payment at all -> immediately expired
    $noPaymentOrder = makePhase108Order($user, $product, ['expires_at' => $now->copy()->subSecond()]);

    $this->artisan('orders:expire-unpaid')
        ->expectsOutputToContain('scanned=5 expired=2 skipped=3')
        ->assertExitCode(0);

    expect($unknownOrder->fresh()->status)->toBe('pending')
        ->and($futureSessionOrder->fresh()->status)->toBe('pending')
        ->and($graceOrder->fresh()->status)->toBe('pending')
        ->and($readyOrder->fresh()->status)->toBe('expired')
        ->and($readyPayment->fresh()->status)->toBe(PaymentStatus::EXPIRED)
        ->and($noPaymentOrder->fresh()->status)->toBe('expired');
});

it('Phase 10.8.4 durable late settlement terlihat di admin dashboard, filter orders/payments, dan customer OrderResource tanpa dispatch ProcessTopUp', function (string $terminalOrderStatus, PaymentStatus $terminalPaymentStatus, string $source) {
    Queue::fake();
    Log::spy();

    $admin = User::factory()->admin()->create();
    $customer = User::factory()->create();
    $product = makePhase108Product(35000);

    $order = makePhase108Order($customer, $product, [
        'status' => $terminalOrderStatus,
        'cancelled_at' => now()->subMinutes(5),
        'cancellation_reason' => $terminalOrderStatus === 'cancelled'
            ? Order::CANCELLATION_REASON_CUSTOMER_CANCELLED
            : Order::CANCELLATION_REASON_PAYMENT_EXPIRED,
    ]);

    $payment = Payment::create([
        'order_id' => $order->id,
        'attempt_number' => 1,
        'midtrans_order_id' => $order->order_number,
        'snap_token' => 'secret-snap-token-never-log',
        'midtrans_transaction_id' => null,
        'payment_method' => null,
        'amount' => 35000,
        'status' => $terminalPaymentStatus,
        'provider_status' => $terminalOrderStatus === 'cancelled' ? 'customer_cancelled' : 'order_expired',
    ]);

    $payload = [
        'order_id' => $order->order_number,
        'status_code' => '200',
        'gross_amount' => '35000.00',
        'currency' => 'IDR',
        'transaction_status' => 'settlement',
        'transaction_id' => 'mid-late-'.$terminalOrderStatus.'-'.$source,
        'payment_type' => 'qris',
    ];

    if ($source === 'webhook') {
        $log = PaymentWebhookLog::create([
            'midtrans_order_id' => $order->order_number,
            'transaction_status' => 'settlement',
            'signature_key' => str_repeat('x', 64),
            'payload' => ['order_id' => $order->order_number],
            'processed' => false,
        ]);

        $outcome = app(PaymentWebhookService::class)->process($payload, $log);
        expect($outcome)->toBe('late_settlement_requires_review');

        // Duplicate webhook must be idempotent and keep the reconciliation marker.
        $dupLog = PaymentWebhookLog::create([
            'midtrans_order_id' => $order->order_number,
            'transaction_status' => 'settlement',
            'signature_key' => str_repeat('y', 64),
            'payload' => ['order_id' => $order->order_number],
            'processed' => false,
        ]);
        expect(app(PaymentWebhookService::class)->process($payload, $dupLog))
            ->toBe('late_settlement_requires_review');
    } else {
        $this->mock(MidtransSnapClient::class, function ($mock) use ($order, $payload) {
            $mock->shouldReceive('getTransactionStatus')
                ->once()
                ->with($order->order_number)
                ->andReturn($payload);
        });

        $result = app(PaymentReconciliationService::class)->reconcile(paymentId: $payment->id);
        expect($result['outcome'])->toBe('late_settlement_requires_review');
    }

    $freshPayment = $payment->fresh();
    expect($freshPayment->status)->toBe($terminalPaymentStatus)
        ->and($freshPayment->provider_status)->toBe(Payment::PROVIDER_STATUS_LATE_SETTLEMENT)
        ->and($freshPayment->midtrans_transaction_id)->toBe($payload['transaction_id'])
        ->and($freshPayment->payment_method)->toBe('qris')
        ->and($order->fresh()->status)->toBe($terminalOrderStatus);

    Queue::assertNothingPushed();

    Log::shouldHaveReceived('warning')
        ->withArgs(function (string $message, array $context) use ($order, $payment): bool {
            return str_contains($message, 'persisted manual reconciliation marker')
                && ($context['order_id'] ?? null) === $order->id
                && ($context['payment_id'] ?? null) === $payment->id
                && ! str_contains((string) json_encode($context), 'secret-snap-token-never-log');
        });

    // Admin dashboard counts it once (no double counting)
    $this->actingAs($admin, 'sanctum')
        ->getJson('/api/admin/dashboard')
        ->assertOk()
        ->assertJsonPath('data.payments_needing_reconciliation', 1)
        ->assertJsonCount(1, 'data.widgets.attention_items.payments');

    // Admin orders filter returns it
    $this->actingAs($admin, 'sanctum')
        ->getJson('/api/admin/orders?needs_reconciliation=true')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $order->id)
        ->assertJsonPath('data.0.needs_reconciliation', true);

    // Admin payments filter returns it with reason late_settlement
    $this->actingAs($admin, 'sanctum')
        ->getJson('/api/admin/payments?needs_reconciliation=true')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $payment->id)
        ->assertJsonPath('data.0.needs_reconciliation', true)
        ->assertJsonPath('data.0.reconciliation_reason', 'late_settlement');

    // Customer OrderResource exposes minimal safe flag and accurate warning (no secrets)
    $customerRes = $this->actingAs($customer, 'sanctum')
        ->getJson("/api/orders/{$order->id}")
        ->assertOk()
        ->assertJsonPath('data.status', $terminalOrderStatus)
        ->assertJsonPath('data.late_settlement_detected', true);

    $failureMessage = (string) $customerRes->json('data.failure_message');
    expect($failureMessage)->toContain('Penyedia pembayaran melaporkan')
        ->and($failureMessage)->toContain('peninjauan atau rekonsiliasi manual')
        ->and($failureMessage)->not->toContain('refund')
        ->and($failureMessage)->not->toContain('secret-snap-token')
        ->and($failureMessage)->not->toContain($payload['transaction_id']);
})->with([
    'cancelled webhook' => ['cancelled', PaymentStatus::CANCELLED, 'webhook'],
    'expired webhook' => ['expired', PaymentStatus::EXPIRED, 'webhook'],
    'cancelled reconciliation' => ['cancelled', PaymentStatus::CANCELLED, 'reconciliation'],
    'expired reconciliation' => ['expired', PaymentStatus::EXPIRED, 'reconciliation'],
    'failed payment on cancelled order webhook' => ['cancelled', PaymentStatus::FAILED, 'webhook'],
    'failed payment on cancelled order reconciliation' => ['cancelled', PaymentStatus::FAILED, 'reconciliation'],
    'failed payment on failed order webhook' => ['failed', PaymentStatus::FAILED, 'webhook'],
    'failed payment on failed order reconciliation' => ['failed', PaymentStatus::FAILED, 'reconciliation'],
]);

it('MEDIUM-1 menampilkan pesan rekonsiliasi akurat untuk order cancelled atau expired dengan payment paid', function () {
    $user = User::factory()->create();
    $product = makePhase108Product(25000);

    $cancelledPaidOrder = makePhase108Order($user, $product, [
        'status' => 'cancelled',
        'cancelled_at' => now(),
        'cancellation_reason' => Order::CANCELLATION_REASON_CUSTOMER_CANCELLED,
    ]);
    Payment::create([
        'order_id' => $cancelledPaidOrder->id,
        'attempt_number' => 1,
        'midtrans_order_id' => $cancelledPaidOrder->order_number,
        'amount' => 25000,
        'status' => PaymentStatus::PAID,
        'paid_at' => now(),
    ]);

    $expiredPaidOrder = makePhase108Order($user, $product, [
        'status' => 'expired',
        'cancelled_at' => now(),
        'cancellation_reason' => Order::CANCELLATION_REASON_PAYMENT_EXPIRED,
    ]);
    Payment::create([
        'order_id' => $expiredPaidOrder->id,
        'attempt_number' => 1,
        'midtrans_order_id' => $expiredPaidOrder->order_number,
        'amount' => 25000,
        'status' => PaymentStatus::PAID,
        'paid_at' => now(),
    ]);

    $cancelledMsg = (string) $this->actingAs($user, 'sanctum')
        ->getJson("/api/orders/{$cancelledPaidOrder->id}")
        ->assertOk()
        ->json('data.failure_message');

    expect($cancelledMsg)->toContain('diterima')
        ->and($cancelledMsg)->toContain('dibatalkan')
        ->and($cancelledMsg)->toContain('rekonsiliasi')
        ->and($cancelledMsg)->not->toContain('sebelum pembayaran diselesaikan');

    $expiredMsg = (string) $this->actingAs($user, 'sanctum')
        ->getJson("/api/orders/{$expiredPaidOrder->id}")
        ->assertOk()
        ->json('data.failure_message');

    expect($expiredMsg)->toContain('diterima')
        ->and($expiredMsg)->toContain('batas waktu')
        ->and($expiredMsg)->toContain('rekonsiliasi')
        ->and($expiredMsg)->not->toContain('sebelum transaksi diselesaikan');
});

it('LOW-2 mengisolasi kegagalan per order saat batch expiration dan tetap memproses order berikutnya', function () {
    Log::spy();

    $user = User::factory()->create();
    $product = makePhase108Product(20000);

    $failingOrder = makePhase108Order($user, $product, [
        'expires_at' => now()->subMinutes(5),
    ]);
    $healthyOrder = makePhase108Order($user, $product, [
        'expires_at' => now()->subMinutes(5),
    ]);

    $service = Mockery::mock(OrderService::class)->makePartial();
    $service->shouldReceive('expireSingleOrder')
        ->once()
        ->with($failingOrder->id)
        ->andThrow(new RuntimeException('Simulated lock timeout'));
    $service->shouldReceive('expireSingleOrder')
        ->once()
        ->with($healthyOrder->id)
        ->passthru();

    $result = $service->expireUnpaidOrders(batchSize: 10);

    expect($result)->toBe([
        'scanned' => 2,
        'expired' => 1,
        'skipped' => 1,
    ])
        ->and($failingOrder->fresh()->status)->toBe('pending')
        ->and($healthyOrder->fresh()->status)->toBe('expired');

    Log::shouldHaveReceived('error')
        ->once()
        ->withArgs(function (string $message, array $context) use ($failingOrder): bool {
            return str_contains($message, 'Failed to expire unpaid order')
                && ($context['order_id'] ?? null) === $failingOrder->id;
        });
});

it('Phase 10.8.5 HTTP latency tidak menggeser snap_session_expires_at atau snap_expires_at melewati start_time + duration', function () {
    $start = Carbon::parse('2026-12-18 15:00:00', config('app.timezone'));
    Carbon::setTestNow($start);

    $user = User::factory()->create();
    $product = makePhase108Product(30000);
    $order = makePhase108Order($user, $product, [
        'expires_at' => $start->copy()->addMinutes(10)->addSeconds(30),
    ]);

    $captured = null;

    $this->mock(MidtransSnapClient::class, function ($mock) use (&$captured, $start) {
        $mock->shouldReceive('getSnapToken')
            ->once()
            ->withArgs(function (array $params) use (&$captured): bool {
                $captured = $params;

                return true;
            })
            ->andReturnUsing(function () use ($start): string {
                // Simulate 15 seconds of external HTTP round-trip latency
                Carbon::setTestNow($start->copy()->addSeconds(15));

                return 'tok-latency-safe';
            });
    });

    $this->actingAs($user, 'sanctum')
        ->postJson('/api/payments', ['order_id' => $order->id])
        ->assertStatus(201);

    $expectedEarliestDeadline = $start->copy()->addMinutes(10);
    $payment = Payment::where('order_id', $order->id)->firstOrFail();

    expect($captured['expiry'])->toBe([
        'start_time' => $start->format('Y-m-d H:i:s O'),
        'unit' => 'minute',
        'duration' => 10,
    ])
        ->and($captured['page_expiry'])->toBe([
            'unit' => 'minute',
            'duration' => 10,
        ])
        ->and($payment->snap_session_expires_at?->equalTo($expectedEarliestDeadline))->toBeTrue()
        ->and($payment->snap_expires_at?->equalTo($expectedEarliestDeadline))->toBeTrue()
        ->and($payment->snap_session_expires_at?->lte($order->expires_at))->toBeTrue();
});

it('Phase 10.8.5 legacy snap_expires_at yang sudah lewat tidak memicu auto-expiration ketika snap_session_expires_at null', function () {
    $now = Carbon::parse('2026-12-18 16:00:00', config('app.timezone'));
    Carbon::setTestNow($now);

    $user = User::factory()->create();
    $product = makePhase108Product(25000);
    $order = makePhase108Order($user, $product, [
        'expires_at' => $now->copy()->subHour(),
    ]);
    $payment = Payment::create([
        'order_id' => $order->id,
        'attempt_number' => 1,
        'midtrans_order_id' => $order->order_number,
        'snap_token' => 'legacy-past-cutoff-token',
        'snap_expires_at' => $now->copy()->subHours(2),
        'snap_session_expires_at' => null,
        'amount' => 25000,
        'status' => PaymentStatus::PENDING,
        'provider_status' => 'pending',
    ]);

    expect($payment->hasKnownExternalSnapExpiry())->toBeFalse()
        ->and($payment->blocksOrderExpiration())->toBeTrue();

    $this->artisan('orders:expire-unpaid')
        ->expectsOutputToContain('scanned=1 expired=0 skipped=1')
        ->assertExitCode(0);

    expect($order->fresh()->status)->toBe('pending')
        ->and($payment->fresh()->status)->toBe(PaymentStatus::PENDING);
});

it('Phase 10.8.5 token reuse fail-closed bila external expiry unknown atau kedua expiry null tanpa fallback ke legacy snap_expires_at', function () {
    $now = Carbon::parse('2026-12-18 16:00:00', config('app.timezone'));
    Carbon::setTestNow($now);

    $user = User::factory()->create();
    $product = makePhase108Product(25000);

    $this->mock(MidtransSnapClient::class, function ($mock) {
        $mock->shouldNotReceive('getSnapToken');
    });

    // Case A: Expiring order + future legacy snap_expires_at + null snap_session_expires_at -> 409 (no reuse)
    $orderA = makePhase108Order($user, $product, [
        'expires_at' => $now->copy()->addMinutes(10),
    ]);
    $legacyFuture = $now->copy()->addMinutes(10);
    $paymentA = Payment::create([
        'order_id' => $orderA->id,
        'attempt_number' => 1,
        'midtrans_order_id' => $orderA->order_number,
        'snap_token' => 'legacy-future-token',
        'snap_expires_at' => $legacyFuture,
        'snap_session_expires_at' => null,
        'amount' => 25000,
        'status' => PaymentStatus::PENDING,
        'provider_status' => 'pending',
    ]);

    $this->actingAs($user, 'sanctum')
        ->postJson('/api/payments', ['order_id' => $orderA->id])
        ->assertStatus(409);

    expect($paymentA->fresh()->status)->toBe(PaymentStatus::PENDING)
        ->and($paymentA->fresh()->snap_expires_at?->equalTo($legacyFuture))->toBeTrue()
        ->and($paymentA->fresh()->snap_session_expires_at)->toBeNull();

    // Case B: Expiring order + past legacy snap_expires_at + null snap_session_expires_at -> 409 (no auto-expire/retry)
    $orderB = makePhase108Order($user, $product, [
        'expires_at' => $now->copy()->addMinutes(10),
    ]);
    $paymentB = Payment::create([
        'order_id' => $orderB->id,
        'attempt_number' => 1,
        'midtrans_order_id' => $orderB->order_number,
        'snap_token' => 'legacy-past-token',
        'snap_expires_at' => $now->copy()->subMinute(),
        'snap_session_expires_at' => null,
        'amount' => 25000,
        'status' => PaymentStatus::PENDING,
        'provider_status' => 'pending',
    ]);

    $this->actingAs($user, 'sanctum')
        ->postJson('/api/payments', ['order_id' => $orderB->id])
        ->assertStatus(409);

    expect($paymentB->fresh()->status)->toBe(PaymentStatus::PENDING)
        ->and(Payment::where('order_id', $orderB->id)->count())->toBe(1);

    // Case C: Legacy order (expires_at = null) + BOTH snap_expires_at and snap_session_expires_at null -> hasValidSnapToken false & 409
    $orderC = makePhase108Order($user, $product, [
        'expires_at' => null,
    ]);
    $paymentC = Payment::create([
        'order_id' => $orderC->id,
        'attempt_number' => 1,
        'midtrans_order_id' => $orderC->order_number,
        'snap_token' => 'null-both-expiries-token',
        'snap_expires_at' => null,
        'snap_session_expires_at' => null,
        'amount' => 25000,
        'status' => PaymentStatus::PENDING,
        'provider_status' => 'pending',
    ]);

    expect($paymentC->hasValidSnapToken())->toBeFalse();

    $this->actingAs($user, 'sanctum')
        ->postJson('/api/payments', ['order_id' => $orderC->id])
        ->assertStatus(409);
});

it('Phase 10.8.5 reuse buffer diukur ketat terhadap snap_session_expires_at bukan legacy snap_expires_at', function () {
    $now = Carbon::parse('2026-12-18 16:00:00', config('app.timezone'));
    Carbon::setTestNow($now);
    config(['orders.snap_reuse_buffer_seconds' => 60]);

    $user = User::factory()->create();
    $product = makePhase108Product(25000);
    $order = makePhase108Order($user, $product, [
        'expires_at' => $now->copy()->addMinutes(10),
    ]);

    // Inside reuse buffer according to snap_session_expires_at (45s), even though snap_expires_at is 10m away
    $payment = Payment::create([
        'order_id' => $order->id,
        'attempt_number' => 1,
        'midtrans_order_id' => $order->order_number,
        'snap_token' => 'near-session-expiry-token',
        'snap_expires_at' => $now->copy()->addMinutes(10),
        'snap_session_expires_at' => $now->copy()->addSeconds(45),
        'amount' => 25000,
        'status' => PaymentStatus::PENDING,
        'provider_status' => 'pending',
    ]);

    $this->mock(MidtransSnapClient::class, function ($mock) {
        $mock->shouldNotReceive('getSnapToken');
    });

    $this->actingAs($user, 'sanctum')
        ->postJson('/api/payments', ['order_id' => $order->id])
        ->assertStatus(422);

    // Outside reuse buffer (90s remaining) -> reuse permitted
    $payment->update(['snap_session_expires_at' => $now->copy()->addSeconds(90)]);

    $this->actingAs($user, 'sanctum')
        ->postJson('/api/payments', ['order_id' => $order->id])
        ->assertStatus(200)
        ->assertJsonPath('data.snap_token', 'near-session-expiry-token');
});

it('Phase 10.9.2 F-03 tidak menimpa status REFUNDED dengan marker late settlement dan tidak false-positive pada order failed paid+topup gagal', function () {
    Queue::fake();

    $user = User::factory()->create();
    $product = makePhase108Product(30000);

    // 1. REFUNDED payment receiving settlement webhook must remain REFUNDED without late_settlement_requires_review
    $refundedOrder = makePhase108Order($user, $product, [
        'status' => 'cancelled',
        'cancelled_at' => now()->subMinutes(10),
        'cancellation_reason' => Order::CANCELLATION_REASON_CUSTOMER_CANCELLED,
    ]);
    $refundedPayment = Payment::create([
        'order_id' => $refundedOrder->id,
        'attempt_number' => 1,
        'midtrans_order_id' => $refundedOrder->order_number,
        'amount' => 30000,
        'status' => PaymentStatus::REFUNDED,
        'provider_status' => 'refund',
    ]);

    $log = PaymentWebhookLog::create([
        'midtrans_order_id' => $refundedOrder->order_number,
        'transaction_status' => 'settlement',
        'signature_key' => str_repeat('r', 64),
        'payload' => ['order_id' => $refundedOrder->order_number],
        'processed' => false,
    ]);

    $outcome = app(PaymentWebhookService::class)->process([
        'order_id' => $refundedOrder->order_number,
        'status_code' => '200',
        'gross_amount' => '30000.00',
        'currency' => 'IDR',
        'transaction_status' => 'settlement',
        'transaction_id' => 'mid-refunded-ignored',
        'payment_type' => 'qris',
    ], $log);

    expect($outcome)->toBe('late_settlement_requires_review')
        ->and($refundedPayment->fresh()->status)->toBe(PaymentStatus::REFUNDED)
        ->and($refundedPayment->fresh()->provider_status)->toBe('refund');

    // 2. Normal failed order with PAID payment + failed top-up must NOT set late_settlement_detected=true
    $paidFailedOrder = makePhase108Order($user, $product, [
        'status' => 'failed',
    ]);
    Payment::create([
        'order_id' => $paidFailedOrder->id,
        'attempt_number' => 1,
        'midtrans_order_id' => $paidFailedOrder->order_number,
        'amount' => 30000,
        'status' => PaymentStatus::PAID,
        'provider_status' => 'settlement',
        'paid_at' => now()->subMinute(),
    ]);
    TopUpTransaction::create([
        'order_id' => $paidFailedOrder->id,
        'provider' => 'mock',
        'idempotency_key' => 'idem-f03-normal-fail',
        'status' => 'failed',
        'attempt_count' => 1,
    ]);

    $this->actingAs($user, 'sanctum')
        ->getJson("/api/orders/{$paidFailedOrder->id}")
        ->assertOk()
        ->assertJsonPath('data.status', 'failed')
        ->assertJsonPath('data.payment_status', 'paid')
        ->assertJsonPath('data.top_up_status', 'failed')
        ->assertJsonPath('data.late_settlement_detected', false)
        ->assertJsonPath('data.can_cancel', false);

    Queue::assertNothingPushed();
});

it('Phase 10.9.2 F-04 OrderResource mengevaluasi seluruh payment attempts tanpa N+1 query', function () {
    $user = User::factory()->create();
    $product = makePhase108Product(25000);

    // Case 1: pending order, Attempt #1 EXPIRED + late_settlement_requires_review, Attempt #2 FAILED gateway_error
    $case1 = makePhase108Order($user, $product, [
        'status' => 'pending',
        'expires_at' => now()->addMinutes(10),
    ]);
    Payment::create([
        'order_id' => $case1->id,
        'attempt_number' => 1,
        'midtrans_order_id' => "{$case1->order_number}-1",
        'amount' => 25000,
        'status' => PaymentStatus::EXPIRED,
        'provider_status' => Payment::PROVIDER_STATUS_LATE_SETTLEMENT,
    ]);
    Payment::create([
        'order_id' => $case1->id,
        'attempt_number' => 2,
        'midtrans_order_id' => "{$case1->order_number}-2",
        'amount' => 25000,
        'status' => PaymentStatus::FAILED,
        'provider_status' => 'gateway_error',
    ]);

    $this->actingAs($user, 'sanctum')
        ->getJson("/api/orders/{$case1->id}")
        ->assertOk()
        ->assertJsonPath('data.can_cancel', false)
        ->assertJsonPath('data.late_settlement_detected', true);

    $this->actingAs($user, 'sanctum')
        ->postJson("/api/orders/{$case1->id}/cancel")
        ->assertStatus(409);

    // Case 2: pending order, Attempt #1 REFUNDED, Attempt #2 FAILED gateway_error
    $case2 = makePhase108Order($user, $product, [
        'status' => 'pending',
        'expires_at' => now()->addMinutes(10),
    ]);
    Payment::create([
        'order_id' => $case2->id,
        'attempt_number' => 1,
        'midtrans_order_id' => "{$case2->order_number}-1",
        'amount' => 25000,
        'status' => PaymentStatus::REFUNDED,
        'provider_status' => 'refund',
    ]);
    Payment::create([
        'order_id' => $case2->id,
        'attempt_number' => 2,
        'midtrans_order_id' => "{$case2->order_number}-2",
        'amount' => 25000,
        'status' => PaymentStatus::FAILED,
        'provider_status' => 'gateway_error',
    ]);

    $this->actingAs($user, 'sanctum')
        ->getJson("/api/orders/{$case2->id}")
        ->assertOk()
        ->assertJsonPath('data.can_cancel', false);

    $this->actingAs($user, 'sanctum')
        ->postJson("/api/orders/{$case2->id}/cancel")
        ->assertStatus(409);

    // Case 3: cancelled order, Attempt #1 CANCELLED + late_settlement_requires_review, Attempt #2 FAILED gateway_error
    $case3 = makePhase108Order($user, $product, [
        'status' => 'cancelled',
        'cancelled_at' => now()->subMinute(),
        'cancellation_reason' => Order::CANCELLATION_REASON_CUSTOMER_CANCELLED,
    ]);
    Payment::create([
        'order_id' => $case3->id,
        'attempt_number' => 1,
        'midtrans_order_id' => "{$case3->order_number}-1",
        'amount' => 25000,
        'status' => PaymentStatus::CANCELLED,
        'provider_status' => Payment::PROVIDER_STATUS_LATE_SETTLEMENT,
    ]);
    Payment::create([
        'order_id' => $case3->id,
        'attempt_number' => 2,
        'midtrans_order_id' => "{$case3->order_number}-2",
        'amount' => 25000,
        'status' => PaymentStatus::FAILED,
        'provider_status' => 'gateway_error',
    ]);

    $this->actingAs($user, 'sanctum')
        ->getJson("/api/orders/{$case3->id}")
        ->assertOk()
        ->assertJsonPath('data.can_cancel', false)
        ->assertJsonPath('data.late_settlement_detected', true);

    // Case 4: pending order, all attempts FAILED gateway_error without token/tx/method -> cancellable
    $case4 = makePhase108Order($user, $product, [
        'status' => 'pending',
        'expires_at' => now()->addMinutes(10),
    ]);
    Payment::create([
        'order_id' => $case4->id,
        'attempt_number' => 1,
        'midtrans_order_id' => "{$case4->order_number}-1",
        'amount' => 25000,
        'status' => PaymentStatus::FAILED,
        'provider_status' => 'gateway_error',
    ]);
    Payment::create([
        'order_id' => $case4->id,
        'attempt_number' => 2,
        'midtrans_order_id' => "{$case4->order_number}-2",
        'amount' => 25000,
        'status' => PaymentStatus::FAILED,
        'provider_status' => 'gateway_error',
    ]);

    // Check list endpoint N+1 query count and accurate multi-attempt flags across all 4 orders
    DB::flushQueryLog();
    DB::enableQueryLog();

    $listRes = $this->actingAs($user, 'sanctum')
        ->getJson('/api/orders')
        ->assertOk();

    $queryCount = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($queryCount)->toBeLessThanOrEqual(8);

    $byId = collect($listRes->json('data'))->keyBy('id');
    expect($byId[$case1->id]['can_cancel'])->toBeFalse()
        ->and($byId[$case1->id]['late_settlement_detected'])->toBeTrue()
        ->and($byId[$case2->id]['can_cancel'])->toBeFalse()
        ->and($byId[$case3->id]['can_cancel'])->toBeFalse()
        ->and($byId[$case3->id]['late_settlement_detected'])->toBeTrue()
        ->and($byId[$case4->id]['can_cancel'])->toBeTrue()
        ->and($byId[$case4->id]['late_settlement_detected'])->toBeFalse();

    $this->actingAs($user, 'sanctum')
        ->postJson("/api/orders/{$case4->id}/cancel")
        ->assertOk()
        ->assertJsonPath('data.status', 'cancelled');
});

it('Phase 10.9.2 F-06 webhook expire menyelaraskan cancelled_at dan menjaga order tetap pending sebelum expires_at', function () {
    Queue::fake();
    $now = Carbon::parse('2026-12-18 17:00:00', config('app.timezone'));
    Carbon::setTestNow($now);

    $user = User::factory()->create();
    $product = makePhase108Product(30000);

    // 1. Order already past expires_at -> payment EXPIRED, order expired with cancelled_at + payment_expired
    $expiredOrder = makePhase108Order($user, $product, [
        'status' => 'pending',
        'expires_at' => $now->copy()->subMinute(),
    ]);
    $expiredPayment = Payment::create([
        'order_id' => $expiredOrder->id,
        'attempt_number' => 1,
        'midtrans_order_id' => $expiredOrder->order_number,
        'amount' => 30000,
        'status' => PaymentStatus::PENDING,
    ]);

    $log1 = PaymentWebhookLog::create([
        'midtrans_order_id' => $expiredOrder->order_number,
        'transaction_status' => 'expire',
        'signature_key' => str_repeat('e', 64),
        'payload' => ['order_id' => $expiredOrder->order_number],
        'processed' => false,
    ]);
    app(PaymentWebhookService::class)->process([
        'order_id' => $expiredOrder->order_number,
        'status_code' => '200',
        'gross_amount' => '30000.00',
        'currency' => 'IDR',
        'transaction_status' => 'expire',
        'transaction_id' => 'mid-exp-after-deadline',
        'payment_type' => 'bank_transfer',
    ], $log1);

    $freshExpiredOrder = $expiredOrder->fresh();
    expect($expiredPayment->fresh()->status)->toBe(PaymentStatus::EXPIRED)
        ->and($freshExpiredOrder->status)->toBe('expired')
        ->and($freshExpiredOrder->cancelled_at)->not->toBeNull()
        ->and($freshExpiredOrder->cancellation_reason)->toBe(Order::CANCELLATION_REASON_PAYMENT_EXPIRED);

    // 2. Order BEFORE expires_at -> payment EXPIRED, order stays pending and retryable
    $activeOrder = makePhase108Order($user, $product, [
        'status' => 'pending',
        'expires_at' => $now->copy()->addMinutes(10),
    ]);
    $activePayment = Payment::create([
        'order_id' => $activeOrder->id,
        'attempt_number' => 1,
        'midtrans_order_id' => $activeOrder->order_number,
        'amount' => 30000,
        'status' => PaymentStatus::PENDING,
    ]);

    $log2 = PaymentWebhookLog::create([
        'midtrans_order_id' => $activeOrder->order_number,
        'transaction_status' => 'expire',
        'signature_key' => str_repeat('f', 64),
        'payload' => ['order_id' => $activeOrder->order_number],
        'processed' => false,
    ]);
    app(PaymentWebhookService::class)->process([
        'order_id' => $activeOrder->order_number,
        'status_code' => '200',
        'gross_amount' => '30000.00',
        'currency' => 'IDR',
        'transaction_status' => 'expire',
        'transaction_id' => 'mid-exp-before-deadline',
        'payment_type' => 'bank_transfer',
    ], $log2);

    $freshActiveOrder = $activeOrder->fresh();
    expect($activePayment->fresh()->status)->toBe(PaymentStatus::EXPIRED)
        ->and($freshActiveOrder->status)->toBe('pending')
        ->and($freshActiveOrder->cancelled_at)->toBeNull()
        ->and($freshActiveOrder->cancellation_reason)->toBeNull();

    // Customer can still start Attempt #2 before order deadline
    $this->mock(MidtransSnapClient::class, function ($mock) use ($activeOrder) {
        $mock->shouldReceive('getSnapToken')
            ->once()
            ->withArgs(fn (array $params): bool => $params['transaction_details']['order_id'] === "{$activeOrder->order_number}-2")
            ->andReturn('snap-retry-after-early-expire');
    });

    $this->actingAs($user, 'sanctum')
        ->postJson('/api/payments', ['order_id' => $activeOrder->id])
        ->assertStatus(201)
        ->assertJsonPath('data.snap_token', 'snap-retry-after-early-expire')
        ->assertJsonPath('data.payment.attempt_number', 2);

    // 3. Existing cancelled_at / cancellation_reason is preserved if already annotated
    $existingCancelledAt = $now->copy()->subMinutes(5);
    $annotatedOrder = makePhase108Order($user, $product, [
        'status' => 'pending',
        'expires_at' => $now->copy()->subMinute(),
        'cancelled_at' => $existingCancelledAt,
        'cancellation_reason' => 'custom_reason_keep',
    ]);
    Payment::create([
        'order_id' => $annotatedOrder->id,
        'attempt_number' => 1,
        'midtrans_order_id' => $annotatedOrder->order_number,
        'amount' => 30000,
        'status' => PaymentStatus::PENDING,
    ]);

    $log3 = PaymentWebhookLog::create([
        'midtrans_order_id' => $annotatedOrder->order_number,
        'transaction_status' => 'expire',
        'signature_key' => str_repeat('g', 64),
        'payload' => ['order_id' => $annotatedOrder->order_number],
        'processed' => false,
    ]);
    app(PaymentWebhookService::class)->process([
        'order_id' => $annotatedOrder->order_number,
        'status_code' => '200',
        'gross_amount' => '30000.00',
        'currency' => 'IDR',
        'transaction_status' => 'expire',
        'transaction_id' => 'mid-exp-preserve',
        'payment_type' => 'bank_transfer',
    ], $log3);

    $freshAnnotated = $annotatedOrder->fresh();
    expect($freshAnnotated->status)->toBe('expired')
        ->and($freshAnnotated->cancelled_at->equalTo($existingCancelledAt))->toBeTrue()
        ->and($freshAnnotated->cancellation_reason)->toBe('custom_reason_keep');

    Queue::assertNothingPushed();
});

it('Phase 10.9.2 F-07 config/orders.php dan OrderService menjaga payment_expiry_minutes minimal sebesar snap_min_duration_minutes', function () {
    $originalExpiry = getenv('ORDER_PAYMENT_EXPIRY_MINUTES');
    $originalSnapMin = getenv('ORDER_SNAP_MIN_DURATION_MINUTES');

    $loadOrdersConfig = static function (string|false $expiry, string|false $snapMin): array {
        if ($expiry === false) {
            putenv('ORDER_PAYMENT_EXPIRY_MINUTES');
            unset($_ENV['ORDER_PAYMENT_EXPIRY_MINUTES'], $_SERVER['ORDER_PAYMENT_EXPIRY_MINUTES']);
        } else {
            putenv("ORDER_PAYMENT_EXPIRY_MINUTES={$expiry}");
            $_ENV['ORDER_PAYMENT_EXPIRY_MINUTES'] = $expiry;
            $_SERVER['ORDER_PAYMENT_EXPIRY_MINUTES'] = $expiry;
        }

        if ($snapMin === false) {
            putenv('ORDER_SNAP_MIN_DURATION_MINUTES');
            unset($_ENV['ORDER_SNAP_MIN_DURATION_MINUTES'], $_SERVER['ORDER_SNAP_MIN_DURATION_MINUTES']);
        } else {
            putenv("ORDER_SNAP_MIN_DURATION_MINUTES={$snapMin}");
            $_ENV['ORDER_SNAP_MIN_DURATION_MINUTES'] = $snapMin;
            $_SERVER['ORDER_SNAP_MIN_DURATION_MINUTES'] = $snapMin;
        }

        return require config_path('orders.php');
    };

    try {
        expect($loadOrdersConfig('15', '5')['payment_expiry_minutes'])->toBe(15);
        expect($loadOrdersConfig('2', '5')['payment_expiry_minutes'])->toBe(5);
        expect($loadOrdersConfig('4', '8')['payment_expiry_minutes'])->toBe(8);
        expect($loadOrdersConfig('', '5')['payment_expiry_minutes'])->toBe(15);
        expect($loadOrdersConfig('invalid', '5')['payment_expiry_minutes'])->toBe(15);
        expect($loadOrdersConfig('0', '5')['payment_expiry_minutes'])->toBe(15);
        expect($loadOrdersConfig('-10', '5')['payment_expiry_minutes'])->toBe(15);
        expect($loadOrdersConfig('2', 'invalid')['snap_min_duration_minutes'])->toBe(5);
    } finally {
        $loadOrdersConfig($originalExpiry, $originalSnapMin);
    }

    // Runtime config override below snap minimum is also clamped inside OrderService::createOrder()
    $now = Carbon::parse('2026-12-18 18:00:00', config('app.timezone'));
    Carbon::setTestNow($now);
    config([
        'orders.payment_expiry_minutes' => 2,
        'orders.snap_min_duration_minutes' => 5,
    ]);

    $user = User::factory()->create();
    $product = makePhase108Product(25000);
    $order = app(OrderService::class)->createOrder($user, $product, '123456', null, $product->game_id);

    expect((int) round($now->diffInMinutes($order->expires_at, false)))->toBeGreaterThanOrEqual(5);

    $this->mock(MidtransSnapClient::class, function ($mock) {
        $mock->shouldReceive('getSnapToken')
            ->once()
            ->andReturn('snap-token-after-f07-clamp');
    });

    $this->actingAs($user, 'sanctum')
        ->postJson('/api/payments', ['order_id' => $order->id])
        ->assertStatus(201)
        ->assertJsonPath('data.snap_token', 'snap-token-after-f07-clamp');
});

it('Phase 10.9.2.1 F-06 webhook expire pada order legacy expires_at null mempertahankan perilaku legacy tanpa menutup permanen atau mengisi cancellation_reason', function () {
    Queue::fake();

    $user = User::factory()->create();
    $product = makePhase108Product(30000);

    $legacyOrder = makePhase108Order($user, $product, [
        'status' => 'pending',
        'expires_at' => null,
        'cancelled_at' => null,
        'cancellation_reason' => null,
    ]);
    $legacyPayment = Payment::create([
        'order_id' => $legacyOrder->id,
        'attempt_number' => 1,
        'midtrans_order_id' => $legacyOrder->order_number,
        'amount' => 30000,
        'status' => PaymentStatus::PENDING,
    ]);

    $log = PaymentWebhookLog::create([
        'midtrans_order_id' => $legacyOrder->order_number,
        'transaction_status' => 'expire',
        'signature_key' => str_repeat('h', 64),
        'payload' => ['order_id' => $legacyOrder->order_number],
        'processed' => false,
    ]);

    app(PaymentWebhookService::class)->process([
        'order_id' => $legacyOrder->order_number,
        'status_code' => '200',
        'gross_amount' => '30000.00',
        'currency' => 'IDR',
        'transaction_status' => 'expire',
        'transaction_id' => 'mid-exp-legacy-null-deadline',
        'payment_type' => 'bank_transfer',
    ], $log);

    $freshOrder = $legacyOrder->fresh();
    expect($legacyPayment->fresh()->status)->toBe(PaymentStatus::EXPIRED)
        ->and($freshOrder->status)->toBe('expired')
        ->and($freshOrder->expires_at)->toBeNull()
        ->and($freshOrder->cancelled_at)->toBeNull()
        ->and($freshOrder->cancellation_reason)->toBeNull();

    // Legacy order remains retryable because cancellation_reason is not stamped as payment_expired
    $this->mock(MidtransSnapClient::class, function ($mock) use ($legacyOrder) {
        $mock->shouldReceive('getSnapToken')
            ->once()
            ->withArgs(fn (array $params): bool => $params['transaction_details']['order_id'] === "{$legacyOrder->order_number}-2")
            ->andReturn('snap-token-legacy-retry');
    });

    $this->actingAs($user, 'sanctum')
        ->postJson('/api/payments', ['order_id' => $legacyOrder->id])
        ->assertStatus(201)
        ->assertJsonPath('data.snap_token', 'snap-token-legacy-retry')
        ->assertJsonPath('data.payment.attempt_number', 2)
        ->assertJsonPath('data.payment.midtrans_order_id', "{$legacyOrder->order_number}-2");

    expect($legacyOrder->fresh()->status)->toBe('pending')
        ->and($legacyOrder->fresh()->cancelled_at)->toBeNull()
        ->and($legacyOrder->fresh()->cancellation_reason)->toBeNull();

    Queue::assertNothingPushed();
});

it('Phase 10.9.3 GAP-1 cancelOrder memakai evaluateCancellationBlockReason untuk FAILED bertoken dan PENDING lewat grace period', function () {
    $now = Carbon::parse('2026-12-19 10:00:00', config('app.timezone'));
    Carbon::setTestNow($now);

    $user = User::factory()->create();
    $product = makePhase108Product(25000);

    // 1. FAILED payment with non-empty snap_token must fail-closed on cancellation with "dibatalkan" copy
    $failedWithTokenOrder = makePhase108Order($user, $product, [
        'status' => 'pending',
        'expires_at' => $now->copy()->addMinutes(10),
    ]);
    Payment::create([
        'order_id' => $failedWithTokenOrder->id,
        'attempt_number' => 1,
        'midtrans_order_id' => $failedWithTokenOrder->order_number,
        'snap_token' => 'failed-attempt-token-still-present',
        'amount' => 25000,
        'status' => PaymentStatus::FAILED,
        'provider_status' => 'gateway_error',
    ]);

    $this->actingAs($user, 'sanctum')
        ->getJson("/api/orders/{$failedWithTokenOrder->id}")
        ->assertOk()
        ->assertJsonPath('data.can_cancel', false);

    $cancelFailedRes = $this->actingAs($user, 'sanctum')
        ->postJson("/api/orders/{$failedWithTokenOrder->id}/cancel")
        ->assertStatus(409);

    expect((string) $cancelFailedRes->json('message'))
        ->not->toContain('dikedaluwarsakan')
        ->and($failedWithTokenOrder->fresh()->status)->toBe('pending');

    // 2. PENDING payment whose snap_session_expires_at + grace already elapsed still cannot be manually cancelled
    $pendingPastGraceOrder = makePhase108Order($user, $product, [
        'status' => 'pending',
        'expires_at' => $now->copy()->addMinutes(10),
    ]);
    Payment::create([
        'order_id' => $pendingPastGraceOrder->id,
        'attempt_number' => 1,
        'midtrans_order_id' => $pendingPastGraceOrder->order_number,
        'snap_token' => 'pending-session-past-grace',
        'snap_session_expires_at' => $now->copy()->subMinutes(10),
        'amount' => 25000,
        'status' => PaymentStatus::PENDING,
        'provider_status' => 'pending',
    ]);

    $this->actingAs($user, 'sanctum')
        ->getJson("/api/orders/{$pendingPastGraceOrder->id}")
        ->assertOk()
        ->assertJsonPath('data.can_cancel', false);

    $cancelPendingRes = $this->actingAs($user, 'sanctum')
        ->postJson("/api/orders/{$pendingPastGraceOrder->id}/cancel")
        ->assertStatus(409);

    expect((string) $cancelPendingRes->json('message'))
        ->not->toContain('dikedaluwarsakan')
        ->and($pendingPastGraceOrder->fresh()->status)->toBe('pending');
});

it('Phase 10.9.3 GAP-2 menolak retry pembayaran baru dan pembatalan pada order pending yang memiliki marker late_settlement_requires_review', function () {
    Queue::fake();
    $now = Carbon::parse('2026-12-19 10:15:00', config('app.timezone'));
    Carbon::setTestNow($now);

    $user = User::factory()->create();
    $product = makePhase108Product(30000);
    $order = makePhase108Order($user, $product, [
        'status' => 'pending',
        'expires_at' => $now->copy()->addMinutes(10),
    ]);
    Payment::create([
        'order_id' => $order->id,
        'attempt_number' => 1,
        'midtrans_order_id' => $order->order_number,
        'amount' => 30000,
        'status' => PaymentStatus::EXPIRED,
        'provider_status' => Payment::PROVIDER_STATUS_LATE_SETTLEMENT,
    ]);

    $this->mock(MidtransSnapClient::class, function ($mock) {
        $mock->shouldNotReceive('getSnapToken');
    });

    $this->actingAs($user, 'sanctum')
        ->getJson("/api/orders/{$order->id}")
        ->assertOk()
        ->assertJsonPath('data.can_cancel', false)
        ->assertJsonPath('data.late_settlement_detected', true);

    $this->actingAs($user, 'sanctum')
        ->postJson('/api/payments', ['order_id' => $order->id])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['order_id']);

    $this->actingAs($user, 'sanctum')
        ->postJson("/api/orders/{$order->id}/cancel")
        ->assertStatus(409);

    expect(Payment::where('order_id', $order->id)->count())->toBe(1)
        ->and($order->fresh()->status)->toBe('pending');

    Queue::assertNothingPushed();
});

it('Phase 10.9.3 E2E full lifecycle order -> snap -> settlement -> late expire -> refund race during fulfillment -> reconciliation idempotent', function () {
    Queue::fake();
    config(['services.midtrans.server_key' => 'SB-Mid-server-e2e-test']);

    $now = Carbon::parse('2026-12-19 11:00:00', config('app.timezone'));
    Carbon::setTestNow($now);

    $user = User::factory()->create();
    $product = makePhase108Product(45000);

    // B1: Create order via API -> server computes expires_at
    $createOrderRes = $this->actingAs($user, 'sanctum')
        ->postJson('/api/orders', [
            'game_id' => $product->game_id,
            'product_id' => $product->id,
            'game_account_id' => '987654321',
        ])
        ->assertStatus(201);

    $order = Order::findOrFail((int) $createOrderRes->json('data.id'));
    expect($order->status)->toBe('pending')
        ->and($order->expires_at)->not->toBeNull();

    // B1: Create first Snap payment -> anchored before HTTP call and <= order expires_at
    $capturedExpiryDuration = null;
    $this->mock(MidtransSnapClient::class, function ($mock) use (&$capturedExpiryDuration) {
        $mock->shouldReceive('getSnapToken')
            ->once()
            ->withArgs(function (array $params) use (&$capturedExpiryDuration): bool {
                $capturedExpiryDuration = $params['expiry']['duration'] ?? null;

                return true;
            })
            ->andReturn('e2e-snap-token-1');

        $mock->shouldNotReceive('getTransactionStatus');
    });

    $paymentRes = $this->actingAs($user, 'sanctum')
        ->postJson('/api/payments', ['order_id' => $order->id])
        ->assertStatus(201)
        ->assertJsonPath('data.snap_token', 'e2e-snap-token-1');

    $payment = Payment::findOrFail((int) $paymentRes->json('data.payment.id'));
    expect($capturedExpiryDuration)->toBeGreaterThanOrEqual(5)
        ->and($payment->snap_session_expires_at)->not->toBeNull()
        ->and($payment->snap_session_expires_at->lte($order->expires_at))->toBeTrue();

    // B2: Valid settlement webhook -> PAID + order paid + ProcessTopUp dispatched afterCommit
    $sign = static fn (string $orderId, string $grossAmount): string => hash('sha512', $orderId.'200'.$grossAmount.'SB-Mid-server-e2e-test');
    $settlementPayload = [
        'order_id' => $payment->midtrans_order_id,
        'status_code' => '200',
        'gross_amount' => '45000.00',
        'currency' => 'IDR',
        'transaction_status' => 'settlement',
        'transaction_id' => 'mid-e2e-tx-1',
        'payment_type' => 'qris',
        'signature_key' => $sign($payment->midtrans_order_id, '45000.00'),
    ];

    $this->postJson('/api/webhooks/payment', $settlementPayload)->assertOk();
    expect($payment->fresh()->status)->toBe(PaymentStatus::PAID)
        ->and($order->fresh()->status)->toBe('paid');
    Queue::assertPushed(ProcessTopUp::class, 1);

    // B2: Duplicate settlement and late expire webhooks cannot duplicate dispatch or downgrade PAID
    $this->postJson('/api/webhooks/payment', $settlementPayload)->assertOk();
    $this->postJson('/api/webhooks/payment', [
        'order_id' => $payment->midtrans_order_id,
        'status_code' => '200',
        'gross_amount' => '45000.00',
        'currency' => 'IDR',
        'transaction_status' => 'expire',
        'transaction_id' => 'mid-e2e-tx-1',
        'payment_type' => 'qris',
        'signature_key' => $sign($payment->midtrans_order_id, '45000.00'),
    ])->assertOk();
    Queue::assertPushed(ProcessTopUp::class, 1);
    expect($payment->fresh()->status)->toBe(PaymentStatus::PAID)
        ->and($order->fresh()->status)->toBe('paid');

    // B7: Refund webhook arrives mid-flight during ProcessTopUp::handle() provider call
    $provider = Mockery::mock(TopUpProviderInterface::class);
    $provider->shouldReceive('process')
        ->once()
        ->andReturnUsing(function () use ($payment, $sign): array {
            $this->postJson('/api/webhooks/payment', [
                'order_id' => $payment->midtrans_order_id,
                'status_code' => '200',
                'gross_amount' => '45000.00',
                'currency' => 'IDR',
                'transaction_status' => 'refund',
                'transaction_id' => 'mid-e2e-tx-1',
                'payment_type' => 'qris',
                'signature_key' => $sign($payment->midtrans_order_id, '45000.00'),
            ])->assertOk();

            return [
                'status' => 'success',
                'provider_reference_id' => 'MOCK-E2E-1',
                'response_payload' => ['provider' => 'mock', 'is_simulated' => true],
            ];
        });

    (new ProcessTopUp($order->fresh()))->handle($provider);

    $topUp = TopUpTransaction::where('order_id', $order->id)->firstOrFail();
    expect($payment->fresh()->status)->toBe(PaymentStatus::REFUNDED)
        ->and($topUp->reconciliation_required)->toBeTrue()
        ->and($topUp->status)->toBe('success');

    // B7: Subsequent reconciliation returns already_reconciled without calling gateway or re-dispatching fulfillment
    $reconResult = app(PaymentReconciliationService::class)->reconcile(paymentId: $payment->id);
    expect($reconResult['outcome'])->toBe('already_reconciled')
        ->and($payment->fresh()->status)->toBe(PaymentStatus::REFUNDED);

    Queue::assertPushed(ProcessTopUp::class, 1);
});
