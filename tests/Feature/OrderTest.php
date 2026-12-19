<?php

use App\Enums\PaymentStatus;
use App\Http\Resources\OrderResource;
use App\Models\Game;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\TopUpTransaction;
use App\Models\User;
use App\Services\OrderService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

it('berhasil membuat order dengan price snapshot', function () {
    $user = User::factory()->create();
    $game = Game::factory()->create(['requires_server_id' => false]);
    $product = Product::factory()->create(['game_id' => $game->id, 'price' => 20000]);

    $response = $this->actingAs($user, 'sanctum')->postJson('/api/orders', [
        'product_id' => $product->id,
        'game_account_id' => '123456789',
    ]);

    $response->assertStatus(201)
        ->assertJsonPath('data.price', '20000.00')
        ->assertJsonPath('data.status', 'pending');
});

it('gagal membuat order jika game butuh server id tapi tidak diisi', function () {
    $user = User::factory()->create();
    $game = Game::factory()->create(['requires_server_id' => true]);
    $product = Product::factory()->create(['game_id' => $game->id]);

    $response = $this->actingAs($user, 'sanctum')->postJson('/api/orders', [
        'product_id' => $product->id,
        'game_account_id' => '123456789',
    ]);

    $response->assertStatus(422)->assertJsonValidationErrors('game_server_id');
});

it('menolak order untuk game nonaktif atau produk nonaktif', function () {
    $user = User::factory()->create();
    $inactiveGame = Game::factory()->create(['is_active' => false, 'requires_server_id' => false]);
    $productOfInactiveGame = Product::factory()->create(['game_id' => $inactiveGame->id, 'is_active' => true]);

    $this->actingAs($user, 'sanctum')->postJson('/api/orders', [
        'product_id' => $productOfInactiveGame->id,
        'game_account_id' => '123456789',
    ])->assertStatus(422)->assertJsonValidationErrors('product_id');

    $activeGame = Game::factory()->create(['is_active' => true, 'requires_server_id' => false]);
    $inactiveProduct = Product::factory()->create(['game_id' => $activeGame->id, 'is_active' => false]);

    $this->actingAs($user, 'sanctum')->postJson('/api/orders', [
        'product_id' => $inactiveProduct->id,
        'game_account_id' => '123456789',
    ])->assertStatus(422)->assertJsonValidationErrors('product_id');
});

it('menolak order jika produk bukan milik game yang dipilih', function () {
    $user = User::factory()->create();
    $gameA = Game::factory()->create(['is_active' => true, 'requires_server_id' => false]);
    $gameB = Game::factory()->create(['is_active' => true, 'requires_server_id' => false]);
    $productA = Product::factory()->create(['game_id' => $gameA->id, 'is_active' => true]);

    $this->actingAs($user, 'sanctum')->postJson('/api/orders', [
        'game_id' => $gameB->id,
        'product_id' => $productA->id,
        'game_account_id' => '123456789',
    ])->assertStatus(422)->assertJsonValidationErrors('product_id');
});

it('mengabaikan harga dari frontend dan selalu memakai harga database', function () {
    $user = User::factory()->create();
    $game = Game::factory()->create(['requires_server_id' => false]);
    $product = Product::factory()->create(['game_id' => $game->id, 'price' => 35000]);

    $response = $this->actingAs($user, 'sanctum')->postJson('/api/orders', [
        'product_id' => $product->id,
        'game_account_id' => '123456789',
        'price' => 100,
        'price_snapshot' => 100,
    ]);

    $response->assertStatus(201)->assertJsonPath('data.price', '35000.00');
});

it('service layer menolak order jika game atau produk dinonaktifkan sebelum penyimpanan', function () {
    $user = User::factory()->create();
    $game = Game::factory()->create(['is_active' => true, 'requires_server_id' => false]);
    $product = Product::factory()->create(['game_id' => $game->id, 'is_active' => false]);

    expect(fn () => app(OrderService::class)->createOrder($user, $product, '123456789', null))
        ->toThrow(ValidationException::class);

    $product->update(['is_active' => true]);
    $game->update(['is_active' => false]);

    expect(fn () => app(OrderService::class)->createOrder($user, $product, '123456789', null))
        ->toThrow(ValidationException::class);
});

