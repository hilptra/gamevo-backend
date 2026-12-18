<?php

use App\Enums\PaymentStatus;
use App\Exceptions\InvalidTopUpProviderException;
use App\Http\Resources\Admin\AdminOrderResource;
use App\Http\Resources\Admin\AdminTopUpResource;
use App\Http\Resources\OrderResource;
use App\Jobs\ProcessTopUp;
use App\Models\Game;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\TopUpTransaction;
use App\Models\User;
use App\Services\TopUp\MockTopUpProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

function makeDemoPaidOrder(string $gameSlug = 'mobile-legends', string $productName = '86 Diamonds'): Order
{
    $user = User::factory()->create();
    $game = Game::firstOrCreate(
        ['slug' => $gameSlug],
        [
            'name' => $gameSlug === 'steam-wallet' ? 'Steam Wallet' : 'Mobile Legends',
            'requires_server_id' => $gameSlug !== 'steam-wallet',
            'is_active' => true,
        ]
    );
    $product = Product::factory()->create([
        'game_id' => $game->id,
        'name' => $productName,
        'price' => '20000.00',
        'base_price' => '17000.00',
        'product_type' => 'currency',
        'is_active' => true,
    ]);

    $order = Order::create([
        'order_number' => 'ORD-DEMO-'.strtoupper(bin2hex(random_bytes(4))),
        'user_id' => $user->id,
        'product_id' => $product->id,
        'game_account_id' => '12345678',
        'game_server_id' => $gameSlug !== 'steam-wallet' ? '2001' : null,
        'product_name_snapshot' => $product->name,
        'price_snapshot' => $product->price,
        'status' => 'paid',
    ]);

    Payment::create([
        'order_id' => $order->id,
        'midtrans_order_id' => 'PAY-DEMO-'.$order->id.'-1',
        'attempt_number' => 1,
        'amount' => $order->price_snapshot,
        'status' => PaymentStatus::PAID,
        'paid_at' => now(),
    ]);

    return $order->load(['user', 'product.game', 'payment']);
}

it('marks MockTopUpProvider always_success transactions as simulated demo without external delivery claims', function () {
    Http::fake();
    $order = makeDemoPaidOrder();

    ProcessTopUp::dispatchSync($order);

    $order->refresh();
    $tx = TopUpTransaction::where('order_id', $order->id)->firstOrFail();

    expect($order->status)->toBe('success')
        ->and($tx->status)->toBe('success')
        ->and($tx->provider)->toBe('mock')
        ->and($tx->provider_reference_id)->toStartWith('MOCK-')
        ->and($tx->response_payload['is_simulated'] ?? null)->toBeTrue()
        ->and($tx->response_payload['environment'] ?? null)->toBe('demo')
        ->and($tx->response_payload['message'] ?? '')->toContain('Simulasi')
        ->and($tx->response_payload['message'] ?? '')->toContain('Tidak ada pengiriman produk melalui provider eksternal');

    Http::assertNothingSent();
});

it('marks MockTopUpProvider always_failed transactions as simulated demo', function () {
    Http::fake();
    config(['services.topup.mock_mode' => MockTopUpProvider::MODE_ALWAYS_FAILED]);
    $order = makeDemoPaidOrder();

    ProcessTopUp::dispatchSync($order);

    $order->refresh();
    $tx = TopUpTransaction::where('order_id', $order->id)->firstOrFail();

    expect($order->status)->toBe('failed')
        ->and($tx->status)->toBe('failed')
        ->and($tx->provider)->toBe('mock')
        ->and($tx->provider_reference_id)->toStartWith('MOCK-')
        ->and($tx->response_payload['is_simulated'] ?? null)->toBeTrue()
        ->and($tx->response_payload['environment'] ?? null)->toBe('demo')
        ->and($tx->response_payload['message'] ?? '')->toContain('Simulasi top-up gagal')
        ->and($tx->response_payload['message'] ?? '')->toContain('Tidak ada pengiriman produk melalui provider eksternal');

    Http::assertNothingSent();
});

it('keeps MockTopUpProvider always_pending transactions in reconciling state with simulation metadata', function () {
    Http::fake();
    config(['services.topup.mock_mode' => MockTopUpProvider::MODE_ALWAYS_PENDING]);
    $order = makeDemoPaidOrder();

    ProcessTopUp::dispatchSync($order);

    $order->refresh();
    $tx = TopUpTransaction::where('order_id', $order->id)->firstOrFail();

    expect($order->status)->toBe('processing')
        ->and($tx->status)->toBe('reconciling')
        ->and($tx->reconciliation_required)->toBeTrue()
        ->and($tx->provider)->toBe('mock')
        ->and($tx->provider_reference_id)->toStartWith('MOCK-')
        ->and($tx->response_payload['is_simulated'] ?? null)->toBeTrue()
        ->and($tx->response_payload['environment'] ?? null)->toBe('demo')
        ->and($tx->response_payload['message'] ?? '')->toContain('Simulasi top-up masih tertunda');

    Http::assertNothingSent();
});

