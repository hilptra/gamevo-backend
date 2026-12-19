<?php

use App\Models\Game;
use App\Models\Product;

it('menampilkan daftar game yang aktif saja', function () {
    Game::factory()->create(['is_active' => true]);
    Game::factory()->create(['is_active' => false]);

    $response = $this->getJson('/api/games');

    $response->assertStatus(200)->assertJsonCount(1, 'data');
});

it('menampilkan detail game beserta produknya', function () {
    $game = Game::factory()->create(['slug' => 'mobile-legends']);
    Product::factory()->count(2)->create(['game_id' => $game->id, 'is_active' => true]);

    $response = $this->getJson('/api/games/mobile-legends');

    $response->assertStatus(200)->assertJsonCount(2, 'data.products');
});

it('404 untuk slug game yang tidak ada', function () {
    $this->getJson('/api/games/tidak-ada')->assertStatus(404);
});

it('data sensitif (base_price, is_active) tidak bocor di response', function () {
    $game = Game::factory()->create();
    Product::factory()->create(['game_id' => $game->id]);

    $response = $this->getJson('/api/products');

    $response->assertStatus(200)
        ->assertJsonMissingPath('data.0.base_price')
        ->assertJsonMissingPath('data.0.is_active');
});

it('filter produk berdasarkan game_id', function () {
    $gameA = Game::factory()->create();
    $gameB = Game::factory()->create();
    Product::factory()->create(['game_id' => $gameA->id]);
    Product::factory()->create(['game_id' => $gameB->id]);

    $response = $this->getJson("/api/products?game_id={$gameA->id}");

    $response->assertStatus(200)->assertJsonCount(1, 'data');
});

it('menolak game_id dengan format tidak valid atau tidak ditemukan dengan 422', function () {
    $this->getJson('/api/products?game_id=abc')
        ->assertStatus(422)
        ->assertJsonValidationErrors('game_id');

    $this->getJson('/api/products?game_id=-1')
        ->assertStatus(422)
        ->assertJsonValidationErrors('game_id');

    $this->getJson('/api/products?game_id=999999')
        ->assertStatus(422)
        ->assertJsonValidationErrors('game_id');
});

it('mengabaikan filter ketika game_id kosong atau tidak dikirim', function () {
    $game = Game::factory()->create(['is_active' => true]);
    $inactiveGame = Game::factory()->create(['is_active' => false]);
    Product::factory()->count(2)->create(['game_id' => $game->id, 'is_active' => true]);
    Product::factory()->create(['game_id' => $inactiveGame->id, 'is_active' => true]);

    $this->getJson('/api/products?game_id=')
        ->assertStatus(200)
        ->assertJsonCount(2, 'data');

    $this->getJson('/api/products')
        ->assertStatus(200)
        ->assertJsonCount(2, 'data');
});

it('mendukung pagination default, per_page maksimum, dan pembatasan per_page melebihi batas pada produk', function () {
    $game = Game::factory()->create(['is_active' => true]);
    Product::factory()->count(60)->create(['game_id' => $game->id, 'is_active' => true]);

    $this->getJson('/api/products')
        ->assertStatus(200)
        ->assertJsonCount(15, 'data')
        ->assertJsonPath('meta.per_page', 15)
        ->assertJsonPath('meta.total', 60);

    $this->getJson('/api/products?per_page=50')
        ->assertStatus(200)
        ->assertJsonCount(50, 'data')
        ->assertJsonPath('meta.per_page', 50);

    $this->getJson('/api/products?per_page=500')
        ->assertStatus(200)
        ->assertJsonCount(50, 'data')
        ->assertJsonPath('meta.per_page', 50);
});

it('mengurutkan produk pada detail game berdasarkan sort_order lalu id sebagai tie-breaker deterministik', function () {
    $game = Game::factory()->create(['slug' => 'mlbb-sort-test', 'is_active' => true]);

    $higherSortEarlierId = Product::factory()->create([
        'game_id' => $game->id,
        'name' => 'Paket B',
        'sort_order' => 2,
        'is_active' => true,
    ]);
    $tieFirst = Product::factory()->create([
        'game_id' => $game->id,
        'name' => 'Paket Tie 1',
        'sort_order' => 5,
        'is_active' => true,
    ]);
    $tieSecond = Product::factory()->create([
        'game_id' => $game->id,
        'name' => 'Paket Tie 2',
        'sort_order' => 5,
        'is_active' => true,
    ]);
    $lowestSortLaterId = Product::factory()->create([
        'game_id' => $game->id,
        'name' => 'Paket A',
        'sort_order' => 1,
        'is_active' => true,
    ]);

    $response = $this->getJson('/api/games/mlbb-sort-test')->assertOk();

    $returnedIds = collect($response->json('data.products'))->pluck('id')->all();

    expect($returnedIds)->toBe([
        $lowestSortLaterId->id,
        $higherSortEarlierId->id,
        $tieFirst->id,
        $tieSecond->id,
    ]);
});
