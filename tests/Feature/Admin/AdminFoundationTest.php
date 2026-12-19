<?php

use App\Enums\PaymentStatus;
use App\Models\AdminAuditLog;
use App\Models\Game;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\TopUpTransaction;
use App\Models\User;
use App\Services\Admin\AdminAuditLogger;
use Illuminate\Http\Request;

function createAdminFixtureOrder(
    User $customer,
    Product $product,
    string $orderStatus,
    float $price = 50000
): Order {
    return Order::create([
        'order_number' => 'ORD-ADM-'.uniqid(),
        'user_id' => $customer->id,
        'product_id' => $product->id,
        'game_account_id' => '123456789',
        'product_name_snapshot' => $product->name,
        'price_snapshot' => $price,
        'status' => $orderStatus,
    ]);
}

it('menolak guest mengakses admin dashboard dengan HTTP 401', function () {
    $this->getJson('/api/admin/dashboard')
        ->assertStatus(401);
});

it('menolak customer mengakses admin dashboard dengan HTTP 403', function () {
    $customer = User::factory()->create();

    $this->actingAs($customer, 'sanctum')
        ->getJson('/api/admin/dashboard')
        ->assertStatus(403)
        ->assertJsonPath('message', 'Akses ditolak. Hanya admin yang diizinkan.');
});

it('mengizinkan admin mengakses dashboard dan mengembalikan metrik agregat yang akurat tanpa mengubah data', function () {
    $admin = User::factory()->admin()->create();
    $customer = User::factory()->create();
    $game = Game::factory()->create(['requires_server_id' => false]);
    $product = Product::factory()->create(['game_id' => $game->id, 'price' => 50000]);

    // 1. Success order with PAID payment (counted in revenue)
    $successOrder = createAdminFixtureOrder($customer, $product, 'success', 50000);
    Payment::create([
        'order_id' => $successOrder->id,
        'attempt_number' => 1,
        'midtrans_order_id' => $successOrder->order_number,
        'amount' => 50000,
        'status' => PaymentStatus::PAID,
        'paid_at' => now(),
    ]);
    TopUpTransaction::create([
        'order_id' => $successOrder->id,
        'provider' => 'mock',
        'idempotency_key' => "TOPUP-{$successOrder->order_number}",
        'status' => 'success',
        'attempt_count' => 1,
        'submitted_at' => now(),
        'reconciliation_required' => false,
    ]);

    // 2. Paid order with PAID payment & reconciling top-up (counted in revenue + top-up reconciliation)
    $paidOrder = createAdminFixtureOrder($customer, $product, 'paid', 25000);
    Payment::create([
        'order_id' => $paidOrder->id,
        'attempt_number' => 1,
        'midtrans_order_id' => $paidOrder->order_number,
        'amount' => 25000,
        'status' => PaymentStatus::PAID,
        'paid_at' => now(),
    ]);
    TopUpTransaction::create([
        'order_id' => $paidOrder->id,
        'provider' => 'mock',
        'idempotency_key' => "TOPUP-{$paidOrder->order_number}",
        'status' => 'reconciling',
        'attempt_count' => 1,
        'submitted_at' => now(),
        'reconciliation_required' => true,
    ]);

    // 3. Refunded payment (must NOT be counted in revenue)
    $refundedOrder = createAdminFixtureOrder($customer, $product, 'failed', 100000);
    Payment::create([
        'order_id' => $refundedOrder->id,
        'attempt_number' => 1,
        'midtrans_order_id' => $refundedOrder->order_number,
        'amount' => 100000,
        'status' => PaymentStatus::REFUNDED,
        'paid_at' => now()->subMinute(),
    ]);

    // 4. Pending order with snap_uncertain payment (not revenue, needs payment reconciliation)
    $uncertainOrder = createAdminFixtureOrder($customer, $product, 'pending', 30000);
    Payment::create([
        'order_id' => $uncertainOrder->id,
        'attempt_number' => 1,
        'midtrans_order_id' => $uncertainOrder->order_number,
        'amount' => 30000,
        'status' => PaymentStatus::PENDING,
        'provider_status' => 'snap_uncertain',
    ]);

    // 5. Expired order with late-settlement PAID payment (counted in revenue & payment reconciliation)
    $lateOrder = createAdminFixtureOrder($customer, $product, 'expired', 15000);
    Payment::create([
        'order_id' => $lateOrder->id,
        'attempt_number' => 1,
        'midtrans_order_id' => $lateOrder->order_number,
        'amount' => 15000,
        'status' => PaymentStatus::PAID,
        'paid_at' => now(),
    ]);

    $response = $this->actingAs($admin, 'sanctum')
        ->getJson('/api/admin/dashboard');

    $response->assertStatus(200)
        ->assertJsonStructure([
            'data' => [
                'total_orders',
                'orders_by_status' => ['pending', 'paid', 'processing', 'success', 'failed', 'expired'],
                'total_revenue',
                'payments_needing_reconciliation',
                'top_ups_needing_reconciliation',
                'top_ups_by_status' => ['pending', 'in_flight', 'reconciling', 'success', 'failed'],
            ],
        ])
        ->assertJsonPath('data.total_orders', 5)
        ->assertJsonPath('data.orders_by_status.success', 1)
        ->assertJsonPath('data.orders_by_status.paid', 1)
        ->assertJsonPath('data.orders_by_status.pending', 1)
        ->assertJsonPath('data.orders_by_status.failed', 1)
        ->assertJsonPath('data.orders_by_status.expired', 1)
        ->assertJsonPath('data.orders_by_status.processing', 0)
        // 50000 + 25000 + 15000 = 90000.00 (excludes 100000 refunded and 30000 pending)
        ->assertJsonPath('data.total_revenue', '90000.00')
        // 1 snap_uncertain + 1 late_settlement = 2
        ->assertJsonPath('data.payments_needing_reconciliation', 2)
        ->assertJsonPath('data.top_ups_needing_reconciliation', 1)
        ->assertJsonPath('data.top_ups_by_status.success', 1)
        ->assertJsonPath('data.top_ups_by_status.reconciling', 1)
        ->assertJsonPath('data.top_ups_by_status.pending', 0)
        ->assertJsonPath('data.top_ups_by_status.in_flight', 0)
        ->assertJsonPath('data.top_ups_by_status.failed', 0);

    // Dashboard GET must not create admin_audit_logs or mutate payment/order status
    expect(AdminAuditLog::count())->toBe(0)
        ->and($uncertainOrder->fresh()->status)->toBe('pending')
        ->and($refundedOrder->fresh()->status)->toBe('failed');
});

