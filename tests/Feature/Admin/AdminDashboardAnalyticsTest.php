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

function makeAnalyticsOrder(
    User $customer,
    Product $product,
    string $status,
    float $price,
    string $createdAtUtc,
): Order {
    $order = Order::create([
        'order_number' => 'ORD-ANA-'.uniqid(),
        'user_id' => $customer->id,
        'product_id' => $product->id,
        'game_account_id' => '99887766',
        'product_name_snapshot' => $product->name,
        'price_snapshot' => $price,
        'status' => $status,
    ]);

    Order::whereKey($order->id)->update([
        'created_at' => $createdAtUtc,
        'updated_at' => $createdAtUtc,
    ]);

    return $order->fresh();
}

function makeAnalyticsPayment(
    Order $order,
    int $attempt,
    PaymentStatus $status,
    float $amount,
    string $createdAtUtc,
    ?string $paidAtUtc = null,
    ?string $providerStatus = null,
): Payment {
    $payment = Payment::create([
        'order_id' => $order->id,
        'attempt_number' => $attempt,
        'midtrans_order_id' => $attempt === 1 ? $order->order_number : "{$order->order_number}-{$attempt}",
        'snap_token' => 'secret-snap-token-should-never-leak',
        'amount' => $amount,
        'status' => $status,
        'provider_status' => $providerStatus,
        'paid_at' => $paidAtUtc,
    ]);

    Payment::whereKey($payment->id)->update([
        'created_at' => $createdAtUtc,
        'updated_at' => $createdAtUtc,
    ]);

    return $payment->fresh();
}

function makeAnalyticsTopUp(
    Order $order,
    string $status,
    string $createdAtUtc,
    bool $reconciliationRequired = false,
): TopUpTransaction {
    $tx = TopUpTransaction::create([
        'order_id' => $order->id,
        'provider' => 'mock',
        'idempotency_key' => "TOPUP-{$order->order_number}",
        'status' => $status,
        'attempt_count' => 1,
        'submitted_at' => $createdAtUtc,
        'reconciliation_required' => $reconciliationRequired,
    ]);

    TopUpTransaction::whereKey($tx->id)->update([
        'created_at' => $createdAtUtc,
        'updated_at' => $createdAtUtc,
    ]);

    return $tx->fresh();
}

it('menolak guest dengan 401, customer dengan 403, dan validasi filter invalid dengan 422 pada dashboard analytics', function () {
    $this->getJson('/api/admin/dashboard?from=2026-12-01&to=2026-12-10')->assertStatus(401);

    $customer = User::factory()->create();
    $this->actingAs($customer, 'sanctum')
        ->getJson('/api/admin/dashboard?from=2026-12-01&to=2026-12-10')
        ->assertStatus(403);

    $admin = User::factory()->admin()->create();
    $this->actingAs($admin, 'sanctum')
        ->getJson('/api/admin/dashboard?from=2026-12-10&to=2026-12-01')
        ->assertStatus(422);

    $this->actingAs($admin, 'sanctum')
        ->getJson('/api/admin/dashboard?from=2024-01-01&to=2026-01-01&group_by=day')
        ->assertStatus(422);
});

it('mengembalikan struktur dashboard analytics valid saat database transaksi kosong', function () {
    $admin = User::factory()->admin()->create();

    $response = $this->actingAs($admin, 'sanctum')
        ->getJson('/api/admin/dashboard?from=2026-12-01&to=2026-12-03&group_by=day');

    $response->assertStatus(200)
        ->assertJsonPath('data.filters.from', '2026-12-01')
        ->assertJsonPath('data.filters.to', '2026-12-03')
        ->assertJsonPath('data.filters.group_by', 'day')
        ->assertJsonPath('data.summary.total_orders', 0)
        ->assertJsonPath('data.summary.total_revenue', '0.00')
        ->assertJsonPath('data.summary.successful_top_ups', 0)
        ->assertJsonPath('data.summary.comparison', null)
        ->assertJsonCount(3, 'data.charts.revenue_over_time')
        ->assertJsonPath('data.charts.revenue_over_time.0.revenue', '0.00')
        ->assertJsonPath('data.charts.revenue_over_time.1.paid_transactions_count', 0)
        ->assertJsonCount(3, 'data.charts.transaction_trends')
        ->assertJsonPath('data.charts.best_selling_games', [])
        ->assertJsonPath('data.charts.best_selling_products', [])
        ->assertJsonPath('data.widgets.recent_orders', [])
        ->assertJsonPath('data.widgets.recent_admin_activities', []);
});

