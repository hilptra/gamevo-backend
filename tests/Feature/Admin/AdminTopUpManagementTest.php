<?php

use App\Enums\PaymentStatus;
use App\Models\Game;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\TopUpTransaction;
use App\Models\User;

it('menolak guest dan customer mengakses endpoint admin top-ups serta tidak menyediakan mutasi', function () {
    $customer = User::factory()->create();
    $order = Order::create([
        'order_number' => 'ORD-TU-AUTH-A',
        'user_id' => $customer->id,
        'product_id' => Product::factory()->create()->id,
        'game_account_id' => 'ACC-TU-A',
        'product_name_snapshot' => '86 Diamonds',
        'price_snapshot' => 20000,
        'status' => 'paid',
    ]);
    $tx = TopUpTransaction::create([
        'order_id' => $order->id,
        'provider' => 'mock',
        'status' => 'pending',
    ]);

    $this->getJson('/api/admin/top-ups')->assertStatus(401);
    $this->getJson("/api/admin/top-ups/{$tx->id}")->assertStatus(401);

    $this->actingAs($customer, 'sanctum')->getJson('/api/admin/top-ups')->assertStatus(403);
    $this->actingAs($customer, 'sanctum')->getJson("/api/admin/top-ups/{$tx->id}")->assertStatus(403);

    $admin = User::factory()->admin()->create();
    $this->actingAs($admin, 'sanctum')->postJson('/api/admin/top-ups', [])->assertStatus(405);
    $this->actingAs($admin, 'sanctum')->patchJson("/api/admin/top-ups/{$tx->id}", [])->assertStatus(405);
    $this->actingAs($admin, 'sanctum')->deleteJson("/api/admin/top-ups/{$tx->id}")->assertStatus(405);
});

it('menampilkan daftar top-up transactions dengan search, filter status, provider, reconciliation_required, date range, dan pagination', function () {
    $admin = User::factory()->admin()->create();
    $alice = User::factory()->create(['name' => 'Alice TopUp', 'email' => 'alicetu@example.com']);
    $bob = User::factory()->create(['name' => 'Bob TopUp', 'email' => 'bobtu@example.com']);

    $game = Game::factory()->create(['name' => 'Free Fire', 'slug' => 'free-fire']);
    $product = Product::factory()->create(['game_id' => $game->id, 'name' => '70 Diamonds', 'price' => 10000]);

    $order1 = Order::create([
        'order_number' => 'ORD-TU-AAA',
        'user_id' => $alice->id,
        'product_id' => $product->id,
        'game_account_id' => 'FF-ACC-ALPHA',
        'product_name_snapshot' => '70 Diamonds',
        'price_snapshot' => 10000,
        'status' => 'success',
    ]);
    $tx1 = TopUpTransaction::create([
        'order_id' => $order1->id,
        'provider' => 'mock',
        'provider_reference_id' => 'REF-ALPHA-ONE',
        'idempotency_key' => 'secret-idem-a',
        'status' => 'success',
        'request_payload' => ['api_key' => 'secret-a'],
        'response_payload' => ['raw' => 'internal-a'],
        'attempt_count' => 1,
        'submitted_at' => now()->subDays(4),
        'reconciliation_required' => false,
    ]);
    $tx1->forceFill(['created_at' => now()->subDays(4)])->saveQuietly();

    $order2 = Order::create([
        'order_number' => 'ORD-TU-BBB',
        'user_id' => $bob->id,
        'product_id' => $product->id,
        'game_account_id' => 'FF-ACC-BETA',
        'product_name_snapshot' => '70 Diamonds',
        'price_snapshot' => 10000,
        'status' => 'processing',
    ]);
    $tx2 = TopUpTransaction::create([
        'order_id' => $order2->id,
        'provider' => 'digiflazz',
        'provider_reference_id' => 'REF-BETA-TWO',
        'idempotency_key' => 'secret-idem-b',
        'status' => 'reconciling',
        'request_payload' => ['api_key' => 'secret-b'],
        'response_payload' => ['raw' => 'internal-b'],
        'attempt_count' => 2,
        'submitted_at' => now()->subDay(),
        'reconciliation_required' => true,
    ]);
    $tx2->forceFill(['created_at' => now()->subDay()])->saveQuietly();

    $list = $this->actingAs($admin, 'sanctum')
        ->getJson('/api/admin/top-ups?per_page=100')
        ->assertStatus(200)
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('meta.per_page', 50)
        ->assertJsonPath('data.0.id', $tx2->id)
        ->assertJsonPath('data.1.id', $tx1->id);

    expect($list->json('meta.filters.statuses'))->toContain('pending', 'in_flight', 'reconciling', 'success', 'failed');
    expect($list->json('meta.filters.providers'))->toContain('mock', 'digiflazz');
    expect($list->json('data.0'))->not->toHaveKey('request_payload');
    expect($list->json('data.0'))->not->toHaveKey('response_payload');
    expect($list->json('data.0'))->not->toHaveKey('idempotency_key');

    // Search provider_reference_id, order_number, game_account_id, numeric ID, customer email
    $this->actingAs($admin, 'sanctum')->getJson('/api/admin/top-ups?q=REF-ALPHA-ONE')->assertStatus(200)->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $tx1->id);
    $this->actingAs($admin, 'sanctum')->getJson('/api/admin/top-ups?q=ORD-TU-BBB')->assertStatus(200)->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $tx2->id);
    $this->actingAs($admin, 'sanctum')->getJson('/api/admin/top-ups?q=FF-ACC-ALPHA')->assertStatus(200)->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $tx1->id);
    $this->actingAs($admin, 'sanctum')->getJson("/api/admin/top-ups?q={$tx1->id}")->assertStatus(200)->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $tx1->id);
    $this->actingAs($admin, 'sanctum')->getJson('/api/admin/top-ups?q=bobtu@example.com')->assertStatus(200)->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $tx2->id);

    // Filter status, provider, reconciliation_required
    $this->actingAs($admin, 'sanctum')->getJson('/api/admin/top-ups?status=reconciling')->assertStatus(200)->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $tx2->id);
    $this->actingAs($admin, 'sanctum')->getJson('/api/admin/top-ups?provider=mock')->assertStatus(200)->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $tx1->id);
    $this->actingAs($admin, 'sanctum')->getJson('/api/admin/top-ups?reconciliation_required=true')->assertStatus(200)->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $tx2->id);
    $this->actingAs($admin, 'sanctum')->getJson('/api/admin/top-ups?reconciliation_required=false')->assertStatus(200)->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $tx1->id);

    // Date range
    $fromDate = now()->subDays(2)->format('Y-m-d');
    $toDate = now()->format('Y-m-d');
    $this->actingAs($admin, 'sanctum')
        ->getJson("/api/admin/top-ups?from={$fromDate}&to={$toDate}")
        ->assertStatus(200)
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $tx2->id);
});

