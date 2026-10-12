<?php

use App\Models\Game;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\User;
use App\Jobs\ProcessTopUp;
use Illuminate\Support\Facades\Queue;

function buildWebhookPayload(string $orderId, string $grossAmount, string $status = 'settlement'): array
{
    $statusCode = '200';
    $serverKey = config('services.midtrans.server_key');
    $signature = hash('sha512', $orderId . $statusCode . $grossAmount . $serverKey);

    return [
        'order_id' => $orderId,
        'status_code' => $statusCode,
        'gross_amount' => $grossAmount,
        'transaction_status' => $status,
        'transaction_id' => 'test-' . uniqid(),
        'payment_type' => 'bank_transfer',
        'signature_key' => $signature,
    ];
}

it('menolak webhook dengan signature tidak valid', function () {
    $payload = buildWebhookPayload('ORD-TEST-001', '20000.00');
    $payload['signature_key'] = 'signature-palsu';

    $response = $this->postJson('/api/webhooks/payment', $payload);

    $response->assertStatus(403);
    $this->assertDatabaseHas('payment_webhook_logs', ['signature_valid' => false]);
});

it('memproses webhook settlement dan dispatch job top up', function () {
    Queue::fake();

    $user = User::factory()->create();
    $game = Game::factory()->create(['requires_server_id' => false]);
    $product = Product::factory()->create(['game_id' => $game->id, 'price' => 20000]);
    $order = Order::create([
        'order_number' => 'ORD-TEST-001',
        'user_id' => $user->id,
        'product_id' => $product->id,
        'game_account_id' => '123',
        'product_name_snapshot' => $product->name,
        'price_snapshot' => 20000,
        'status' => 'pending',
    ]);
    Payment::create([
        'order_id' => $order->id,
        'midtrans_order_id' => 'ORD-TEST-001',
        'amount' => 20000,
        'status' => 'pending',
    ]);

    $payload = buildWebhookPayload('ORD-TEST-001', '20000.00');

    $response = $this->postJson('/api/webhooks/payment', $payload);

    $response->assertStatus(200);
    expect($order->fresh()->status)->toBe('paid');
    expect(Payment::where('order_id', $order->id)->first()->status)->toBe('settlement');
    Queue::assertPushed(ProcessTopUp::class);
});

it('webhook yang sama dikirim dua kali tidak memproses ulang (idempotent)', function () {
    $user = User::factory()->create();
    $game = Game::factory()->create(['requires_server_id' => false]);
    $product = Product::factory()->create(['game_id' => $game->id, 'price' => 20000]);
    $order = Order::create([
        'order_number' => 'ORD-TEST-002',
        'user_id' => $user->id,
        'product_id' => $product->id,
        'game_account_id' => '123',
        'product_name_snapshot' => $product->name,
        'price_snapshot' => 20000,
        'status' => 'pending',
    ]);
    Payment::create([
        'order_id' => $order->id,
        'midtrans_order_id' => 'ORD-TEST-002',
        'amount' => 20000,
        'status' => 'pending',
    ]);

    $payload = buildWebhookPayload('ORD-TEST-002', '20000.00');

    $this->postJson('/api/webhooks/payment', $payload);
    $firstPaidAt = Payment::where('order_id', $order->id)->first()->paid_at;

    sleep(1);
    $this->postJson('/api/webhooks/payment', $payload);
    $secondPaidAt = Payment::where('order_id', $order->id)->first()->paid_at;

    expect($firstPaidAt->toDateTimeString())->toBe($secondPaidAt->toDateTimeString());
});