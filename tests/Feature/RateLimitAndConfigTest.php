<?php

use App\Models\Game;
use App\Models\Product;
use App\Models\User;

it('menerapkan rate limit per user pada endpoint sensitif dan memisahkan kuota antar user', function () {
    $userA = User::factory()->create();
    $userB = User::factory()->create();
    $game = Game::factory()->create(['is_active' => true, 'requires_server_id' => false]);
    $product = Product::factory()->create(['game_id' => $game->id, 'is_active' => true]);

    for ($i = 0; $i < 10; $i++) {
        $this->actingAs($userA, 'sanctum')->postJson('/api/orders', [
            'product_id' => $product->id,
            'game_account_id' => '123456',
        ])->assertStatus(201);
    }

    // 11th request for userA is throttled
    $this->actingAs($userA, 'sanctum')->postJson('/api/orders', [
        'product_id' => $product->id,
        'game_account_id' => '123456',
    ])->assertStatus(429);

    // userB has an independent quota
    $this->actingAs($userB, 'sanctum')->postJson('/api/orders', [
        'product_id' => $product->id,
        'game_account_id' => '123456',
    ])->assertStatus(201);
});

it('webhook midtrans tetap dapat diproses normal di bawah limiter webhook', function () {
    for ($i = 0; $i < 15; $i++) {
        $this->postJson('/api/webhooks/payment', [
            'order_id' => 'ORD-BURST',
        ])->assertStatus(422);
    }
});

it('konfigurasi sanctum expiration dan cors aman', function () {
    expect(config('cors.allowed_origins'))->not->toContain('*');
    expect(config('cors.allowed_methods'))->not->toContain('*');
    expect(config('cors.allowed_headers'))->not->toContain('*');
    expect(config('sanctum.expiration'))->toBeNull();
});

it('parsing SANCTUM_EXPIRATION menangani nilai kosong, tidak valid, dan integer positif dengan aman', function () {
    $repo = \Illuminate\Support\Env::getRepository();
    $original = $repo->get('SANCTUM_EXPIRATION');

    try {
        foreach (['', 'abc', '0', '-1'] as $invalidValue) {
            $repo->set('SANCTUM_EXPIRATION', $invalidValue);
            $config = require config_path('sanctum.php');
            expect($config['expiration'])->toBeNull();
        }

        $repo->set('SANCTUM_EXPIRATION', '60');
        $config = require config_path('sanctum.php');
        expect($config['expiration'])->toBe(60);
    } finally {
        if ($original === null) {
            $repo->clear('SANCTUM_EXPIRATION');
        } else {
            $repo->set('SANCTUM_EXPIRATION', $original);
        }
    }
});