it('validasi akun game memvalidasi game_server_id dengan benar', function () {
    $user = User::factory()->create();
    $game = Game::factory()->create(['is_active' => true, 'requires_server_id' => true]);

    $this->actingAs($user, 'sanctum')
        ->postJson("/api/games/{$game->id}/validate-account", [
            'game_account_id' => '123456789',
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('game_server_id');

    $this->actingAs($user, 'sanctum')
        ->postJson("/api/games/{$game->id}/validate-account", [
            'game_account_id' => '123456789',
            'game_server_id' => '2001',
        ])
        ->assertStatus(200)
        ->assertJsonPath('data.valid', true);
});

it('price snapshot tidak berubah walau harga produk diubah setelahnya', function () {
    $user = User::factory()->create();
    $game = Game::factory()->create(['requires_server_id' => false]);
    $product = Product::factory()->create(['game_id' => $game->id, 'price' => 20000]);

    $order = $this->actingAs($user, 'sanctum')->postJson('/api/orders', [
        'product_id' => $product->id,
        'game_account_id' => '123456789',
    ])->json('data');

    $product->update(['price' => 99999]);

    $response = $this->actingAs($user, 'sanctum')->getJson("/api/orders/{$order['id']}");

    $response->assertJsonPath('data.price', '20000.00');
});

it('user tidak bisa melihat order milik user lain', function () {
    $owner = User::factory()->create();
    $other = User::factory()->create();
    $game = Game::factory()->create(['requires_server_id' => false]);
    $product = Product::factory()->create(['game_id' => $game->id]);

    $order = $this->actingAs($owner, 'sanctum')->postJson('/api/orders', [
        'product_id' => $product->id,
        'game_account_id' => '123456789',
    ])->json('data');

    $response = $this->actingAs($other, 'sanctum')->getJson("/api/orders/{$order['id']}");

    $response->assertStatus(403);
});

it('riwayat order hanya menampilkan order milik user yang login dan mendukung pagination', function () {
    $user = User::factory()->create();
    $other = User::factory()->create();
    $game = Game::factory()->create(['requires_server_id' => false]);
    $product = Product::factory()->create(['game_id' => $game->id]);

    foreach (range(1, 20) as $i) {
        Order::create([
            'order_number' => "ORD-PAG-U1-{$i}",
            'user_id' => $user->id,
            'product_id' => $product->id,
            'game_account_id' => '111',
            'product_name_snapshot' => $product->name,
            'price_snapshot' => $product->price,
            'status' => 'pending',
        ]);
    }

    Order::create([
        'order_number' => 'ORD-PAG-U2-1',
        'user_id' => $other->id,
        'product_id' => $product->id,
        'game_account_id' => '222',
        'product_name_snapshot' => $product->name,
        'price_snapshot' => $product->price,
        'status' => 'pending',
    ]);

    $this->actingAs($user, 'sanctum')
        ->getJson('/api/orders')
        ->assertStatus(200)
        ->assertJsonCount(15, 'data')
        ->assertJsonPath('meta.total', 20)
        ->assertJsonPath('meta.per_page', 15);

    $this->actingAs($user, 'sanctum')
        ->getJson('/api/orders?per_page=999')
        ->assertStatus(200)
        ->assertJsonCount(20, 'data')
        ->assertJsonPath('meta.per_page', 50);
});

it('mengembalikan 404 JSON ketika order tidak ditemukan', function () {
    $user = User::factory()->create();

    $this->actingAs($user, 'sanctum')
        ->getJson('/api/orders/999999')
        ->assertStatus(404)
        ->assertHeader('content-type', 'application/json')
        ->assertJsonStructure(['message']);
});

it('menyertakan ringkasan payment_status dan top_up_status tanpa membocorkan data internal sensitif', function () {
    $user = User::factory()->create();
    $game = Game::factory()->create(['requires_server_id' => false]);
    $product = Product::factory()->create(['game_id' => $game->id, 'price' => 38000]);

    $order = Order::create([
        'order_number' => 'ORD-SUM-001',
        'user_id' => $user->id,
        'product_id' => $product->id,
        'game_account_id' => '123456789',
        'product_name_snapshot' => $product->name,
        'price_snapshot' => $product->price,
        'status' => 'success',
    ]);

    Payment::create([
        'order_id' => $order->id,
        'attempt_number' => 1,
        'midtrans_order_id' => 'ORD-SUM-001-ATT1',
        'midtrans_transaction_id' => 'mid-secret-trx-001',
        'snap_token' => 'snap-secret-token-001',
        'amount' => 38000,
        'status' => PaymentStatus::PAID,
        'paid_at' => now(),
    ]);

    TopUpTransaction::create([
        'order_id' => $order->id,
        'provider' => 'mock',
        'provider_reference_id' => 'MOCK-SECRET-REF',
        'idempotency_key' => 'TOPUP-ORD-SUM-001',
        'status' => 'success',
        'request_payload' => ['internal_token' => 'do-not-leak'],
        'response_payload' => ['message' => 'ok', 'raw_secret' => 'hidden'],
        'attempt_count' => 1,
        'submitted_at' => now(),
        'reconciliation_required' => false,
    ]);

    $detailResponse = $this->actingAs($user, 'sanctum')
        ->getJson("/api/orders/{$order->id}");

    $detailResponse->assertStatus(200)
        ->assertJsonPath('data.status', 'success')
        ->assertJsonPath('data.payment_status', 'paid')
        ->assertJsonPath('data.top_up_status', 'success')
        ->assertJsonPath('data.failure_message', null)
        ->assertJsonMissingPath('data.snap_token')
        ->assertJsonMissingPath('data.midtrans_transaction_id')
        ->assertJsonMissingPath('data.provider_reference_id')
        ->assertJsonMissingPath('data.idempotency_key')
        ->assertJsonMissingPath('data.request_payload')
        ->assertJsonMissingPath('data.response_payload');

    $listResponse = $this->actingAs($user, 'sanctum')->getJson('/api/orders');

    $listResponse->assertStatus(200)
        ->assertJsonPath('data.0.payment_status', 'paid')
        ->assertJsonPath('data.0.top_up_status', 'success')
        ->assertJsonPath('data.0.failure_message', null);
});

it('mensanitasi failure_message saat payment paid tetapi top-up failed atau reconciling', function () {
    $user = User::factory()->create();
    $game = Game::factory()->create(['requires_server_id' => false]);
    $product = Product::factory()->create(['game_id' => $game->id, 'price' => 38000]);

    $failedOrder = Order::create([
        'order_number' => 'ORD-FAIL-SAFE-001',
        'user_id' => $user->id,
        'product_id' => $product->id,
        'game_account_id' => '123456789',
        'product_name_snapshot' => $product->name,
        'price_snapshot' => $product->price,
        'status' => 'failed',
    ]);

    Payment::create([
        'order_id' => $failedOrder->id,
        'attempt_number' => 1,
        'midtrans_order_id' => 'ORD-FAIL-SAFE-001',
        'amount' => 38000,
        'status' => PaymentStatus::PAID,
        'paid_at' => now(),
    ]);

    TopUpTransaction::create([
        'order_id' => $failedOrder->id,
        'provider' => 'mock',
        'provider_reference_id' => 'MOCK-FAIL-REF',
        'idempotency_key' => 'TOPUP-ORD-FAIL-SAFE-001',
        'status' => 'failed',
        'response_payload' => [
            'message' => 'API key mid-server-secret gagal pada https://internal-provider.local',
            'error' => 'SQLSTATE[42P01]: Undefined table',
        ],
        'attempt_count' => 1,
        'submitted_at' => now(),
        'reconciliation_required' => false,
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->getJson("/api/orders/{$failedOrder->id}");

    $response->assertStatus(200)
        ->assertJsonPath('data.status', 'failed')
        ->assertJsonPath('data.payment_status', 'paid')
        ->assertJsonPath('data.top_up_status', 'failed');

    $failureMessage = (string) $response->json('data.failure_message');
    expect($failureMessage)->toContain('Pembayaran Anda telah diterima')
        ->and($failureMessage)->not->toContain('mid-server-secret')
        ->and($failureMessage)->not->toContain('internal-provider.local')
        ->and($failureMessage)->not->toContain('SQLSTATE');

    $reconcilingOrder = Order::create([
        'order_number' => 'ORD-RECON-SAFE-002',
        'user_id' => $user->id,
        'product_id' => $product->id,
        'game_account_id' => '987654321',
        'product_name_snapshot' => $product->name,
        'price_snapshot' => $product->price,
        'status' => 'processing',
    ]);

    Payment::create([
        'order_id' => $reconcilingOrder->id,
        'attempt_number' => 1,
        'midtrans_order_id' => 'ORD-RECON-SAFE-002',
        'amount' => 38000,
        'status' => PaymentStatus::PAID,
        'paid_at' => now(),
    ]);

    TopUpTransaction::create([
        'order_id' => $reconcilingOrder->id,
        'provider' => 'mock',
        'idempotency_key' => 'TOPUP-ORD-RECON-SAFE-002',
        'status' => 'reconciling',
        'response_payload' => [
            'error' => 'cURL error 28: internal-secret-endpoint timeout',
        ],
        'attempt_count' => 1,
        'submitted_at' => now(),
        'reconciliation_required' => true,
    ]);

    $this->actingAs($user, 'sanctum')
        ->getJson("/api/orders/{$reconcilingOrder->id}")
        ->assertStatus(200)
        ->assertJsonPath('data.status', 'processing')
        ->assertJsonPath('data.payment_status', 'paid')
        ->assertJsonPath('data.top_up_status', 'reconciling')
        ->assertJsonPath('data.failure_message', null);
});

it('menolak parameter game nonnumerik pada validate-account dengan 404 JSON tanpa 500', function (string $invalidGameParam) {
    $user = User::factory()->create();

    $this->actingAs($user, 'sanctum')
        ->postJson("/api/games/{$invalidGameParam}/validate-account", [
            'game_account_id' => '123456789',
        ])
        ->assertStatus(404)
        ->assertHeader('content-type', 'application/json')
        ->assertJsonStructure(['message']);
})->with([
    'slug game' => ['mobile-legends'],
    'string alfabet' => ['abc'],
    'alfanumerik' => ['12abc'],
    'negatif' => ['-1'],
]);

it('menolak parameter order nonnumerik pada detail order dengan 404 JSON tanpa 500', function (string $invalidOrderParam) {
    $user = User::factory()->create();

    $this->actingAs($user, 'sanctum')
        ->getJson("/api/orders/{$invalidOrderParam}")
        ->assertStatus(404)
        ->assertHeader('content-type', 'application/json')
        ->assertJsonStructure(['message']);
})->with([
    'string alfabet' => ['abc'],
    'order number' => ['ORD-20261212-HMYNOU'],
    'alfanumerik' => ['14abc'],
    'negatif' => ['-1'],
]);

it('parameter game dan order numerik tetap bekerja dengan autentikasi dan ownership policy', function () {
    $owner = User::factory()->create();
    $other = User::factory()->create();
    $game = Game::factory()->create(['is_active' => true, 'requires_server_id' => false]);
    $product = Product::factory()->create(['game_id' => $game->id, 'price' => 20000]);

    $order = Order::create([
        'order_number' => 'ORD-ROUTE-NUM-1',
        'user_id' => $owner->id,
        'product_id' => $product->id,
        'game_account_id' => '123456789',
        'product_name_snapshot' => $product->name,
        'price_snapshot' => $product->price,
        'status' => 'pending',
    ]);

    // Guest remains blocked with 401 on numeric IDs
    $this->postJson("/api/games/{$game->id}/validate-account", [
        'game_account_id' => '123456789',
    ])->assertStatus(401);
    $this->getJson("/api/orders/{$order->id}")->assertStatus(401);

    // Non-owner remains blocked with 403 on numeric order ID
    $this->actingAs($other, 'sanctum')
        ->getJson("/api/orders/{$order->id}")
        ->assertStatus(403);

    // Owner succeeds on numeric game & order IDs
    $this->actingAs($owner, 'sanctum')
        ->postJson("/api/games/{$game->id}/validate-account", [
            'game_account_id' => '123456789',
        ])
        ->assertStatus(200)
        ->assertJsonPath('data.valid', true);

    $this->actingAs($owner, 'sanctum')
        ->getJson("/api/orders/{$order->id}")
        ->assertStatus(200)
        ->assertJsonPath('data.id', $order->id);
});

it('menolak validasi akun untuk game nonaktif dengan 404 walau game memerlukan server id dan server id tidak dikirim', function () {
    $user = User::factory()->create();
    $inactiveGame = Game::factory()->create([
        'is_active' => false,
        'requires_server_id' => true,
    ]);

    $this->actingAs($user, 'sanctum')
        ->postJson("/api/games/{$inactiveGame->id}/validate-account", [
            'game_account_id' => '123456789',
        ])
        ->assertStatus(404)
        ->assertJsonPath('message', 'Game tidak tersedia.');

    // Validasi format input dasar tetap mengembalikan 422 bila game_account_id tidak valid.
    $this->actingAs($user, 'sanctum')
        ->postJson("/api/games/{$inactiveGame->id}/validate-account", [])
        ->assertStatus(422)
        ->assertJsonValidationErrors('game_account_id');
});

it('service layer menolak game_account_id kosong atau hanya whitespace tanpa membuat order', function (string $invalidAccountId) {
    $user = User::factory()->create();
    $game = Game::factory()->create(['is_active' => true, 'requires_server_id' => false]);
    $product = Product::factory()->create(['game_id' => $game->id, 'is_active' => true]);

    expect(fn () => app(OrderService::class)->createOrder($user, $product, $invalidAccountId, null))
        ->toThrow(ValidationException::class);

    expect(Order::count())->toBe(0);
})->with([
    'string kosong' => [''],
    'hanya spasi' => ['   '],
    'tab dan newline' => ["\t\n "],
]);

it('menolak pembuatan order tanpa autentikasi dengan status 401', function () {
    $game = Game::factory()->create(['is_active' => true, 'requires_server_id' => false]);
    $product = Product::factory()->create(['game_id' => $game->id, 'is_active' => true]);

    $this->postJson('/api/orders', [
        'product_id' => $product->id,
        'game_account_id' => '123456789',
    ])->assertStatus(401);

    expect(Order::count())->toBe(0);
});

it('mengabaikan user_id pada payload dan selalu membuat order untuk user yang terautentikasi', function () {
    $authenticatedUser = User::factory()->create();
    $victimUser = User::factory()->create();
    $game = Game::factory()->create(['is_active' => true, 'requires_server_id' => false]);
    $product = Product::factory()->create(['game_id' => $game->id, 'is_active' => true, 'price' => 25000]);

    $response = $this->actingAs($authenticatedUser, 'sanctum')
        ->postJson('/api/orders', [
            'user_id' => $victimUser->id,
            'product_id' => $product->id,
            'game_account_id' => '123456789',
        ]);

    $response->assertStatus(201)
        ->assertJsonPath('data.price', '25000.00');

    $orderId = $response->json('data.id');
    $order = Order::findOrFail($orderId);

    expect($order->user_id)->toBe($authenticatedUser->id)
        ->and($order->user_id)->not->toBe($victimUser->id);

    $this->actingAs($victimUser, 'sanctum')
        ->getJson("/api/orders/{$order->id}")
        ->assertStatus(403);
});

it('menyertakan metadata game_name dan game_slug pada OrderResource dan endpoint orders tanpa N+1', function () {
    $user = User::factory()->create();
    $game = Game::factory()->create([
        'name' => 'Mobile Legends',
        'slug' => 'mobile-legends',
        'is_active' => true,
        'requires_server_id' => true,
    ]);
    $product = Product::factory()->create([
        'game_id' => $game->id,
        'name' => '86 Diamonds',
        'price' => 20000,
    ]);

    $createResponse = $this->actingAs($user, 'sanctum')->postJson('/api/orders', [
        'game_id' => $game->id,
        'product_id' => $product->id,
        'game_account_id' => '123456789',
        'game_server_id' => '2001',
    ]);

    $createResponse->assertStatus(201)
        ->assertJsonPath('data.game_name', 'Mobile Legends')
        ->assertJsonPath('data.game_slug', 'mobile-legends')
        ->assertJsonPath('data.product_name', '86 Diamonds')
        ->assertJsonPath('data.price', '20000.00');

    $orderId = $createResponse->json('data.id');

    // Nonaktifkan game setelah order dibuat untuk memastikan histori order tetap menampilkan nama game.
    $game->update(['is_active' => false]);

    $this->actingAs($user, 'sanctum')
        ->getJson("/api/orders/{$orderId}")
        ->assertStatus(200)
        ->assertJsonPath('data.game_name', 'Mobile Legends')
        ->assertJsonPath('data.game_slug', 'mobile-legends')
        ->assertJsonPath('data.product_name', '86 Diamonds');

    // Buat beberapa order tambahan untuk verifikasi list + bebas N+1.
    foreach (range(1, 5) as $i) {
        Order::create([
            'order_number' => "ORD-META-LIST-{$i}",
            'user_id' => $user->id,
            'product_id' => $product->id,
            'game_account_id' => '123456789',
            'game_server_id' => '2001',
            'product_name_snapshot' => $product->name,
            'price_snapshot' => $product->price,
            'status' => 'pending',
        ]);
    }

    DB::flushQueryLog();
    DB::enableQueryLog();

    $listResponse = $this->actingAs($user, 'sanctum')->getJson('/api/orders');

    $queryCount = count(DB::getQueryLog());
    DB::disableQueryLog();

    $listResponse->assertStatus(200)
        ->assertJsonCount(6, 'data')
        ->assertJsonPath('data.0.game_name', 'Mobile Legends')
        ->assertJsonPath('data.0.game_slug', 'mobile-legends');

    // Auth/user + count + orders + payment + top_up + product + game = konstan (<= 8 query).
    expect($queryCount)->toBeLessThanOrEqual(8);
});

it('tetap aman mengembalikan null untuk game_name dan game_slug bila relasi produk atau game tidak tersedia', function () {
    $user = User::factory()->create();
    $game = Game::factory()->create(['requires_server_id' => false]);
    $product = Product::factory()->create(['game_id' => $game->id, 'price' => 15000]);

    $order = Order::create([
        'order_number' => 'ORD-NO-REL-001',
        'user_id' => $user->id,
        'product_id' => $product->id,
        'game_account_id' => '11223344',
        'product_name_snapshot' => 'Legacy Pack',
        'price_snapshot' => 15000,
        'status' => 'pending',
    ]);

    $order->setRelation('product', null);

    $resolved = (new OrderResource($order))->resolve();

    expect($resolved['game_name'])->toBeNull()
        ->and($resolved['game_slug'])->toBeNull()
        ->and($resolved['product_name'])->toBe('Legacy Pack')
        ->and($resolved['order_number'])->toBe('ORD-NO-REL-001');
});