it('menghitung revenue tanpa double counting, mengecualikan refund, mengisi bucket kosong nol, dan menyertakan perbandingan periode', function () {
    $admin = User::factory()->admin()->create(['name' => 'Admin Utama']);
    $customer = User::factory()->create(['email' => 'buyer@example.com']);

    $gameA = Game::factory()->create(['name' => 'Mobile Legends', 'slug' => 'mobile-legends']);
    $gameB = Game::factory()->create(['name' => 'Valorant', 'slug' => 'valorant']);
    $prodA1 = Product::factory()->create(['game_id' => $gameA->id, 'name' => '86 Diamonds', 'price' => 20000]);
    $prodA2 = Product::factory()->create(['game_id' => $gameA->id, 'name' => '172 Diamonds', 'price' => 40000]);
    $prodB1 = Product::factory()->create(['game_id' => $gameB->id, 'name' => '475 VP', 'price' => 50000]);

    // Current period: 2026-12-10 .. 2026-12-12
    // Order 1 (2026-12-10): attempt 1 expired, attempt 2 PAID -> revenue 40000 once
    $order1 = makeAnalyticsOrder($customer, $prodA2, 'success', 40000, '2026-12-10 10:00:00');
    makeAnalyticsPayment($order1, 1, PaymentStatus::EXPIRED, 40000, '2026-12-10 10:01:00');
    makeAnalyticsPayment($order1, 2, PaymentStatus::PAID, 40000, '2026-12-10 10:05:00', '2026-12-10 10:06:00');
    makeAnalyticsTopUp($order1, 'success', '2026-12-10 10:07:00', false);

    // Order 2 (2026-12-10): PAID + success
    $order2 = makeAnalyticsOrder($customer, $prodA1, 'success', 20000, '2026-12-10 12:00:00');
    makeAnalyticsPayment($order2, 1, PaymentStatus::PAID, 20000, '2026-12-10 12:01:00', '2026-12-10 12:02:00');
    makeAnalyticsTopUp($order2, 'success', '2026-12-10 12:03:00', false);

    // 2026-12-11 intentionally empty for PAID revenue!
    // Order 3 (2026-12-12): REFUNDED -> excluded from revenue & best-selling
    $order3 = makeAnalyticsOrder($customer, $prodB1, 'failed', 50000, '2026-12-12 08:00:00');
    makeAnalyticsPayment($order3, 1, PaymentStatus::REFUNDED, 50000, '2026-12-12 08:01:00', '2026-12-12 08:02:00');

    // Order 4 (2026-12-12): PENDING + snap_uncertain
    $order4 = makeAnalyticsOrder($customer, $prodB1, 'pending', 50000, '2026-12-12 09:00:00');
    makeAnalyticsPayment($order4, 1, PaymentStatus::PENDING, 50000, '2026-12-12 09:01:00', null, 'snap_uncertain');

    // Previous comparison period: 2026-12-07 .. 2026-12-09 (1 success order = 20000)
    $prevOrder = makeAnalyticsOrder($customer, $prodB1, 'success', 30000, '2026-12-08 14:00:00');
    makeAnalyticsPayment($prevOrder, 1, PaymentStatus::PAID, 30000, '2026-12-08 14:01:00', '2026-12-08 14:02:00');
    makeAnalyticsTopUp($prevOrder, 'success', '2026-12-08 14:03:00', false);

    // Audit log entry with sensitive key to verify widget sanitization
    app(AdminAuditLogger::class)->log(
        admin: $admin,
        action: 'game.updated',
        targetType: 'game',
        targetId: $gameA->id,
        description: 'Memperbarui status game',
        metadata: ['password' => 'secret-123'],
    );

    $response = $this->actingAs($admin, 'sanctum')
        ->getJson('/api/admin/dashboard?from=2026-12-10&to=2026-12-12&compare_from=2026-12-07&compare_to=2026-12-09&group_by=day');

    $response->assertStatus(200)
        // Current period totals: 4 orders, 60000.00 revenue (40k + 20k), 2 successful top-ups
        ->assertJsonPath('data.summary.total_orders', 4)
        ->assertJsonPath('data.summary.total_revenue', '60000.00')
        ->assertJsonPath('data.summary.successful_top_ups', 2)
        ->assertJsonPath('data.summary.payments_needing_reconciliation', 1)
        ->assertJsonPath('data.summary.comparison.metrics.total_revenue.previous', '30000.00')
        ->assertJsonPath('data.summary.comparison.metrics.total_revenue.change_percent', 100)
        ->assertJsonPath('data.summary.comparison.metrics.total_orders.previous', 1)
        ->assertJsonPath('data.summary.comparison.metrics.total_orders.change_percent', 300)
        // Buckets: Dec 10 = 60000.00 (2), Dec 11 = 0.00 (0), Dec 12 = 0.00 (0)
        ->assertJsonPath('data.charts.revenue_over_time.0.bucket', '2026-12-10')
        ->assertJsonPath('data.charts.revenue_over_time.0.revenue', '60000.00')
        ->assertJsonPath('data.charts.revenue_over_time.0.paid_transactions_count', 2)
        ->assertJsonPath('data.charts.revenue_over_time.1.bucket', '2026-12-11')
        ->assertJsonPath('data.charts.revenue_over_time.1.revenue', '0.00')
        ->assertJsonPath('data.charts.revenue_over_time.1.paid_transactions_count', 0)
        ->assertJsonPath('data.charts.revenue_over_time.2.bucket', '2026-12-12')
        ->assertJsonPath('data.charts.revenue_over_time.2.revenue', '0.00')
        // Payment comparison includes all actual statuses in range
        ->assertJsonPath('data.charts.payment_comparison.paid', 2)
        ->assertJsonPath('data.charts.payment_comparison.expired', 1)
        ->assertJsonPath('data.charts.payment_comparison.refunded', 1)
        ->assertJsonPath('data.charts.payment_comparison.pending', 1)
        // Best-selling game is Mobile Legends (2 orders, 60000.00), excludes refunded Valorant
        ->assertJsonPath('data.charts.best_selling_games.0.game_name', 'Mobile Legends')
        ->assertJsonPath('data.charts.best_selling_games.0.successful_transactions_count', 2)
        ->assertJsonPath('data.charts.best_selling_games.0.total_revenue', '60000.00')
        ->assertJsonPath('data.charts.best_selling_products.0.product_name', '172 Diamonds')
        // Admin activity widget includes safe log entry
        ->assertJsonPath('data.widgets.recent_admin_activities.0.action', 'game.updated')
        ->assertJsonPath('data.widgets.recent_admin_activities.0.admin_name', 'Admin Utama');

    // Ensure no snap_token, customer email, or game_account_id leaks in payload
    $rawBody = $response->getContent();
    expect($rawBody)->not->toContain('secret-snap-token-should-never-leak')
        ->and($rawBody)->not->toContain('buyer@example.com')
        ->and($rawBody)->not->toContain('99887766')
        ->and($rawBody)->not->toContain('secret-123');

    // Ensure read-only: no status mutations and no new audit log created by GET
    expect($order4->fresh()->status)->toBe('pending')
        ->and(AdminAuditLog::count())->toBe(1);
});

