<?php

use App\Enums\PaymentStatus;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\User;

it('menolak guest dan customer mengakses endpoint admin users serta tidak menyediakan mutasi', function () {
    $customer = User::factory()->create();

    $this->getJson('/api/admin/users')->assertStatus(401);
    $this->getJson("/api/admin/users/{$customer->id}")->assertStatus(401);

    $this->actingAs($customer, 'sanctum')->getJson('/api/admin/users')->assertStatus(403);
    $this->actingAs($customer, 'sanctum')->getJson("/api/admin/users/{$customer->id}")->assertStatus(403);

    $admin = User::factory()->admin()->create();
    $this->actingAs($admin, 'sanctum')->postJson('/api/admin/users', [])->assertStatus(405);
    $this->actingAs($admin, 'sanctum')->patchJson("/api/admin/users/{$customer->id}", [])->assertStatus(405);
    $this->actingAs($admin, 'sanctum')->deleteJson("/api/admin/users/{$customer->id}")->assertStatus(405);
});

it('menampilkan daftar user dengan search, filter role, verified, date range, pagination, dan empty result', function () {
    $admin = User::factory()->admin()->create([
        'name' => 'Root Admin',
        'email' => 'rootadmin@example.com',
    ]);
    $admin->forceFill(['created_at' => now()->subDays(5)])->saveQuietly();

    $alice = User::factory()->create([
        'name' => 'Alice Alpha',
        'email' => 'alicealpha@example.com',
        'email_verified_at' => now(),
    ]);
    $alice->forceFill(['created_at' => now()->subDays(4)])->saveQuietly();

    $bob = User::factory()->unverified()->create([
        'name' => 'Bob Beta',
        'email' => 'bobbeta@example.com',
    ]);
    $bob->forceFill(['created_at' => now()->subDay()])->saveQuietly();

    // List & per_page max clamp
    $list = $this->actingAs($admin, 'sanctum')
        ->getJson('/api/admin/users?per_page=100')
        ->assertStatus(200)
        ->assertJsonCount(3, 'data')
        ->assertJsonPath('meta.per_page', 50)
        ->assertJsonPath('data.0.id', $bob->id);

    expect($list->json('meta.filters.roles'))->toBe(['customer', 'admin']);

    // Search by ID, name, email, and empty result
    $this->actingAs($admin, 'sanctum')->getJson("/api/admin/users?q={$alice->id}")->assertStatus(200)->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $alice->id);
    $this->actingAs($admin, 'sanctum')->getJson('/api/admin/users?q=Alice')->assertStatus(200)->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $alice->id);
    $this->actingAs($admin, 'sanctum')->getJson('/api/admin/users?q=bobbeta@example.com')->assertStatus(200)->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $bob->id);
    $this->actingAs($admin, 'sanctum')->getJson('/api/admin/users?q=nonexistent-user-xyz')->assertStatus(200)->assertJsonCount(0, 'data');

    // Filter role & verified
    $this->actingAs($admin, 'sanctum')->getJson('/api/admin/users?role=admin')->assertStatus(200)->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $admin->id);
    $this->actingAs($admin, 'sanctum')->getJson('/api/admin/users?verified=false')->assertStatus(200)->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $bob->id);
    $this->actingAs($admin, 'sanctum')->getJson('/api/admin/users?role=customer&verified=true')->assertStatus(200)->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $alice->id);

    // Date range
    $fromDate = now()->subDays(2)->format('Y-m-d');
    $toDate = now()->format('Y-m-d');
    $this->actingAs($admin, 'sanctum')
        ->getJson("/api/admin/users?from={$fromDate}&to={$toDate}")
        ->assertStatus(200)
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $bob->id);
});

