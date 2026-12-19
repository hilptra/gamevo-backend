<?php

use App\Enums\ProductType;
use App\Models\AdminAuditLog;
use App\Models\Game;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\Admin\AdminAuditLogger;

it('menolak guest mengakses seluruh endpoint admin products dengan HTTP 401', function () {
    $product = Product::factory()->create();

    $this->getJson('/api/admin/products')->assertStatus(401);
    $this->postJson('/api/admin/products', ['name' => 'Guest Product'])->assertStatus(401);
    $this->getJson("/api/admin/products/{$product->id}")->assertStatus(401);
    $this->patchJson("/api/admin/products/{$product->id}", ['name' => 'Updated'])->assertStatus(401);
    $this->patchJson("/api/admin/products/{$product->id}/status", ['is_active' => false])->assertStatus(401);
    $this->deleteJson("/api/admin/products/{$product->id}")->assertStatus(401);
});

it('menolak user customer mengakses seluruh endpoint admin products dengan HTTP 403', function () {
    $customer = User::factory()->create();
    $product = Product::factory()->create();

    $this->actingAs($customer, 'sanctum')->getJson('/api/admin/products')->assertStatus(403);
    $this->actingAs($customer, 'sanctum')->postJson('/api/admin/products', ['name' => 'Customer Product'])->assertStatus(403);
    $this->actingAs($customer, 'sanctum')->getJson("/api/admin/products/{$product->id}")->assertStatus(403);
    $this->actingAs($customer, 'sanctum')->patchJson("/api/admin/products/{$product->id}", ['name' => 'Updated'])->assertStatus(403);
    $this->actingAs($customer, 'sanctum')->patchJson("/api/admin/products/{$product->id}/status", ['is_active' => false])->assertStatus(403);
    $this->actingAs($customer, 'sanctum')->deleteJson("/api/admin/products/{$product->id}")->assertStatus(403);
});

it('menampilkan daftar produk aktif dan nonaktif beserta search, filter, sort, pagination, dan metadata', function () {
    $admin = User::factory()->admin()->create();
    $customer = User::factory()->create();

    $ml = Game::factory()->create(['name' => 'Mobile Legends', 'slug' => 'mobile-legends', 'is_active' => true]);
    $ff = Game::factory()->create(['name' => 'Free Fire', 'slug' => 'free-fire', 'is_active' => false]);

    $p1 = Product::factory()->create([
        'game_id' => $ml->id,
        'name' => '86 Diamonds',
        'price' => 20000,
        'base_price' => 17000,
        'product_type' => ProductType::CURRENCY->value,
        'is_active' => true,
        'sort_order' => 1,
    ]);
    $p2 = Product::factory()->create([
        'game_id' => $ml->id,
        'name' => 'Weekly Pass',
        'price' => 28000,
        'base_price' => 25000,
        'product_type' => ProductType::MEMBERSHIP->value,
        'is_active' => false,
        'sort_order' => 2,
    ]);
    $p3 = Product::factory()->create([
        'game_id' => $ff->id,
        'name' => '140 Diamonds',
        'price' => 18000,
        'base_price' => 15000,
        'product_type' => ProductType::CURRENCY->value,
        'is_active' => true,
        'sort_order' => 3,
    ]);

    Order::create([
        'order_number' => 'ORD-PROD-LIST-1',
        'user_id' => $customer->id,
        'product_id' => $p1->id,
        'game_account_id' => '12345',
        'product_name_snapshot' => $p1->name,
        'price_snapshot' => $p1->price,
        'status' => 'pending',
    ]);

    // List all + pagination + base_price + orders_count
    $response = $this->actingAs($admin, 'sanctum')
        ->getJson('/api/admin/products?per_page=2&page=1')
        ->assertStatus(200)
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('meta.total', 3)
        ->assertJsonPath('data.0.id', $p1->id)
        ->assertJsonPath('data.0.orders_count', 1)
        ->assertJsonPath('data.0.base_price', '17000.00')
        ->assertJsonPath('data.1.id', $p2->id)
        ->assertJsonPath('data.1.is_active', false);

    expect($response->json('meta.filters.games'))->toHaveCount(2);
    expect($response->json('meta.filters.product_types'))->toHaveCount(3);

    // Search by game slug
    $this->actingAs($admin, 'sanctum')
        ->getJson('/api/admin/products?q=free-fire')
        ->assertStatus(200)
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $p3->id);

    // Filter game_id + product_type + is_active
    $this->actingAs($admin, 'sanctum')
        ->getJson("/api/admin/products?game_id={$ml->id}&product_type=membership&is_active=false")
        ->assertStatus(200)
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $p2->id);

    // Sort price_asc
    $this->actingAs($admin, 'sanctum')
        ->getJson('/api/admin/products?sort=price_asc')
        ->assertStatus(200)
        ->assertJsonPath('data.0.id', $p3->id)
        ->assertJsonPath('data.1.id', $p1->id)
        ->assertJsonPath('data.2.id', $p2->id);
});