it('mendukung batas timezone aplikasi inklusif serta grouping week, month, dan year', function () {
    $originalTz = config('app.timezone');
    $admin = User::factory()->admin()->create();
    $customer = User::factory()->create();
    $game = Game::factory()->create();
    $product = Product::factory()->create(['game_id' => $game->id, 'price' => 10000]);

    try {
        config(['app.timezone' => 'Asia/Jakarta']);

        // 2026-12-10 23:30:00 Asia/Jakarta == 2026-12-10 16:30:00 UTC (included on 2026-12-10)
        $orderIn = makeAnalyticsOrder($customer, $product, 'success', 10000, '2026-12-10 16:30:00');
        makeAnalyticsPayment($orderIn, 1, PaymentStatus::PAID, 10000, '2026-12-10 16:30:00', '2026-12-10 16:31:00');

        // 2026-12-11 00:30:00 Asia/Jakarta == 2026-12-10 17:30:00 UTC (bucket 2026-12-11)
        $orderEarlyMorning1 = makeAnalyticsOrder($customer, $product, 'success', 25000, '2026-12-10 17:30:00');
        makeAnalyticsPayment($orderEarlyMorning1, 1, PaymentStatus::PAID, 25000, '2026-12-10 17:30:00', '2026-12-10 17:31:00');

        // 2026-12-11 06:30:00 Asia/Jakarta == 2026-12-10 23:30:00 UTC (bucket 2026-12-11; catches minutes-vs-seconds offset bugs)
        $orderEarlyMorning2 = makeAnalyticsOrder($customer, $product, 'success', 15000, '2026-12-10 23:30:00');
        makeAnalyticsPayment($orderEarlyMorning2, 1, PaymentStatus::PAID, 15000, '2026-12-10 23:30:00', '2026-12-10 23:31:00');

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/admin/dashboard?from=2026-12-10&to=2026-12-10&group_by=day')
            ->assertStatus(200)
            ->assertJsonPath('data.filters.timezone', 'Asia/Jakarta')
            ->assertJsonPath('data.summary.total_orders', 1)
            ->assertJsonPath('data.summary.total_revenue', '10000.00')
            ->assertJsonPath('data.charts.revenue_over_time.0.bucket', '2026-12-10')
            ->assertJsonPath('data.charts.revenue_over_time.0.revenue', '10000.00');

        // Multi-day bucket check across 2026-12-10 .. 2026-12-11
        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/admin/dashboard?from=2026-12-10&to=2026-12-11&group_by=day')
            ->assertStatus(200)
            ->assertJsonPath('data.charts.revenue_over_time.0.bucket', '2026-12-10')
            ->assertJsonPath('data.charts.revenue_over_time.0.revenue', '10000.00')
            ->assertJsonPath('data.charts.revenue_over_time.0.paid_transactions_count', 1)
            ->assertJsonPath('data.charts.revenue_over_time.1.bucket', '2026-12-11')
            ->assertJsonPath('data.charts.revenue_over_time.1.revenue', '40000.00')
            ->assertJsonPath('data.charts.revenue_over_time.1.paid_transactions_count', 2)
            ->assertJsonPath('data.charts.transaction_trends.0.orders_count', 1)
            ->assertJsonPath('data.charts.transaction_trends.1.orders_count', 2);

        // Weekly grouping across 2026-12-07 .. 2026-12-20 (2 weeks)
        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/admin/dashboard?from=2026-12-07&to=2026-12-20&group_by=week')
            ->assertStatus(200)
            ->assertJsonCount(2, 'data.charts.revenue_over_time')
            ->assertJsonPath('data.charts.revenue_over_time.0.bucket', '2026-12-07')
            ->assertJsonPath('data.charts.revenue_over_time.0.revenue', '50000.00')
            ->assertJsonPath('data.charts.revenue_over_time.1.revenue', '0.00');

        // Monthly grouping across 2026-11-01 .. 2026-12-31 (2 months)
        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/admin/dashboard?from=2026-11-01&to=2026-12-31&group_by=month')
            ->assertStatus(200)
            ->assertJsonCount(2, 'data.charts.revenue_over_time')
            ->assertJsonPath('data.charts.revenue_over_time.0.bucket', '2026-11')
            ->assertJsonPath('data.charts.revenue_over_time.0.revenue', '0.00')
            ->assertJsonPath('data.charts.revenue_over_time.1.bucket', '2026-12')
            ->assertJsonPath('data.charts.revenue_over_time.1.revenue', '50000.00');

        // Yearly grouping across 2025-01-01 .. 2026-12-31 (2 years)
        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/admin/dashboard?from=2025-01-01&to=2026-12-31&group_by=year')
            ->assertStatus(200)
            ->assertJsonCount(2, 'data.charts.revenue_over_time')
            ->assertJsonPath('data.charts.revenue_over_time.0.bucket', '2025')
            ->assertJsonPath('data.charts.revenue_over_time.0.revenue', '0.00')
            ->assertJsonPath('data.charts.revenue_over_time.1.bucket', '2026')
            ->assertJsonPath('data.charts.revenue_over_time.1.revenue', '50000.00');
    } finally {
        config(['app.timezone' => $originalTz]);
    }
});
