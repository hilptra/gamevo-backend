<?php

use App\Enums\PaymentStatus;
use App\Models\Game;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\User;

it('menolak guest dan customer mengakses endpoint admin payments serta tidak menyediakan mutasi', function () {
    $customer = User::factory()->create();
    $order = Order::create([
        'order_number' => 'ORD-PAY-AUTH-A',
        'user_id' => $customer->id,
        'product_id' => Product::factory()->create()->id,
        'game_account_id' => '112233',
        'product_name_snapshot' => '86 Diamonds',
        'price_snapshot' => 20000,
        'status' => 'pending',
    ]);
    $payment = Payment::create([
        'order_id' => $order->id,
        'attempt_number' => 1,
        'midtrans_order_id' => 'PAY-AUTH-A',
        'amount' => 20000,
        'status' => PaymentStatus::PENDING->value,
    ]);

    $this->getJson('/api/admin/payments')->assertStatus(401);
    $this->getJson("/api/admin/payments/{$payment->id}")->assertStatus(401);

    $this->actingAs($customer, 'sanctum')->getJson('/api/admin/payments')->assertStatus(403);
    $this->actingAs($customer, 'sanctum')->getJson("/api/admin/payments/{$payment->id}")->assertStatus(403);

    $admin = User::factory()->admin()->create();
    $this->actingAs($admin, 'sanctum')->postJson('/api/admin/payments', [])->assertStatus(405);
    $this->actingAs($admin, 'sanctum')->patchJson("/api/admin/payments/{$payment->id}", [])->assertStatus(405);
    $this->actingAs($admin, 'sanctum')->deleteJson("/api/admin/payments/{$payment->id}")->assertStatus(405);
});

it('menampilkan daftar payment dengan search, filter status, payment_method, date range, pagination, dan metadata', function () {
    $admin = User::factory()->admin()->create();
    $alice = User::factory()->create(['name' => 'Alice Buyer', 'email' => 'alicebuyer@example.com']);
    $bob = User::factory()->create(['name' => 'Bob Buyer', 'email' => 'bobbier@example.com']);

    $game = Game::factory()->create(['name' => 'Mobile Legends', 'slug' => 'mobile-legends']);
    $product = Product::factory()->create(['game_id' => $game->id, 'name' => '86 Diamonds', 'price' => 20000]);

    $order1 = Order::create([
        'order_number' => 'ORD-PAY-AAA',
        'user_id' => $alice->id,
        'product_id' => $product->id,
        'game_account_id' => 'ACC-A',
        'product_name_snapshot' => '86 Diamonds',
        'price_snapshot' => 20000,
        'status' => 'success',
    ]);
    $pay1 = Payment::create([
        'order_id' => $order1->id,
        'attempt_number' => 1,
        'payment_method' => 'qris',
        'midtrans_order_id' => 'MID-AAA-ONE',
        'midtrans_transaction_id' => 'TX-ALPHA-ONE',
        'amount' => 20000,
        'status' => PaymentStatus::PAID->value,
        'provider_status' => 'settlement',
        'fraud_status' => 'accept',
        'snap_token' => 'secret-snap-token-a',
        'paid_at' => now()->subDays(4),
    ]);
    $pay1->forceFill(['created_at' => now()->subDays(4)])->saveQuietly();

    $order2 = Order::create([
        'order_number' => 'ORD-PAY-BBB',
        'user_id' => $bob->id,
        'product_id' => $product->id,
        'game_account_id' => 'ACC-B',
        'product_name_snapshot' => '86 Diamonds',
        'price_snapshot' => 20000,
        'status' => 'pending',
    ]);
    $pay2 = Payment::create([
        'order_id' => $order2->id,
        'attempt_number' => 1,
        'payment_method' => 'bank_transfer',
        'midtrans_order_id' => 'MID-BBB-TWO',
        'midtrans_transaction_id' => 'TX-BETA-TWO',
        'amount' => 20000,
        'status' => PaymentStatus::EXPIRED->value,
        'provider_status' => 'expire',
        'snap_token' => 'secret-snap-token-b',
    ]);
    $pay2->forceFill(['created_at' => now()->subDay()])->saveQuietly();

    // List & per_page max clamp
    $list = $this->actingAs($admin, 'sanctum')
        ->getJson('/api/admin/payments?per_page=100')
        ->assertStatus(200)
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('meta.per_page', 50)
        ->assertJsonPath('data.0.id', $pay2->id)
        ->assertJsonPath('data.1.id', $pay1->id);

    expect($list->json('meta.filters.statuses'))->toContain('pending', 'paid', 'challenged', 'refunded');
    expect($list->json('meta.filters.payment_methods'))->toContain('qris', 'bank_transfer');
    expect($list->json('data.0'))->not->toHaveKey('snap_token');

    // Search by order_number, midtrans_order_id, midtrans_transaction_id, numeric payment ID, customer email
    $this->actingAs($admin, 'sanctum')->getJson('/api/admin/payments?q=ORD-PAY-AAA')->assertStatus(200)->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $pay1->id);
    $this->actingAs($admin, 'sanctum')->getJson('/api/admin/payments?q=MID-BBB-TWO')->assertStatus(200)->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $pay2->id);
    $this->actingAs($admin, 'sanctum')->getJson('/api/admin/payments?q=TX-ALPHA-ONE')->assertStatus(200)->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $pay1->id);
    $this->actingAs($admin, 'sanctum')->getJson("/api/admin/payments?q={$pay1->id}")->assertStatus(200)->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $pay1->id);
    $this->actingAs($admin, 'sanctum')->getJson('/api/admin/payments?q=bobbier@example.com')->assertStatus(200)->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $pay2->id);

    // Filter status & payment_method
    $this->actingAs($admin, 'sanctum')->getJson('/api/admin/payments?status=paid')->assertStatus(200)->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $pay1->id);
    $this->actingAs($admin, 'sanctum')->getJson('/api/admin/payments?payment_method=bank_transfer')->assertStatus(200)->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $pay2->id);

    // Filter date range
    $fromDate = now()->subDays(2)->format('Y-m-d');
    $toDate = now()->format('Y-m-d');
    $this->actingAs($admin, 'sanctum')
        ->getJson("/api/admin/payments?from={$fromDate}&to={$toDate}")
        ->assertStatus(200)
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $pay2->id);
});