it('dapat membuat produk baru dengan validasi ketat dan mencatat audit log', function () {
    $admin = User::factory()->admin()->create();
    $game = Game::factory()->create();

    $created = $this->actingAs($admin, 'sanctum')
        ->postJson('/api/admin/products', [
            'game_id' => $game->id,
            'name' => '500 Diamonds',
            'price' => 110000,
            'base_price' => 98000,
            'product_type' => ProductType::CURRENCY->value,
            'sort_order' => 5,
            'is_active' => true,
        ])
        ->assertStatus(201)
        ->assertJsonPath('data.name', '500 Diamonds')
        ->assertJsonPath('data.price', '110000.00')
        ->assertJsonPath('data.base_price', '98000.00')
        ->assertJsonPath('data.product_type', ProductType::CURRENCY->value)
        ->assertJsonPath('data.sort_order', 5);

    $productId = $created->json('data.id');
    $audit = AdminAuditLog::query()
        ->where('action', 'product.created')
        ->where('target_type', 'product')
        ->where('target_id', $productId)
        ->first();

    expect($audit)->not->toBeNull();
    expect($audit->admin_user_id)->toBe($admin->id);

    // Invalid inputs
    $this->actingAs($admin, 'sanctum')
        ->postJson('/api/admin/products', [
            'game_id' => 999999,
            'name' => '',
            'price' => 0,
            'base_price' => -100,
            'product_type' => 'invalid_type',
            'sort_order' => -1,
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['game_id', 'name', 'price', 'base_price', 'product_type', 'sort_order']);

    // More than 2 decimal places rejected
    $this->actingAs($admin, 'sanctum')
        ->postJson('/api/admin/products', [
            'game_id' => $game->id,
            'name' => 'Decimal Test',
            'price' => 10000.123,
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['price']);

    // Overflow price / base_price / sort_order rejected
    $this->actingAs($admin, 'sanctum')
        ->postJson('/api/admin/products', [
            'game_id' => $game->id,
            'name' => 'Overflow Test',
            'price' => 10000000000.00,
            'base_price' => 10000000000.00,
            'sort_order' => 2147483648,
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['price', 'base_price', 'sort_order']);
});

it('melakukan rollback mutasi produk jika pencatatan audit log gagal', function () {
    $admin = User::factory()->admin()->create();
    $game = Game::factory()->create();

    $mockLogger = Mockery::mock(AdminAuditLogger::class);
    $mockLogger->shouldReceive('log')->once()->andThrow(new RuntimeException('Audit log write failed'));
    $this->app->instance(AdminAuditLogger::class, $mockLogger);

    $this->actingAs($admin, 'sanctum')
        ->postJson('/api/admin/products', [
            'game_id' => $game->id,
            'name' => 'Rollback Product',
            'price' => 25000,
        ])
        ->assertStatus(500);

    expect(Product::where('name', 'Rollback Product')->exists())->toBeFalse();
});

it('mengembalikan detail produk dan melakukan partial update dengan audit log', function () {
    $admin = User::factory()->admin()->create();
    $game1 = Game::factory()->create();
    $game2 = Game::factory()->create();

    $product = Product::factory()->create([
        'game_id' => $game1->id,
        'name' => 'Old Diamonds',
        'price' => 15000,
        'base_price' => 12000,
        'product_type' => ProductType::CURRENCY->value,
        'sort_order' => 1,
    ]);

    $this->actingAs($admin, 'sanctum')
        ->getJson("/api/admin/products/{$product->id}")
        ->assertStatus(200)
        ->assertJsonPath('data.id', $product->id)
        ->assertJsonPath('data.game.id', $game1->id);

    $this->actingAs($admin, 'sanctum')
        ->getJson('/api/admin/products/invalid-id')
        ->assertStatus(404);

    // Partial update: move game_id (allowed since no orders) and update price
    $this->actingAs($admin, 'sanctum')
        ->patchJson("/api/admin/products/{$product->id}", [
            'game_id' => $game2->id,
            'price' => 18500,
        ])
        ->assertStatus(200)
        ->assertJsonPath('data.game_id', $game2->id)
        ->assertJsonPath('data.name', 'Old Diamonds')
        ->assertJsonPath('data.price', '18500.00');

    $audit = AdminAuditLog::query()
        ->where('action', 'product.updated')
        ->where('target_id', $product->id)
        ->latest('id')
        ->first();

    expect($audit)->not->toBeNull();
    expect($audit->metadata['before']['price'])->toBe('15000.00');
    expect($audit->metadata['after']['price'])->toBe('18500.00');
});

it('melindungi produk yang sudah memiliki order saat hapus atau pindah game dan menjaga snapshot order', function () {
    $admin = User::factory()->admin()->create();
    $customer = User::factory()->create();
    $game1 = Game::factory()->create();
    $game2 = Game::factory()->create();

    $productWithOrder = Product::factory()->create([
        'game_id' => $game1->id,
        'name' => '86 Diamonds',
        'price' => 20000,
        'base_price' => 17000,
    ]);

    $order = Order::create([
        'order_number' => 'ORD-PROD-INT-1',
        'user_id' => $customer->id,
        'product_id' => $productWithOrder->id,
        'game_account_id' => '998877',
        'product_name_snapshot' => '86 Diamonds',
        'price_snapshot' => 20000,
        'status' => 'paid',
    ]);

    // Delete blocked with 409
    $this->actingAs($admin, 'sanctum')
        ->deleteJson("/api/admin/products/{$productWithOrder->id}")
        ->assertStatus(409);

    expect(Product::find($productWithOrder->id))->not->toBeNull();
    expect(Order::find($order->id))->not->toBeNull();
    expect(AdminAuditLog::where('action', 'product.deleted')->where('target_id', $productWithOrder->id)->count())->toBe(0);

    // Changing game_id blocked with 409
    $this->actingAs($admin, 'sanctum')
        ->patchJson("/api/admin/products/{$productWithOrder->id}", ['game_id' => $game2->id])
        ->assertStatus(409);

    expect($productWithOrder->fresh()->game_id)->toBe($game1->id);

    // Updating name and price IS allowed and historical order snapshot stays untouched
    $this->actingAs($admin, 'sanctum')
        ->patchJson("/api/admin/products/{$productWithOrder->id}", [
            'name' => '86 Diamonds Promo',
            'price' => 25000,
        ])
        ->assertStatus(200)
        ->assertJsonPath('data.name', '86 Diamonds Promo')
        ->assertJsonPath('data.price', '25000.00');

    $freshOrder = $order->fresh();
    expect($freshOrder->product_name_snapshot)->toBe('86 Diamonds');
    expect($freshOrder->price_snapshot)->toBe('20000.00');

    // Product without order can be deleted
    $unusedProduct = Product::factory()->create(['game_id' => $game1->id]);
    $this->actingAs($admin, 'sanctum')
        ->deleteJson("/api/admin/products/{$unusedProduct->id}")
        ->assertStatus(200);

    expect(Product::find($unusedProduct->id))->toBeNull();
    expect(AdminAuditLog::where('action', 'product.deleted')->where('target_id', $unusedProduct->id)->count())->toBe(1);
});

it('mengubah status produk secara idempotent dan menjaga kompatibilitas katalog publik serta checkout', function () {
    $admin = User::factory()->admin()->create();
    $customer = User::factory()->create();
    $game = Game::factory()->create(['is_active' => true, 'requires_server_id' => false]);
    $product = Product::factory()->create([
        'game_id' => $game->id,
        'name' => 'Public Check',
        'price' => 30000,
        'base_price' => 26000,
        'is_active' => true,
    ]);

    // Public catalog does not leak base_price or is_active
    $public = $this->getJson("/api/products?game_id={$game->id}")->assertStatus(200);
    expect($public->json('data.0'))->not->toHaveKey('base_price');
    expect($public->json('data.0'))->not->toHaveKey('is_active');

    // Idempotent status call creates no audit log
    $this->actingAs($admin, 'sanctum')
        ->patchJson("/api/admin/products/{$product->id}/status", ['is_active' => true])
        ->assertStatus(200);
    expect(AdminAuditLog::where('action', 'product.status_updated')->where('target_id', $product->id)->count())->toBe(0);

    // Deactivate
    $this->actingAs($admin, 'sanctum')
        ->patchJson("/api/admin/products/{$product->id}/status", ['is_active' => false])
        ->assertStatus(200)
        ->assertJsonPath('data.is_active', false);

    expect(AdminAuditLog::where('action', 'product.status_updated')->where('target_id', $product->id)->count())->toBe(1);

    // Hidden from public products & rejected at checkout
    $this->getJson("/api/products?game_id={$game->id}")
        ->assertStatus(200)
        ->assertJsonCount(0, 'data');

    $this->actingAs($customer, 'sanctum')
        ->postJson('/api/orders', [
            'game_id' => $game->id,
            'product_id' => $product->id,
            'game_account_id' => '123456',
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['product_id']);
});
