<?php

use App\Jobs\ProcessTopUp;
use App\Models\Game;
use App\Models\Order;
use App\Models\Product;
use App\Models\TopUpTransaction;
use App\Models\User;
use App\Services\TopUp\TopUpProviderInterface;

function createOrderWithStatus(string $status): Order
{
    $user = User::factory()->create();
    $game = Game::factory()->create(['requires_server_id' => false]);
    $product = Product::factory()->create(['game_id' => $game->id]);

    return Order::create([
        'order_number' => 'ORD-JOB-'.uniqid(),
        'user_id' => $user->id,
        'product_id' => $product->id,
        'game_account_id' => '123',
        'product_name_snapshot' => $product->name,
        'price_snapshot' => 20000,
        'status' => $status,
    ]);
}

it('job menyimpan hasil top up dan update status order saat sukses', function () {
    $this->mock(TopUpProviderInterface::class, function ($mock) {
        $mock->shouldReceive('process')->once()->andReturn([
            'status' => 'success',
            'provider_reference_id' => 'MOCK-TEST',
            'response_payload' => ['message' => 'ok'],
        ]);
    });

    $order = createOrderWithStatus('paid');

    (new ProcessTopUp($order))->handle(app(TopUpProviderInterface::class));

    expect($order->fresh()->status)->toBe('success');

    $this->assertDatabaseHas('top_up_transactions', [
        'order_id' => $order->id,
        'status' => 'success',
        'provider_reference_id' => 'MOCK-TEST',
        'attempt_count' => 1,
        'reconciliation_required' => false,
    ]);
});

it('order dengan status pending tidak diproses oleh job top up', function () {
    $this->mock(TopUpProviderInterface::class, function ($mock) {
        $mock->shouldNotReceive('process');
    });

    $order = createOrderWithStatus('pending');

    (new ProcessTopUp($order))->handle(app(TopUpProviderInterface::class));

    expect($order->fresh()->status)->toBe('pending');
    expect(TopUpTransaction::where('order_id', $order->id)->exists())->toBeFalse();
});

it('order yang sudah success tidak dapat diproses kembali', function () {
    $this->mock(TopUpProviderInterface::class, function ($mock) {
        $mock->shouldNotReceive('process');
    });

    $order = createOrderWithStatus('success');

    (new ProcessTopUp($order))->handle(app(TopUpProviderInterface::class));

    expect($order->fresh()->status)->toBe('success');
});

it('dua job bersamaan hanya menghasilkan satu provider submission', function () {
    $order = createOrderWithStatus('paid');

    $this->mock(TopUpProviderInterface::class, function ($mock) use ($order) {
        $mock->shouldReceive('process')
            ->once()
            ->andReturnUsing(function () use ($order) {
                // Simulate a concurrent second worker entering handle() while Job 1 is in flight
                (new ProcessTopUp($order))->handle(app(TopUpProviderInterface::class));

                return [
                    'status' => 'success',
                    'provider_reference_id' => 'MOCK-CONCURRENT',
                    'response_payload' => ['message' => 'ok'],
                ];
            });
    });

    (new ProcessTopUp($order))->handle(app(TopUpProviderInterface::class));

    expect($order->fresh()->status)->toBe('success');
    expect(TopUpTransaction::where('order_id', $order->id)->count())->toBe(1);
    expect(TopUpTransaction::where('order_id', $order->id)->first()->attempt_count)->toBe(1);
});

it('job kedua tidak melakukan submission ketika transaksi sedang in_flight atau pasca worker crash', function () {
    $this->mock(TopUpProviderInterface::class, function ($mock) {
        $mock->shouldNotReceive('process');
    });

    $order = createOrderWithStatus('processing');
    TopUpTransaction::create([
        'order_id' => $order->id,
        'provider' => 'mock',
        'idempotency_key' => "TOPUP-{$order->order_number}",
        'status' => 'in_flight',
        'attempt_count' => 1,
        'submitted_at' => now()->subSeconds(15),
        'reconciliation_required' => true,
    ]);

    (new ProcessTopUp($order))->handle(app(TopUpProviderInterface::class));

    expect($order->fresh()->status)->toBe('processing');
    expect(TopUpTransaction::where('order_id', $order->id)->first()->attempt_count)->toBe(1);
});