it('memfilter needs_reconciliation secara akurat sesuai kondisi payment lifecycle', function () {
    $admin = User::factory()->admin()->create();
    $customer = User::factory()->create();
    $product = Product::factory()->create();

    $makeOrder = fn (string $num, string $status = 'pending') => Order::create([
        'order_number' => $num,
        'user_id' => $customer->id,
        'product_id' => $product->id,
        'game_account_id' => 'ACC-REC',
        'product_name_snapshot' => $product->name,
        'price_snapshot' => $product->price,
        'status' => $status,
    ]);

    // 1. Challenged
    Payment::create([
        'order_id' => $makeOrder('ORD-PREC-A')->id,
        'attempt_number' => 1,
        'midtrans_order_id' => 'PAY-PREC-A',
        'amount' => 20000,
        'status' => PaymentStatus::CHALLENGED->value,
    ]);

    // 2. snap_uncertain
    Payment::create([
        'order_id' => $makeOrder('ORD-PREC-B')->id,
        'attempt_number' => 1,
        'midtrans_order_id' => 'PAY-PREC-B',
        'amount' => 20000,
        'status' => PaymentStatus::PENDING->value,
        'provider_status' => 'snap_uncertain',
    ]);

    // 3. Stale requesting_snap
    Payment::create([
        'order_id' => $makeOrder('ORD-PREC-C')->id,
        'attempt_number' => 1,
        'midtrans_order_id' => 'PAY-PREC-C',
        'amount' => 20000,
        'status' => PaymentStatus::PENDING->value,
        'provider_status' => 'requesting_snap',
        'snap_requested_at' => now()->subSeconds(90),
    ]);

    // 4. Late settlement (PAID while order is expired)
    Payment::create([
        'order_id' => $makeOrder('ORD-PREC-D', 'expired')->id,
        'attempt_number' => 1,
        'midtrans_order_id' => 'PAY-PREC-D',
        'amount' => 20000,
        'status' => PaymentStatus::PAID->value,
    ]);

    // 5. Normal paid payment
    $clean = Payment::create([
        'order_id' => $makeOrder('ORD-PCLEAN-A', 'success')->id,
        'attempt_number' => 1,
        'midtrans_order_id' => 'PAY-PCLEAN-A',
        'amount' => 20000,
        'status' => PaymentStatus::PAID->value,
    ]);

    $this->actingAs($admin, 'sanctum')
        ->getJson('/api/admin/payments?needs_reconciliation=true')
        ->assertStatus(200)
        ->assertJsonCount(4, 'data');

    $this->actingAs($admin, 'sanctum')
        ->getJson('/api/admin/payments?needs_reconciliation=false')
        ->assertStatus(200)
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $clean->id)
        ->assertJsonPath('data.0.needs_reconciliation', false);
});