it('menampilkan detail top-up transaction tanpa payload/credential sensitif, 404 untuk ID invalid, dan tidak mengubah data', function () {
    $admin = User::factory()->admin()->create();
    $customer = User::factory()->create(['name' => 'Detail TU', 'email' => 'detailtu@example.com']);
    $game = Game::factory()->create(['name' => 'PUBG Mobile', 'slug' => 'pubg-mobile']);
    $product = Product::factory()->create(['game_id' => $game->id, 'name' => '60 UC', 'price' => 15000]);

    $order = Order::create([
        'order_number' => 'ORD-TUDET-AAA',
        'user_id' => $customer->id,
        'product_id' => $product->id,
        'game_account_id' => 'PUBG-123',
        'game_server_id' => 'SEA',
        'product_name_snapshot' => '60 UC',
        'price_snapshot' => 15000,
        'status' => 'paid',
    ]);

    $payment = Payment::create([
        'order_id' => $order->id,
        'attempt_number' => 1,
        'payment_method' => 'qris',
        'midtrans_order_id' => 'PAY-TUDET-1',
        'amount' => 15000,
        'status' => PaymentStatus::PAID->value,
        'snap_token' => 'secret-snap',
        'paid_at' => now(),
    ]);

    $tx = TopUpTransaction::create([
        'order_id' => $order->id,
        'provider' => 'mock',
        'provider_reference_id' => 'MOCK-TUDET-1',
        'idempotency_key' => 'secret-idem-key',
        'status' => 'failed',
        'request_payload' => ['secret_header' => 'xyz'],
        'response_payload' => ['raw_error' => 'internal'],
        'attempt_count' => 3,
        'submitted_at' => now(),
        'reconciliation_required' => true,
    ]);

    $detail = $this->actingAs($admin, 'sanctum')
        ->getJson("/api/admin/top-ups/{$tx->id}")
        ->assertStatus(200)
        ->assertJsonPath('data.id', $tx->id)
        ->assertJsonPath('data.provider', 'mock')
        ->assertJsonPath('data.provider_reference_id', 'MOCK-TUDET-1')
        ->assertJsonPath('data.attempt_count', 3)
        ->assertJsonPath('data.reconciliation_required', true)
        ->assertJsonPath('data.needs_reconciliation', true)
        ->assertJsonPath('data.order.order_number', 'ORD-TUDET-AAA')
        ->assertJsonPath('data.order.customer.email', 'detailtu@example.com')
        ->assertJsonPath('data.order.product.game.slug', 'pubg-mobile')
        ->assertJsonPath('data.order.latest_payment.id', $payment->id);

    expect($detail->json('data'))->not->toHaveKey('request_payload');
    expect($detail->json('data'))->not->toHaveKey('response_payload');
    expect($detail->json('data'))->not->toHaveKey('idempotency_key');
    expect($detail->json('data.order.latest_payment'))->not->toHaveKey('snap_token');

    // 404 on missing or non-numeric ID
    $this->actingAs($admin, 'sanctum')->getJson('/api/admin/top-ups/999999')->assertStatus(404);
    $this->actingAs($admin, 'sanctum')->getJson('/api/admin/top-ups/not-a-number')->assertStatus(404);

    // Read-only: data unchanged
    expect($tx->fresh()->status)->toBe('failed');
    expect($order->fresh()->status)->toBe('paid');
    expect($payment->fresh()->status)->toBe(PaymentStatus::PAID);
});
