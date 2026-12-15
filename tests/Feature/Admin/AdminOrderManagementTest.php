<?php

use App\Enums\PaymentStatus;
use App\Models\Game;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\TopUpTransaction;
use App\Models\User;

it('menolak guest dan customer mengakses endpoint admin orders', function () {
    $customer = User::factory()->create();
    $order = Order::create([
        'order_number' => 'ORD-ADM-AUTH-1',
        'user_id' => $customer->id,
        'product_id' => Product::factory()->create()->id,
        'game_account_id' => '112233',
        'product_name_snapshot' => '86 Diamonds',
        'price_snapshot' => 20000,
        'status' => 'pending',
    ]);

    $this->getJson('/api/admin/orders')->assertStatus(401);
    $this->getJson("/api/admin/orders/{$order->id}")->assertStatus(401);

    $this->actingAs($customer, 'sanctum')->getJson('/api/admin/orders')->assertStatus(403);
    $this->actingAs($customer, 'sanctum')->getJson("/api/admin/orders/{$order->id}")->assertStatus(403);

    // No mutation endpoints exist
    $admin = User::factory()->admin()->create();
    $this->actingAs($admin, 'sanctum')->postJson('/api/admin/orders', [])->assertStatus(405);
    $this->actingAs($admin, 'sanctum')->patchJson("/api/admin/orders/{$order->id}", [])->assertStatus(405);
    $this->actingAs($admin, 'sanctum')->deleteJson("/api/admin/orders/{$order->id}")->assertStatus(405);
});

it('menampilkan daftar semua order dengan search, filter status, filter tanggal, pagination, dan metadata', function () {
    $admin = User::factory()->admin()->create();
    $alice = User::factory()->create(['name' => 'Alice Gamer', 'email' => 'alice@example.com']);
    $bob = User::factory()->create(['name' => 'Bob Player', 'email' => 'bob@example.com']);

    $game = Game::factory()->create(['name' => 'Mobile Legends', 'slug' => 'mobile-legends']);
    $product = Product::factory()->create(['game_id' => $game->id, 'name' => '86 Diamonds', 'price' => 20000]);

    $order1 = Order::create([
        'order_number' => 'ORD-SEARCH-AAA',
        'user_id' => $alice->id,
        'product_id' => $product->id,
        'game_account_id' => 'ACC-ALICE-XX',
        'product_name_snapshot' => '86 Diamonds',
        'price_snapshot' => 20000,
        'status' => 'success',
    ]);
    $order1->forceFill(['created_at' => now()->subDays(5)])->saveQuietly();

    Payment::create([
        'order_id' => $order1->id,
        'attempt_number' => 1,
        'midtrans_order_id' => 'PAY-ORD1-1',
        'amount' => 20000,
        'status' => PaymentStatus::PAID->value,
        'snap_token' => 'secret-snap-token-1',
        'paid_at' => now()->subDays(5),
    ]);

    TopUpTransaction::create([
        'order_id' => $order1->id,
        'provider' => 'mock',
        'provider_reference_id' => 'REF-1',
        'idempotency_key' => 'secret-idem-1',
        'status' => 'success',
        'request_payload' => ['secret_header' => 'abc'],
        'response_payload' => ['raw_provider' => 'ok'],
        'attempt_count' => 1,
        'submitted_at' => now()->subDays(5),
        'reconciliation_required' => false,
    ]);

    $order2 = Order::create([
        'order_number' => 'ORD-SEARCH-BBB',
        'user_id' => $bob->id,
        'product_id' => $product->id,
        'game_account_id' => 'ACC-BOB-YY',
        'product_name_snapshot' => '86 Diamonds',
        'price_snapshot' => 20000,
        'status' => 'paid',
    ]);
    $order2->forceFill(['created_at' => now()->subDays(1)])->saveQuietly();

    Payment::create([
        'order_id' => $order2->id,
        'attempt_number' => 1,
        'midtrans_order_id' => 'PAY-ORD2-1',
        'amount' => 20000,
        'status' => PaymentStatus::PAID->value,
        'snap_token' => 'secret-snap-token-2',
    ]);

    TopUpTransaction::create([
        'order_id' => $order2->id,
        'provider' => 'mock',
        'idempotency_key' => 'secret-idem-2',
        'status' => 'failed',
        'attempt_count' => 1,
        'reconciliation_required' => false,
    ]);

    // List & pagination cap (per_page > 50 clamped to 50)
    $list = $this->actingAs($admin, 'sanctum')
        ->getJson('/api/admin/orders?per_page=100')
        ->assertStatus(200)
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('meta.per_page', 50)
        ->assertJsonPath('data.0.id', $order2->id)
        ->assertJsonPath('data.1.id', $order1->id);

    expect($list->json('meta.filters.order_statuses'))->toContain('pending', 'success');
    expect($list->json('meta.filters.payment_statuses'))->toContain('paid', 'challenged');
    expect($list->json('meta.filters.top_up_statuses'))->toContain('reconciling', 'success');

    // Search by order_number, numeric ID, game_account_id, customer name, customer email
    $this->actingAs($admin, 'sanctum')->getJson('/api/admin/orders?q=ORD-SEARCH-AAA')->assertStatus(200)->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $order1->id);
    $this->actingAs($admin, 'sanctum')->getJson("/api/admin/orders?q={$order1->id}")->assertStatus(200)->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $order1->id);
    $this->actingAs($admin, 'sanctum')->getJson('/api/admin/orders?q=ACC-BOB-YY')->assertStatus(200)->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $order2->id);
    $this->actingAs($admin, 'sanctum')->getJson('/api/admin/orders?q=Alice')->assertStatus(200)->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $order1->id);
    $this->actingAs($admin, 'sanctum')->getJson('/api/admin/orders?q=bob@example.com')->assertStatus(200)->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $order2->id);

    // Filter by status, payment_status, top_up_status
    $this->actingAs($admin, 'sanctum')->getJson('/api/admin/orders?status=success')->assertStatus(200)->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $order1->id);
    $this->actingAs($admin, 'sanctum')->getJson('/api/admin/orders?payment_status=paid')->assertStatus(200)->assertJsonCount(2, 'data');
    $this->actingAs($admin, 'sanctum')->getJson('/api/admin/orders?top_up_status=failed')->assertStatus(200)->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $order2->id);

    // Filter from/to
    $fromDate = now()->subDays(2)->format('Y-m-d');
    $toDate = now()->format('Y-m-d');
    $this->actingAs($admin, 'sanctum')
        ->getJson("/api/admin/orders?from={$fromDate}&to={$toDate}")
        ->assertStatus(200)
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $order2->id);
});

