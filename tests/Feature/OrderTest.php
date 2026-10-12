<?php

use App\Models\Game;
use App\Models\Product;
use App\Models\User;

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

it('riwayat order hanya menampilkan order milik user yang login', function () {
    $user = User::factory()->create();
    $other = User::factory()->create();
    $game = Game::factory()->create(['requires_server_id' => false]);
    $product = Product::factory()->create(['game_id' => $game->id]);

    $this->actingAs($user, 'sanctum')->postJson('/api/orders', [
        'product_id' => $product->id, 'game_account_id' => '111',
    ]);
    $this->actingAs($other, 'sanctum')->postJson('/api/orders', [
        'product_id' => $product->id, 'game_account_id' => '222',
    ]);

    $response = $this->actingAs($user, 'sanctum')->getJson('/api/orders');

    $response->assertStatus(200)->assertJsonCount(1, 'data');
});