it('menampilkan detail payment beserta order, customer, sibling attempts, tanpa membocorkan data sensitif, dan 404 untuk ID invalid', function () {
    $admin = User::factory()->admin()->create();
    $customer = User::factory()->create(['name' => 'Detail Buyer', 'email' => 'detailbuyer@example.com']);
    $game = Game::factory()->create(['name' => 'Valorant', 'slug' => 'valorant']);
    $product = Product::factory()->create(['game_id' => $game->id, 'name' => '125 VP', 'price' => 15000]);

    $order = Order::create([
        'order_number' => 'ORD-PDET-AAA',
        'user_id' => $customer->id,
        'product_id' => $product->id,
        'game_account_id' => 'Val#1234',
        'product_name_snapshot' => '125 VP',
        'price_snapshot' => 15000,
        'status' => 'expired',
    ]);

    Payment::create([
        'order_id' => $order->id,
        'attempt_number' => 1,
        'midtrans_order_id' => 'PAY-PDET-1',
        'amount' => 15000,
        'status' => PaymentStatus::EXPIRED->value,
        'snap_token' => 'secret-snap-1',
    ]);

    $payment = Payment::create([
        'order_id' => $order->id,
        'attempt_number' => 2,
        'payment_method' => 'qris',
        'midtrans_order_id' => 'PAY-PDET-2',
        'midtrans_transaction_id' => 'TX-PDET-2',
        'amount' => 15000,
        'status' => PaymentStatus::PAID->value,
        'provider_status' => 'settlement',
        'fraud_status' => 'accept',
        'snap_token' => 'secret-snap-2',
        'paid_at' => now(),
    ]);

    $detail = $this->actingAs($admin, 'sanctum')
        ->getJson("/api/admin/payments/{$payment->id}")
        ->assertStatus(200)
        ->assertJsonPath('data.id', $payment->id)
        ->assertJsonPath('data.attempt_number', 2)
        ->assertJsonPath('data.has_snap_token', true)
        ->assertJsonPath('data.needs_reconciliation', true)
        ->assertJsonPath('data.reconciliation_reason', 'late_settlement')
        ->assertJsonPath('data.order.order_number', 'ORD-PDET-AAA')
        ->assertJsonPath('data.order.customer.email', 'detailbuyer@example.com')
        ->assertJsonPath('data.order.product.game.slug', 'valorant')
        ->assertJsonCount(2, 'data.order_attempts');

    expect($detail->json('data'))->not->toHaveKey('snap_token');
    expect($detail->json('data.order_attempts.0'))->not->toHaveKey('snap_token');
    expect($detail->json('data.order_attempts.1'))->not->toHaveKey('snap_token');

    // 404 for nonexistent & non-numeric payment ID
    $this->actingAs($admin, 'sanctum')->getJson('/api/admin/payments/999999')->assertStatus(404);
    $this->actingAs($admin, 'sanctum')->getJson('/api/admin/payments/not-a-number')->assertStatus(404);

    // Read-only: payment and order unchanged
    expect($payment->fresh()->status)->toBe(PaymentStatus::PAID);
    expect($order->fresh()->status)->toBe('expired');
});