it('memfilter needs_reconciliation secara akurat sesuai logika dashboard', function () {
    $admin = User::factory()->admin()->create();
    $customer = User::factory()->create();
    $product = Product::factory()->create();

    $makeOrder = fn (string $num, string $status = 'pending') => Order::create([
        'order_number' => $num,
        'user_id' => $customer->id,
        'product_id' => $product->id,
        'game_account_id' => '10001',
        'product_name_snapshot' => $product->name,
        'price_snapshot' => $product->price,
        'status' => $status,
    ]);

    // 1. Challenged payment
    $oChallenged = $makeOrder('ORD-REC-1');
    Payment::create([
        'order_id' => $oChallenged->id,
        'attempt_number' => 1,
        'midtrans_order_id' => 'PAY-REC-1',
        'amount' => 20000,
        'status' => PaymentStatus::CHALLENGED->value,
    ]);

    // 2. snap_uncertain payment
    $oUncertain = $makeOrder('ORD-REC-2');
    Payment::create([
        'order_id' => $oUncertain->id,
        'attempt_number' => 1,
        'midtrans_order_id' => 'PAY-REC-2',
        'amount' => 20000,
        'status' => PaymentStatus::PENDING->value,
        'provider_status' => 'snap_uncertain',
    ]);

    // 3. Stale requesting_snap payment
    $oStale = $makeOrder('ORD-REC-3');
    Payment::create([
        'order_id' => $oStale->id,
        'attempt_number' => 1,
        'midtrans_order_id' => 'PAY-REC-3',
        'amount' => 20000,
        'status' => PaymentStatus::PENDING->value,
        'provider_status' => 'requesting_snap',
        'snap_requested_at' => now()->subSeconds(90),
    ]);

    // 4. TopUp reconciliation_required = true
    $oTopUpFlag = $makeOrder('ORD-REC-4', 'paid');
    TopUpTransaction::create([
        'order_id' => $oTopUpFlag->id,
        'provider' => 'mock',
        'status' => 'failed',
        'reconciliation_required' => true,
    ]);

    // 5. TopUp status = reconciling
    $oReconciling = $makeOrder('ORD-REC-5', 'processing');
    TopUpTransaction::create([
        'order_id' => $oReconciling->id,
        'provider' => 'mock',
        'status' => 'reconciling',
        'reconciliation_required' => false,
    ]);

    // 6. Normal order (no reconciliation needed)
    $oClean = $makeOrder('ORD-CLEAN-1', 'success');
    Payment::create([
        'order_id' => $oClean->id,
        'attempt_number' => 1,
        'midtrans_order_id' => 'PAY-CLEAN-1',
        'amount' => 20000,
        'status' => PaymentStatus::PAID->value,
    ]);

    $this->actingAs($admin, 'sanctum')
        ->getJson('/api/admin/orders?needs_reconciliation=true')
        ->assertStatus(200)
        ->assertJsonCount(5, 'data');

    $this->actingAs($admin, 'sanctum')
        ->getJson('/api/admin/orders?needs_reconciliation=false')
        ->assertStatus(200)
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $oClean->id)
        ->assertJsonPath('data.0.needs_reconciliation', false);
});

