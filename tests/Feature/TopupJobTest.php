<?php

use App\Jobs\ProcessTopUp;
use App\Models\Game;
use App\Models\Order;
use App\Models\Product;
use App\Models\TopUpTransaction;
use App\Models\User;
use App\Services\TopUp\TopUpProviderInterface;

it('job menyimpan hasil top up dan update status order saat sukses', function () {
    $this->mock(TopUpProviderInterface::class, function ($mock) {
        $mock->shouldReceive('process')->once()->andReturn([
            'status' => 'success',
            'provider_reference_id' => 'MOCK-TEST',
            'response_payload' => ['message' => 'ok'],
        ]);
    });

    $user = User::factory()->create();
    $game = Game::factory()->create(['requires_server_id' => false]);
    $product = Product::factory()->create(['game_id' => $game->id]);
    $order = Order::create([
        'order_number' => 'ORD-JOB-001',
        'user_id' => $user->id,
        'product_id' => $product->id,
        'game_account_id' => '123',
        'product_name_snapshot' => $product->name,
        'price_snapshot' => 20000,
        'status' => 'paid',
    ]);

    (new ProcessTopUp($order))->handle(app(TopUpProviderInterface::class));

    expect($order->fresh()->status)->toBe('success');

    $this->assertDatabaseHas('top_up_transactions', [
        'order_id' => $order->id,
        'status' => 'success',
        'provider_reference_id' => 'MOCK-TEST',
    ]);
});

it('job update status order jadi failed saat provider gagal', function () {
    $this->mock(TopUpProviderInterface::class, function ($mock) {
        $mock->shouldReceive('process')->once()->andReturn([
            'status' => 'failed',
            'provider_reference_id' => 'MOCK-TEST',
            'response_payload' => ['message' => 'gagal'],
        ]);
    });

    $user = User::factory()->create();
    $game = Game::factory()->create(['requires_server_id' => false]);
    $product = Product::factory()->create(['game_id' => $game->id]);
    $order = Order::create([
        'order_number' => 'ORD-JOB-002',
        'user_id' => $user->id,
        'product_id' => $product->id,
        'game_account_id' => '123',
        'product_name_snapshot' => $product->name,
        'price_snapshot' => 20000,
        'status' => 'paid',
    ]);

    (new ProcessTopUp($order))->handle(app(TopUpProviderInterface::class));

    expect($order->fresh()->status)->toBe('failed');
});