it('provider success dan provider failed tidak dapat diproses ulang oleh job duplikat', function () {
    $this->mock(TopUpProviderInterface::class, function ($mock) {
        $mock->shouldReceive('process')->twice()->andReturn(
            [
                'status' => 'success',
                'provider_reference_id' => 'MOCK-SUC',
                'response_payload' => ['message' => 'ok'],
            ],
            [
                'status' => 'failed',
                'provider_reference_id' => 'MOCK-FAIL',
                'response_payload' => ['message' => 'gagal'],
            ]
        );
    });

    $successOrder = createOrderWithStatus('paid');
    (new ProcessTopUp($successOrder))->handle(app(TopUpProviderInterface::class));
    (new ProcessTopUp($successOrder))->handle(app(TopUpProviderInterface::class));
    expect($successOrder->fresh()->status)->toBe('success');

    $failedOrder = createOrderWithStatus('paid');
    (new ProcessTopUp($failedOrder))->handle(app(TopUpProviderInterface::class));
    (new ProcessTopUp($failedOrder))->handle(app(TopUpProviderInterface::class));
    expect($failedOrder->fresh()->status)->toBe('failed');
    expect(TopUpTransaction::where('order_id', $failedOrder->id)->first()->attempt_count)->toBe(1);
});

it('respons pending dari provider masuk ke alur rekonsiliasi aman tanpa submission kedua', function () {
    $this->mock(TopUpProviderInterface::class, function ($mock) {
        $mock->shouldReceive('process')->once()->andReturn([
            'status' => 'pending',
            'provider_reference_id' => 'MOCK-PEND-1',
            'response_payload' => ['message' => 'processing'],
        ]);
    });

    $order = createOrderWithStatus('paid');

    (new ProcessTopUp($order))->handle(app(TopUpProviderInterface::class));
    // Second run must NOT submit a second top-up request to provider
    (new ProcessTopUp($order))->handle(app(TopUpProviderInterface::class));

    $transaction = TopUpTransaction::where('order_id', $order->id)->first();
    expect($order->fresh()->status)->toBe('processing');
    expect($transaction->status)->toBe('reconciling');
    expect($transaction->reconciliation_required)->toBeTrue();
    expect($transaction->attempt_count)->toBe(1);
});

it('timeout atau exception provider menandai rekonsiliasi tanpa submit ulang secara membabi buta', function () {
    $this->mock(TopUpProviderInterface::class, function ($mock) {
        $mock->shouldReceive('process')
            ->once()
            ->andThrow(new RuntimeException('cURL timeout'));
    });

    $order = createOrderWithStatus('paid');

    (new ProcessTopUp($order))->handle(app(TopUpProviderInterface::class));
    (new ProcessTopUp($order))->handle(app(TopUpProviderInterface::class));

    $transaction = TopUpTransaction::where('order_id', $order->id)->first();
    expect($order->fresh()->status)->toBe('processing');
    expect($transaction->status)->toBe('reconciling');
    expect($transaction->reconciliation_required)->toBeTrue();
    expect($transaction->attempt_count)->toBe(1);
});

it('kegagalan update database setelah provider menerima submission tidak menyebabkan submission kedua', function () {
    $order = createOrderWithStatus('paid');

    $this->mock(TopUpProviderInterface::class, function ($mock) {
        $mock->shouldReceive('process')
            ->once()
            ->andReturn([
                'status' => 'success',
                'provider_reference_id' => 'MOCK-DB-FAIL',
                'response_payload' => ['message' => 'ok'],
            ]);
    });

    // Force post-provider DB update to fail once after claim has already committed
    $failedOnce = false;
    TopUpTransaction::updating(function (TopUpTransaction $tx) use (&$failedOnce) {
        if (! $failedOnce && $tx->status === 'success') {
            $failedOnce = true;
            throw new RuntimeException('Simulated DB write failure after provider submission');
        }
    });

    try {
        (new ProcessTopUp($order))->handle(app(TopUpProviderInterface::class));
    } catch (RuntimeException) {
        // Expected simulated DB failure
    } finally {
        TopUpTransaction::flushEventListeners();
    }

    // Retry must NOT re-submit to provider because claim marker (in_flight + reconciliation_required) was committed
    (new ProcessTopUp($order))->handle(app(TopUpProviderInterface::class));

    $transaction = TopUpTransaction::where('order_id', $order->id)->first();
    expect($transaction->status)->toBe('in_flight');
    expect($transaction->reconciliation_required)->toBeTrue();
    expect($transaction->attempt_count)->toBe(1);
});