it('does not claim voucher PIN/SN delivery for Steam Wallet in MockTopUpProvider', function () {
    Http::fake();
    config(['services.topup.mock_mode' => MockTopUpProvider::MODE_ALWAYS_SUCCESS]);
    $order = makeDemoPaidOrder('steam-wallet', 'Steam Wallet Rp12.000');

    ProcessTopUp::dispatchSync($order);

    $tx = TopUpTransaction::where('order_id', $order->id)->firstOrFail();
    $message = (string) ($tx->response_payload['message'] ?? '');

    expect($tx->status)->toBe('success')
        ->and($message)->toContain('Simulasi')
        ->and($message)->not->toContain('PIN')
        ->and($message)->not->toContain('SN')
        ->and(strtolower($message))->not->toContain('kode voucher');

    Http::assertNothingSent();
});

it('exposes simulation metadata in OrderResource, AdminTopUpResource, and AdminOrderResource while preserving compatibility', function () {
    $mockOrder = makeDemoPaidOrder();
    ProcessTopUp::dispatchSync($mockOrder);
    $mockOrder->refresh();
    $mockOrder->load(['user', 'product.game', 'payment', 'payments', 'topUpTransaction']);
    $mockTx = $mockOrder->topUpTransaction->load(['order.user', 'order.product.game', 'order.payment']);

    $request = Request::create('/');

    $orderJson = (new OrderResource($mockOrder))->toArray($request);
    expect($orderJson['is_simulated'])->toBeTrue()
        ->and($orderJson['environment'])->toBe('demo')
        ->and($orderJson['order_number'])->toBe($mockOrder->order_number)
        ->and($orderJson['status'])->toBe('success')
        ->and(array_key_exists('response_payload', $orderJson))->toBeFalse();

    $adminTopUpJson = (new AdminTopUpResource($mockTx))->toArray($request);
    expect($adminTopUpJson['is_simulated'])->toBeTrue()
        ->and($adminTopUpJson['environment'])->toBe('demo')
        ->and($adminTopUpJson['provider'])->toBe('mock');

    $adminOrderJson = (new AdminOrderResource($mockOrder))->toArray($request);
    expect($adminOrderJson['top_up_transaction']['is_simulated'] ?? null)->toBeTrue()
        ->and($adminOrderJson['top_up_transaction']['environment'] ?? null)->toBe('demo');

    // Non-mock transaction must report is_simulated = false and environment = null
    $realOrder = makeDemoPaidOrder();
    $realTx = TopUpTransaction::create([
        'order_id' => $realOrder->id,
        'provider' => 'iak',
        'idempotency_key' => 'TOPUP-'.$realOrder->order_number,
        'provider_reference_id' => 'IAK-12345',
        'status' => 'success',
        'attempt_count' => 1,
        'reconciliation_required' => false,
        'response_payload' => ['rc' => '00'],
    ]);
    $realOrder->load(['user', 'product.game', 'payment', 'payments', 'topUpTransaction']);
    $realTx->load(['order.user', 'order.product.game', 'order.payment']);

    $realOrderJson = (new OrderResource($realOrder))->toArray($request);
    $realAdminTopUpJson = (new AdminTopUpResource($realTx))->toArray($request);
    $realAdminOrderJson = (new AdminOrderResource($realOrder))->toArray($request);

    expect($realOrderJson['is_simulated'])->toBeFalse()
        ->and($realOrderJson['environment'])->toBeNull()
        ->and($realAdminTopUpJson['is_simulated'])->toBeFalse()
        ->and($realAdminTopUpJson['environment'])->toBeNull()
        ->and($realAdminOrderJson['top_up_transaction']['is_simulated'] ?? null)->toBeFalse()
        ->and(array_key_exists('environment', $realAdminOrderJson['top_up_transaction']))->toBeTrue()
        ->and($realAdminOrderJson['top_up_transaction']['environment'])->toBeNull();
});

it('rejects MockTopUpProvider process and inquireStatus in production environment', function () {
    $order = makeDemoPaidOrder();
    $provider = new MockTopUpProvider(MockTopUpProvider::MODE_ALWAYS_SUCCESS);

    config(['app.env' => 'production']);

    expect(fn () => $provider->process($order, 'TOPUP-'.$order->order_number))
        ->toThrow(InvalidTopUpProviderException::class);

    expect(fn () => $provider->inquireStatus('TOPUP-'.$order->order_number, 'MOCK-1', $order))
        ->toThrow(InvalidTopUpProviderException::class);
});