it('menghitung activity summary secara akurat tanpa duplikasi join atau membocorkan data sensitif', function () {
    $admin = User::factory()->admin()->create();
    $customer = User::factory()->create(['name' => 'Active Buyer', 'email' => 'activebuyer@example.com']);
    $otherCustomer = User::factory()->create(['name' => 'Other Buyer', 'email' => 'otherbuyer@example.com']);
    $product = Product::factory()->create(['price' => 25000]);

    // 1. Completed order with 2 payment attempts (expired + paid) -> counts as 1 paid, 1 completed, 25000 spending
    $order1 = Order::create([
        'order_number' => 'ORD-USR-AAA',
        'user_id' => $customer->id,
        'product_id' => $product->id,
        'game_account_id' => 'ACC-1',
        'product_name_snapshot' => $product->name,
        'price_snapshot' => 25000,
        'status' => 'success',
    ]);
    Payment::create([
        'order_id' => $order1->id,
        'attempt_number' => 1,
        'midtrans_order_id' => 'PAY-USR-1A',
        'amount' => 25000,
        'status' => PaymentStatus::EXPIRED->value,
    ]);
    Payment::create([
        'order_id' => $order1->id,
        'attempt_number' => 2,
        'midtrans_order_id' => 'PAY-USR-1B',
        'amount' => 25000,
        'status' => PaymentStatus::PAID->value,
    ]);

    // 2. Paid (processing) order -> counts as 1 paid, 0 completed, +15000 spending
    $order2 = Order::create([
        'order_number' => 'ORD-USR-BBB',
        'user_id' => $customer->id,
        'product_id' => $product->id,
        'game_account_id' => 'ACC-2',
        'product_name_snapshot' => $product->name,
        'price_snapshot' => 15000,
        'status' => 'processing',
    ]);
    Payment::create([
        'order_id' => $order2->id,
        'attempt_number' => 1,
        'midtrans_order_id' => 'PAY-USR-2',
        'amount' => 15000,
        'status' => PaymentStatus::PAID->value,
    ]);

    // 3. Pending (unpaid) order -> counts in orders_count, NOT in paid_orders_count or total_spending
    $order3 = Order::create([
        'order_number' => 'ORD-USR-CCC',
        'user_id' => $customer->id,
        'product_id' => $product->id,
        'game_account_id' => 'ACC-3',
        'product_name_snapshot' => $product->name,
        'price_snapshot' => 50000,
        'status' => 'pending',
    ]);
    Payment::create([
        'order_id' => $order3->id,
        'attempt_number' => 1,
        'midtrans_order_id' => 'PAY-USR-3',
        'amount' => 50000,
        'status' => PaymentStatus::PENDING->value,
    ]);

    // 4. Refunded order -> counts in orders_count, NOT in paid_orders_count or total_spending
    $order4 = Order::create([
        'order_number' => 'ORD-USR-DDD',
        'user_id' => $customer->id,
        'product_id' => $product->id,
        'game_account_id' => 'ACC-4',
        'product_name_snapshot' => $product->name,
        'price_snapshot' => 30000,
        'status' => 'failed',
    ]);
    Payment::create([
        'order_id' => $order4->id,
        'attempt_number' => 1,
        'midtrans_order_id' => 'PAY-USR-4',
        'amount' => 30000,
        'status' => PaymentStatus::REFUNDED->value,
    ]);

    // Other customer order must NOT leak into customer's totals
    $otherOrder = Order::create([
        'order_number' => 'ORD-USR-OTHER',
        'user_id' => $otherCustomer->id,
        'product_id' => $product->id,
        'game_account_id' => 'ACC-9',
        'product_name_snapshot' => $product->name,
        'price_snapshot' => 99000,
        'status' => 'success',
    ]);
    Payment::create([
        'order_id' => $otherOrder->id,
        'attempt_number' => 1,
        'midtrans_order_id' => 'PAY-USR-OTHER',
        'amount' => 99000,
        'status' => PaymentStatus::PAID->value,
    ]);

    $detail = $this->actingAs($admin, 'sanctum')
        ->getJson("/api/admin/users/{$customer->id}")
        ->assertStatus(200)
        ->assertJsonPath('data.id', $customer->id)
        ->assertJsonPath('data.email', 'activebuyer@example.com')
        ->assertJsonPath('data.is_verified', true)
        ->assertJsonPath('data.orders_count', 4)
        ->assertJsonPath('data.paid_orders_count', 2)
        ->assertJsonPath('data.completed_orders_count', 1)
        ->assertJsonPath('data.total_spending', '40000.00');

    expect($detail->json('data'))->not->toHaveKey('password');
    expect($detail->json('data'))->not->toHaveKey('remember_token');
    expect($detail->json('data'))->not->toHaveKey('tokens');
    expect($detail->json('data'))->not->toHaveKey('orders');
    expect($detail->json('data'))->not->toHaveKey('payments');

    // 404 on missing or non-numeric ID
    $this->actingAs($admin, 'sanctum')->getJson('/api/admin/users/999999')->assertStatus(404);
    $this->actingAs($admin, 'sanctum')->getJson('/api/admin/users/not-a-number')->assertStatus(404);
});