it('menampilkan detail order lengkap dengan seluruh payment attempts, snapshot historis, dan tanpa data sensitif', function () {
    $admin = User::factory()->admin()->create();
    $customer = User::factory()->create(['name' => 'Detail User', 'email' => 'detail@example.com']);
    $game = Game::factory()->create(['name' => 'Valorant', 'slug' => 'valorant']);
    $product = Product::factory()->create(['game_id' => $game->id, 'name' => '125 VP', 'price' => 15000]);

    $order = Order::create([
        'order_number' => 'ORD-DETAIL-1',
        'user_id' => $customer->id,
        'product_id' => $product->id,
        'game_account_id' => 'Val#1234',
        'product_name_snapshot' => '125 VP (Old)',
        'price_snapshot' => 15000,
        'status' => 'success',
    ]);

    // Mutate product after order creation: admin order must keep historical snapshot
    $product->update(['name' => '125 VP (New)', 'price' => 25000]);

    Payment::create([
        'order_id' => $order->id,
        'attempt_number' => 1,
        'midtrans_order_id' => 'PAY-DET-1',
        'amount' => 15000,
        'status' => PaymentStatus::EXPIRED->value,
        'snap_token' => 'secret-snap-1',
    ]);
    Payment::create([
        'order_id' => $order->id,
        'attempt_number' => 2,
        'payment_method' => 'qris',
        'midtrans_order_id' => 'PAY-DET-2',
        'midtrans_transaction_id' => 'MT-TX-99',
        'amount' => 15000,
        'status' => PaymentStatus::PAID->value,
        'snap_token' => 'secret-snap-2',
        'paid_at' => now(),
    ]);

    TopUpTransaction::create([
        'order_id' => $order->id,
        'provider' => 'mock',
        'provider_reference_id' => 'MOCK-REF-2',
        'idempotency_key' => 'secret-idem-key',
        'status' => 'success',
        'request_payload' => ['api_key' => 'secret'],
        'response_payload' => ['raw' => 'internal'],
        'attempt_count' => 1,
        'submitted_at' => now(),
        'reconciliation_required' => false,
    ]);

    $detail = $this->actingAs($admin, 'sanctum')
        ->getJson("/api/admin/orders/{$order->id}")
        ->assertStatus(200)
        ->assertJsonPath('data.order_number', 'ORD-DETAIL-1')
        ->assertJsonPath('data.product_name_snapshot', '125 VP (Old)')
        ->assertJsonPath('data.price_snapshot', '15000.00')
        ->assertJsonPath('data.customer.email', 'detail@example.com')
        ->assertJsonPath('data.product.game.slug', 'valorant')
        ->assertJsonCount(2, 'data.payments')
        ->assertJsonPath('data.payments.0.attempt_number', 1)
        ->assertJsonPath('data.payments.1.attempt_number', 2)
        ->assertJsonPath('data.top_up_transaction.provider_reference_id', 'MOCK-REF-2');

    // Sensitive fields must NEVER be exposed
    expect($detail->json('data.latest_payment'))->not->toHaveKey('snap_token');
    expect($detail->json('data.payments.0'))->not->toHaveKey('snap_token');
    expect($detail->json('data.payments.1'))->not->toHaveKey('snap_token');
    expect($detail->json('data.top_up_transaction'))->not->toHaveKey('request_payload');
    expect($detail->json('data.top_up_transaction'))->not->toHaveKey('response_payload');
    expect($detail->json('data.top_up_transaction'))->not->toHaveKey('idempotency_key');

    // 404 on missing or non-numeric order ID
    $this->actingAs($admin, 'sanctum')->getJson('/api/admin/orders/999999')->assertStatus(404);
    $this->actingAs($admin, 'sanctum')->getJson('/api/admin/orders/not-a-number')->assertStatus(404);

    // Endpoint is strictly read-only
    expect($order->fresh()->status)->toBe('success');
});