it('AdminAuditLogger menyimpan catatan audit dengan metadata sensitif yang disanitasi', function () {
    $admin = User::factory()->admin()->create();
    $request = Request::create('/api/admin/games/1', 'PUT', [], [], [], [
        'REMOTE_ADDR' => '127.0.0.1',
        'HTTP_USER_AGENT' => 'PestTestAgent/1.0',
    ]);

    $log = app(AdminAuditLogger::class)->log(
        admin: $admin,
        action: 'product.price_updated',
        targetType: 'product',
        targetId: 42,
        description: 'Memperbarui harga produk demo',
        metadata: [
            'old_price' => '20000.00',
            'new_price' => '25000.00',
            'password' => 'rahasia-password',
            'midtrans_server_key' => 'Mid-server-secret-value',
            'snap_token' => 'snap-token-secret',
            'nested' => [
                'signature_key' => 'sig-secret',
                'safe_note' => 'ok',
            ],
        ],
        request: $request,
    );

    expect($log->admin_user_id)->toBe($admin->id)
        ->and($log->action)->toBe('product.price_updated')
        ->and($log->target_type)->toBe('product')
        ->and($log->target_id)->toBe(42)
        ->and($log->ip_address)->toBe('127.0.0.1')
        ->and($log->user_agent)->toBe('PestTestAgent/1.0')
        ->and($log->metadata['old_price'])->toBe('20000.00')
        ->and($log->metadata['new_price'])->toBe('25000.00')
        ->and($log->metadata['password'])->toBe('[REDACTED]')
        ->and($log->metadata['midtrans_server_key'])->toBe('[REDACTED]')
        ->and($log->metadata['snap_token'])->toBe('[REDACTED]')
        ->and($log->metadata['nested']['signature_key'])->toBe('[REDACTED]')
        ->and($log->metadata['nested']['safe_note'])->toBe('ok');

    $encoded = json_encode($log->fresh()->metadata);
    expect($encoded)->not->toContain('rahasia-password')
        ->and($encoded)->not->toContain('Mid-server-secret-value')
        ->and($encoded)->not->toContain('snap-token-secret')
        ->and($encoded)->not->toContain('sig-secret');
});
