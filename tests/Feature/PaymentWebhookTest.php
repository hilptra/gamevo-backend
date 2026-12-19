<?php

use App\Enums\PaymentStatus;
use App\Jobs\ProcessTopUp;
use App\Models\Game;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentWebhookLog;
use App\Models\Product;
use App\Models\TopUpTransaction;
use App\Models\User;
use App\Services\PaymentWebhookService;
use App\Services\TopUp\TopUpProviderInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

function buildWebhookPayload(
    string $orderId,
    string $grossAmount,
    string $status = 'settlement',
    ?string $fraudStatus = null
): array {
    $statusCode = '200';
    $serverKey = (string) config('services.midtrans.server_key');
    $signature = hash('sha512', $orderId.$statusCode.$grossAmount.$serverKey);

    $payload = [
        'order_id' => $orderId,
        'status_code' => $statusCode,
        'gross_amount' => $grossAmount,
        'transaction_status' => $status,
        'transaction_id' => 'test-'.uniqid(),
        'payment_type' => 'bank_transfer',
        'signature_key' => $signature,
    ];

    if ($fraudStatus !== null) {
        $payload['fraud_status'] = $fraudStatus;
    }

    return $payload;
}

function createOrderWithPendingPayment(string $orderNumber, float $amount = 20000): array
{
    $user = User::factory()->create();
    $game = Game::factory()->create(['requires_server_id' => false]);
    $product = Product::factory()->create(['game_id' => $game->id, 'price' => $amount]);
    $order = Order::create([
        'order_number' => $orderNumber,
        'user_id' => $user->id,
        'product_id' => $product->id,
        'game_account_id' => '123',
        'product_name_snapshot' => $product->name,
        'price_snapshot' => $amount,
        'status' => 'pending',
    ]);
    $payment = Payment::create([
        'order_id' => $order->id,
        'attempt_number' => 1,
        'midtrans_order_id' => $orderNumber,
        'amount' => $amount,
        'status' => PaymentStatus::PENDING,
    ]);

    return [$order, $payment];
}

it('menolak webhook dengan signature tidak valid, menyamarkan signature pada log DB, dan mencatat warning aman', function () {
    Log::spy();

    $payload = buildWebhookPayload('ORD-TEST-001', '20000.00');
    $payload['signature_key'] = 'signature-palsu-rahasia';

    $response = $this->postJson('/api/webhooks/payment', $payload);

    $response->assertStatus(403);

    $log = PaymentWebhookLog::latest('id')->first();
    expect($log)->not->toBeNull()
        ->and($log->signature_valid)->toBeFalse()
        ->and($log->processed)->toBeFalse()
        ->and($log->payload['order_id'] ?? null)->toBe('ORD-TEST-001')
        ->and($log->payload['status_code'] ?? null)->toBe('200')
        ->and($log->payload['gross_amount'] ?? null)->toBe('20000.00')
        ->and($log->payload['transaction_status'] ?? null)->toBe('settlement')
        ->and($log->payload['payment_type'] ?? null)->toBe('bank_transfer')
        ->and($log->payload['signature_key'] ?? null)->toBe('[REDACTED]')
        ->and(json_encode($log->payload))->not->toContain('signature-palsu-rahasia');

    Log::shouldHaveReceived('warning')
        ->once()
        ->withArgs(function (string $message, array $context) use ($log): bool {
            return $message === 'Midtrans webhook invalid signature'
                && ($context['webhook_log_id'] ?? null) === $log->id
                && ($context['order_id'] ?? null) === 'ORD-TEST-001'
                && ! array_key_exists('signature_key', $context)
                && ! str_contains((string) json_encode($context), 'signature-palsu-rahasia');
        });
});

it('menolak webhook dengan field wajib yang tidak lengkap', function () {
    $response = $this->postJson('/api/webhooks/payment', [
        'order_id' => 'ORD-MISSING',
    ]);

    $response->assertStatus(422);
    $this->assertDatabaseHas('payment_webhook_logs', ['signature_valid' => false, 'processed' => false]);
});

it('mengembalikan 404 jika order_id webhook tidak ditemukan', function () {
    $payload = buildWebhookPayload('ORD-TIDAK-ADA', '20000.00');

    $this->postJson('/api/webhooks/payment', $payload)
        ->assertStatus(404);
});

it('menolak webhook jika gross_amount tidak sesuai dengan nominal pembayaran', function () {
    Queue::fake();
    [$order, $payment] = createOrderWithPendingPayment('ORD-AMT-001', 20000);

    $payload = buildWebhookPayload('ORD-AMT-001', '1000.00', 'settlement');

    $this->postJson('/api/webhooks/payment', $payload)
        ->assertStatus(422);

    expect($order->fresh()->status)->toBe('pending');
    expect($payment->fresh()->status)->toBe(PaymentStatus::PENDING);
    Queue::assertNothingPushed();
});

it('memproses webhook settlement dan dispatch job top up', function () {
    Queue::fake();
    [$order, $payment] = createOrderWithPendingPayment('ORD-TEST-001', 20000);

    $payload = buildWebhookPayload('ORD-TEST-001', '20000.00', 'settlement');

    $this->postJson('/api/webhooks/payment', $payload)->assertStatus(200);

    expect($order->fresh()->status)->toBe('paid');
    expect($payment->fresh()->status)->toBe(PaymentStatus::PAID);
    expect($payment->fresh()->provider_status)->toBe('settlement');
    Queue::assertPushed(ProcessTopUp::class, 1);
});

it('memproses webhook capture dengan fraud_status accept dan dispatch job top up', function () {
    Queue::fake();
    [$order, $payment] = createOrderWithPendingPayment('ORD-CAP-ACCEPT', 20000);

    $payload = buildWebhookPayload('ORD-CAP-ACCEPT', '20000.00', 'capture', 'accept');

    $this->postJson('/api/webhooks/payment', $payload)->assertStatus(200);

    expect($order->fresh()->status)->toBe('paid');
    expect($payment->fresh()->status)->toBe(PaymentStatus::PAID);
    expect($payment->fresh()->provider_status)->toBe('capture');
    expect($payment->fresh()->fraud_status)->toBe('accept');
    Queue::assertPushed(ProcessTopUp::class, 1);
});

it('capture dengan fraud_status challenge tidak memicu top up fulfillment', function () {
    Queue::fake();
    [$order, $payment] = createOrderWithPendingPayment('ORD-CAP-CHAL', 20000);

    $payload = buildWebhookPayload('ORD-CAP-CHAL', '20000.00', 'capture', 'challenge');

    $this->postJson('/api/webhooks/payment', $payload)->assertStatus(200);

    expect($order->fresh()->status)->toBe('pending');
    expect($payment->fresh()->status)->toBe(PaymentStatus::CHALLENGED);
    expect($payment->fresh()->fraud_status)->toBe('challenge');
    Queue::assertNothingPushed();
});

it('capture dengan fraud_status deny menandai gagal dan tidak memicu fulfillment', function () {
    Queue::fake();
    [$order, $payment] = createOrderWithPendingPayment('ORD-CAP-DENY', 20000);

    $payload = buildWebhookPayload('ORD-CAP-DENY', '20000.00', 'capture', 'deny');

    $this->postJson('/api/webhooks/payment', $payload)->assertStatus(200);

    expect($order->fresh()->status)->toBe('failed');
    expect($payment->fresh()->status)->toBe(PaymentStatus::FAILED);
    Queue::assertNothingPushed();
});

it('notifikasi pending menjaga status pending tanpa memicu fulfillment', function () {
    Queue::fake();
    [$order, $payment] = createOrderWithPendingPayment('ORD-PEND-001', 20000);

    $payload = buildWebhookPayload('ORD-PEND-001', '20000.00', 'pending');

    $this->postJson('/api/webhooks/payment', $payload)->assertStatus(200);

    expect($order->fresh()->status)->toBe('pending');
    expect($payment->fresh()->status)->toBe(PaymentStatus::PENDING);
    Queue::assertNothingPushed();
});

it('notifikasi expire menandai order dan payment expired', function () {
    Queue::fake();
    [$order, $payment] = createOrderWithPendingPayment('ORD-EXP-001', 20000);

    $payload = buildWebhookPayload('ORD-EXP-001', '20000.00', 'expire');

    $this->postJson('/api/webhooks/payment', $payload)->assertStatus(200);

    expect($order->fresh()->status)->toBe('expired');
    expect($payment->fresh()->status)->toBe(PaymentStatus::EXPIRED);
    Queue::assertNothingPushed();
});

it('notifikasi cancel menandai order failed dan payment cancelled', function () {
    Queue::fake();
    [$order, $payment] = createOrderWithPendingPayment('ORD-CAN-001', 20000);

    $payload = buildWebhookPayload('ORD-CAN-001', '20000.00', 'cancel');

    $this->postJson('/api/webhooks/payment', $payload)->assertStatus(200);

    expect($order->fresh()->status)->toBe('failed');
    expect($payment->fresh()->status)->toBe(PaymentStatus::CANCELLED);
    Queue::assertNothingPushed();
});

it('notifikasi deny menandai order dan payment failed', function () {
    Queue::fake();
    [$order, $payment] = createOrderWithPendingPayment('ORD-DENY-001', 20000);

    $payload = buildWebhookPayload('ORD-DENY-001', '20000.00', 'deny');

    $this->postJson('/api/webhooks/payment', $payload)->assertStatus(200);

    expect($order->fresh()->status)->toBe('failed');
    expect($payment->fresh()->status)->toBe(PaymentStatus::FAILED);
    Queue::assertNothingPushed();
});

it('webhook yang sama dikirim dua kali tidak memproses ulang (idempotent)', function () {
    Queue::fake();
    [$order, $payment] = createOrderWithPendingPayment('ORD-TEST-002', 20000);

    $payload = buildWebhookPayload('ORD-TEST-002', '20000.00', 'settlement');

    $this->postJson('/api/webhooks/payment', $payload)->assertStatus(200);
    $firstPaidAt = $payment->fresh()->paid_at;

    $this->postJson('/api/webhooks/payment', $payload)->assertStatus(200);
    $secondPaidAt = $payment->fresh()->paid_at;

    expect($firstPaidAt->toDateTimeString())->toBe($secondPaidAt->toDateTimeString());
    Queue::assertPushed(ProcessTopUp::class, 1);
});

it('notifikasi capture accept berulang bersifat idempotent dan tidak dispatch job dua kali', function () {
    Queue::fake();
    [$order, $payment] = createOrderWithPendingPayment('ORD-CAP-DUP', 20000);

    $payload = buildWebhookPayload('ORD-CAP-DUP', '20000.00', 'capture', 'accept');

    $this->postJson('/api/webhooks/payment', $payload)->assertStatus(200);
    $this->postJson('/api/webhooks/payment', $payload)->assertStatus(200);

    Queue::assertPushed(ProcessTopUp::class, 1);
});

it('melindungi state terminal dari transisi mundur dan refund tidak memicu fulfillment', function () {
    Queue::fake();
    [$expiredOrder, $expiredPayment] = createOrderWithPendingPayment('ORD-TERM-001', 20000);
    $expiredOrder->update(['status' => 'expired']);
    $expiredPayment->update(['status' => PaymentStatus::EXPIRED, 'provider_status' => 'expire']);

    $settlementPayload = buildWebhookPayload('ORD-TERM-001', '20000.00', 'settlement');
    $this->postJson('/api/webhooks/payment', $settlementPayload)->assertStatus(200);

    expect($expiredPayment->fresh()->status)->toBe(PaymentStatus::EXPIRED);
    expect($expiredOrder->fresh()->status)->toBe('expired');
    Queue::assertNothingPushed();

    [$paidOrder, $paidPayment] = createOrderWithPendingPayment('ORD-REF-001', 20000);
    $paidOrder->update(['status' => 'success']);
    $paidPayment->update(['status' => PaymentStatus::PAID, 'provider_status' => 'settlement']);

    $refundPayload = buildWebhookPayload('ORD-REF-001', '20000.00', 'refund');
    $this->postJson('/api/webhooks/payment', $refundPayload)->assertStatus(200);

    expect($paidPayment->fresh()->status)->toBe(PaymentStatus::REFUNDED);
    Queue::assertNothingPushed();
});

it('webhook pending yang datang terlambat setelah payment paid tidak menurunkan status atau memicu fulfillment', function () {
    Queue::fake();
    [$order, $payment] = createOrderWithPendingPayment('ORD-LATE-PEND', 20000);
    $order->update(['status' => 'paid']);
    $payment->update([
        'status' => PaymentStatus::PAID,
        'provider_status' => 'settlement',
        'paid_at' => now(),
    ]);

    $latePendingPayload = buildWebhookPayload('ORD-LATE-PEND', '20000.00', 'pending');

    $this->postJson('/api/webhooks/payment', $latePendingPayload)
        ->assertStatus(200);

    expect($payment->fresh()->status)->toBe(PaymentStatus::PAID);
    expect($payment->fresh()->provider_status)->toBe('settlement');
    expect($order->fresh()->status)->toBe('paid');
    Queue::assertNothingPushed();
});

it('menerima webhook dengan currency IDR dan memproses pembayaran', function () {
    Queue::fake();
    [$order, $payment] = createOrderWithPendingPayment('ORD-CUR-IDR', 20000);

    $payload = buildWebhookPayload('ORD-CUR-IDR', '20000.00', 'settlement');
    $payload['currency'] = ' idr ';

    $this->postJson('/api/webhooks/payment', $payload)
        ->assertStatus(200);

    expect($payment->fresh()->status)->toBe(PaymentStatus::PAID);
    expect($order->fresh()->status)->toBe('paid');
    Queue::assertPushed(ProcessTopUp::class, 1);
});

it('menolak webhook dengan currency selain IDR tanpa mengubah status atau dispatch job', function () {
    Queue::fake();
    [$order, $payment] = createOrderWithPendingPayment('ORD-CUR-USD', 20000);

    $payload = buildWebhookPayload('ORD-CUR-USD', '20000.00', 'settlement');
    $payload['currency'] = 'USD';

    $this->postJson('/api/webhooks/payment', $payload)
        ->assertStatus(422)
        ->assertJsonPath('message', 'Invalid transaction currency.');

    expect($payment->fresh()->status)->toBe(PaymentStatus::PENDING);
    expect($order->fresh()->status)->toBe('pending');
    $this->assertDatabaseHas('payment_webhook_logs', [
        'signature_valid' => true,
        'processed' => false,
    ]);
    Queue::assertNothingPushed();
});

it('menolak webhook dengan currency kosong atau tidak valid tanpa mengubah status atau dispatch job', function (mixed $invalidCurrency) {
    Queue::fake();
    [$order, $payment] = createOrderWithPendingPayment('ORD-CUR-BAD', 20000);

    $payload = buildWebhookPayload('ORD-CUR-BAD', '20000.00', 'settlement');
    $payload['currency'] = $invalidCurrency;

    $this->postJson('/api/webhooks/payment', $payload)
        ->assertStatus(422)
        ->assertJsonPath('message', 'Invalid transaction currency.');

    expect($payment->fresh()->status)->toBe(PaymentStatus::PENDING);
    expect($order->fresh()->status)->toBe('pending');
    Queue::assertNothingPushed();
})->with([
    'empty string' => [''],
    'whitespace only' => ['   '],
    'null value' => [null],
    'non-string numeric' => [123],
]);

it('applyStatusPayload mengunci Order sebelum Payment sesuai urutan locking global', function () {
    Queue::fake();
    [$order, $payment] = createOrderWithPendingPayment('ORD-LOCK-ORDER-1', 25000);

    $payload = buildWebhookPayload('ORD-LOCK-ORDER-1', '25000.00', 'settlement');
    $log = PaymentWebhookLog::create([
        'source' => 'midtrans',
        'payload' => $payload,
        'signature_valid' => true,
        'processed' => false,
    ]);

    $baselineTxLevel = DB::transactionLevel();
    $lockedTablesOrder = [];

    DB::listen(function ($query) use ($baselineTxLevel, &$lockedTablesOrder): void {
        if ($query->connection->transactionLevel() <= $baselineTxLevel) {
            return;
        }

        $sql = strtolower($query->sql);
        if (! str_starts_with(ltrim($sql), 'select ')) {
            return;
        }

        if (str_contains($sql, 'from "orders"') || str_contains($sql, 'from orders')) {
            $lockedTablesOrder[] = ['table' => 'orders', 'sql' => $sql];
        } elseif (str_contains($sql, 'from "payments"') || str_contains($sql, 'from payments')) {
            $lockedTablesOrder[] = ['table' => 'payments', 'sql' => $sql];
        }
    });

    $result = app(PaymentWebhookService::class)->applyStatusPayload($payload, $log);

    expect($result['outcome'])->toBe('processed')
        ->and($payment->fresh()->status)->toBe(PaymentStatus::PAID)
        ->and($order->fresh()->status)->toBe('paid')
        ->and(count($lockedTablesOrder))->toBeGreaterThanOrEqual(2)
        ->and($lockedTablesOrder[0]['table'])->toBe('orders')
        ->and($lockedTablesOrder[1]['table'])->toBe('payments');

    if (DB::getDriverName() === 'pgsql') {
        $forUpdateTables = array_values(array_map(
            fn (array $entry): string => $entry['table'],
            array_filter(
                $lockedTablesOrder,
                fn (array $entry): bool => str_contains($entry['sql'], 'for update')
            )
        ));

        expect($forUpdateTables)->toBe(['orders', 'payments']);
    }

    Queue::assertPushed(ProcessTopUp::class, 1);
});

it('menghentikan pemrosesan webhook tanpa mutasi status apabila relasi order atau midtrans_order_id berubah sebelum lock', function () {
    Queue::fake();
    [$orderA, $paymentA] = createOrderWithPendingPayment('ORD-REL-RACE-A', 20000);
    [$orderB, $paymentB] = createOrderWithPendingPayment('ORD-REL-RACE-B', 20000);
    $paymentB->update(['status' => PaymentStatus::EXPIRED, 'provider_status' => 'expire']);

    $payloadA = buildWebhookPayload('ORD-REL-RACE-A', '20000.00', 'settlement');
    $logA = PaymentWebhookLog::create([
        'source' => 'midtrans',
        'payload' => $payloadA,
        'signature_valid' => true,
        'processed' => false,
    ]);

    $baselineTxLevel = DB::transactionLevel();
    $mutatedMidtransOrderId = false;

    DB::listen(function ($query) use ($baselineTxLevel, $paymentA, &$mutatedMidtransOrderId): void {
        if ($mutatedMidtransOrderId || $query->connection->transactionLevel() <= $baselineTxLevel) {
            return;
        }

        $sql = strtolower($query->sql);
        if (str_starts_with(ltrim($sql), 'select ') && (str_contains($sql, 'from "orders"') || str_contains($sql, 'from orders'))) {
            $mutatedMidtransOrderId = true;
            DB::table('payments')
                ->where('id', $paymentA->id)
                ->update(['midtrans_order_id' => 'ORD-REL-RACE-MODIFIED']);
        }
    });

    $resultA = app(PaymentWebhookService::class)->applyStatusPayload($payloadA, $logA);

    expect($mutatedMidtransOrderId)->toBeTrue()
        ->and($resultA['outcome'])->toBe('order_id_mismatch')
        ->and($orderA->fresh()->status)->toBe('pending')
        ->and($paymentA->fresh()->status)->toBe(PaymentStatus::PENDING)
        ->and($logA->fresh()->processed)->toBeFalse();

    [$orderC, $paymentC] = createOrderWithPendingPayment('ORD-REL-RACE-C', 20000);
    $payloadC = buildWebhookPayload('ORD-REL-RACE-C', '20000.00', 'settlement');
    $logC = PaymentWebhookLog::create([
        'source' => 'midtrans',
        'payload' => $payloadC,
        'signature_valid' => true,
        'processed' => false,
    ]);

    $mutatedOrderId = false;

    DB::listen(function ($query) use ($baselineTxLevel, $paymentC, $orderB, &$mutatedOrderId): void {
        if ($mutatedOrderId || $query->connection->transactionLevel() <= $baselineTxLevel) {
            return;
        }

        $sql = strtolower($query->sql);
        if (str_starts_with(ltrim($sql), 'select ') && (str_contains($sql, 'from "orders"') || str_contains($sql, 'from orders'))) {
            $mutatedOrderId = true;
            DB::table('payments')
                ->where('id', $paymentC->id)
                ->update([
                    'order_id' => $orderB->id,
                    'attempt_number' => 99,
                ]);
        }
    });

    $resultC = app(PaymentWebhookService::class)->applyStatusPayload($payloadC, $logC);

    expect($mutatedOrderId)->toBeTrue()
        ->and($resultC['outcome'])->toBe('order_id_mismatch')
        ->and($orderC->fresh()->status)->toBe('pending')
        ->and($orderB->fresh()->status)->toBe('pending')
        ->and($paymentC->fresh()->status)->toBe(PaymentStatus::PENDING)
        ->and($logC->fresh()->processed)->toBeFalse();

    Queue::assertNothingPushed();
});

it('refund pada order paid yang belum diproses menyinkronkan status order menjadi failed dan bersifat idempotent', function () {
    Queue::fake();
    [$order, $payment] = createOrderWithPendingPayment('ORD-REF-PRE-1', 25000);
    $order->update(['status' => 'paid']);
    $payment->update([
        'status' => PaymentStatus::PAID,
        'provider_status' => 'settlement',
        'paid_at' => now()->subMinutes(3),
    ]);

    $refundPayload = buildWebhookPayload('ORD-REF-PRE-1', '25000.00', 'refund');

    $this->postJson('/api/webhooks/payment', $refundPayload)->assertStatus(200);
    $this->postJson('/api/webhooks/payment', $refundPayload)->assertStatus(200);

    expect($payment->fresh()->status)->toBe(PaymentStatus::REFUNDED)
        ->and($order->fresh()->status)->toBe('failed');

    // Queued ProcessTopUp arriving afterward must NOT invoke provider
    $provider = Mockery::mock(TopUpProviderInterface::class);
    $provider->shouldNotReceive('process');
    app()->instance(TopUpProviderInterface::class, $provider);

    (new ProcessTopUp($order->fresh()))->handle($provider);

    expect($order->fresh()->status)->toBe('failed')
        ->and(TopUpTransaction::where('order_id', $order->id)->exists())->toBeFalse();

    Queue::assertPushed(ProcessTopUp::class, 0);
});

it('refund pada order processing dan order success menjaga histori fulfillment serta menandai manual review', function () {
    Queue::fake();

    // Case 1: processing with in_flight TopUpTransaction
    [$processingOrder, $processingPayment] = createOrderWithPendingPayment('ORD-REF-PROC-1', 30000);
    $processingOrder->update(['status' => 'processing']);
    $processingPayment->update([
        'status' => PaymentStatus::PAID,
        'provider_status' => 'settlement',
        'paid_at' => now()->subMinutes(2),
    ]);
    $inFlightTx = TopUpTransaction::create([
        'order_id' => $processingOrder->id,
        'provider' => 'mock',
        'idempotency_key' => "TOPUP-{$processingOrder->order_number}",
        'status' => 'in_flight',
        'request_payload' => ['idempotency_key' => "TOPUP-{$processingOrder->order_number}"],
        'attempt_count' => 1,
        'submitted_at' => now()->subSeconds(20),
        'reconciliation_required' => false,
    ]);

    $procPayload = buildWebhookPayload('ORD-REF-PROC-1', '30000.00', 'refund');
    $procLog = PaymentWebhookLog::create([
        'source' => 'midtrans',
        'payload' => $procPayload,
        'signature_valid' => true,
        'processed' => false,
    ]);

    $procResult = app(PaymentWebhookService::class)->applyStatusPayload($procPayload, $procLog);

    expect($procResult['outcome'])->toBe('refund_requires_review')
        ->and($processingPayment->fresh()->status)->toBe(PaymentStatus::REFUNDED)
        ->and($processingOrder->fresh()->status)->toBe('processing')
        ->and($inFlightTx->fresh()->status)->toBe('in_flight')
        ->and($inFlightTx->fresh()->reconciliation_required)->toBeTrue()
        ->and($inFlightTx->fresh()->attempt_count)->toBe(1)
        ->and($inFlightTx->fresh()->request_payload['idempotency_key'])->toBe("TOPUP-{$processingOrder->order_number}");

    // Duplicate refund must remain idempotent
    $dupResult = app(PaymentWebhookService::class)->applyStatusPayload($procPayload, $procLog);
    expect($dupResult['outcome'])->toBe('duplicate');

    // Case 2: success with completed TopUpTransaction
    [$successOrder, $successPayment] = createOrderWithPendingPayment('ORD-REF-SUC-1', 30000);
    $successOrder->update(['status' => 'success']);
    $successPayment->update([
        'status' => PaymentStatus::PAID,
        'provider_status' => 'settlement',
        'paid_at' => now()->subMinutes(5),
    ]);
    $successTx = TopUpTransaction::create([
        'order_id' => $successOrder->id,
        'provider' => 'mock',
        'provider_reference_id' => 'MOCK-DONE-1',
        'idempotency_key' => "TOPUP-{$successOrder->order_number}",
        'status' => 'success',
        'response_payload' => ['message' => 'Top up berhasil diproses.'],
        'attempt_count' => 1,
        'submitted_at' => now()->subMinutes(4),
        'reconciliation_required' => false,
    ]);

    $sucPayload = buildWebhookPayload('ORD-REF-SUC-1', '30000.00', 'refund');
    $sucLog = PaymentWebhookLog::create([
        'source' => 'midtrans',
        'payload' => $sucPayload,
        'signature_valid' => true,
        'processed' => false,
    ]);

    $sucResult = app(PaymentWebhookService::class)->applyStatusPayload($sucPayload, $sucLog);

    expect($sucResult['outcome'])->toBe('refund_requires_review')
        ->and($successPayment->fresh()->status)->toBe(PaymentStatus::REFUNDED)
        ->and($successOrder->fresh()->status)->toBe('success')
        ->and($successTx->fresh()->status)->toBe('success')
        ->and($successTx->fresh()->provider_reference_id)->toBe('MOCK-DONE-1')
        ->and($successTx->fresh()->reconciliation_required)->toBeFalse();

    Queue::assertNothingPushed();
});

it('mengembalikan HTTP 422 pada reference_mismatch dan order_id_mismatch tanpa mengubah status maupun menandai log processed', function () {
    Queue::fake();

    // Case 1: reference_mismatch via HTTP webhook endpoint
    [$refOrder, $refPayment] = createOrderWithPendingPayment('ORD-HTTP-REF-MM', 25000);
    $refPayment->update(['midtrans_transaction_id' => 'tx-original-001']);

    $refPayload = buildWebhookPayload('ORD-HTTP-REF-MM', '25000.00', 'settlement');
    $refPayload['transaction_id'] = 'tx-mismatched-999';

    $this->postJson('/api/webhooks/payment', $refPayload)
        ->assertStatus(422)
        ->assertJsonPath('message', 'Transaction reference mismatch.');

    expect($refPayment->fresh()->status)->toBe(PaymentStatus::PENDING)
        ->and($refOrder->fresh()->status)->toBe('pending')
        ->and(PaymentWebhookLog::latest('id')->first()->processed)->toBeFalse();

    // Case 2: order_id_mismatch via HTTP webhook endpoint when payment-order relation changes before lock
    [$relOrder, $relPayment] = createOrderWithPendingPayment('ORD-HTTP-ORD-MM', 25000);
    $relPayload = buildWebhookPayload('ORD-HTTP-ORD-MM', '25000.00', 'settlement');

    $baselineTxLevel = DB::transactionLevel();
    $mutated = false;

    DB::listen(function ($query) use ($baselineTxLevel, $relPayment, &$mutated): void {
        if ($mutated || $query->connection->transactionLevel() <= $baselineTxLevel) {
            return;
        }

        $sql = strtolower($query->sql);
        if (str_starts_with(ltrim($sql), 'select ') && (str_contains($sql, 'from "orders"') || str_contains($sql, 'from orders'))) {
            $mutated = true;
            DB::table('payments')
                ->where('id', $relPayment->id)
                ->update(['midtrans_order_id' => 'ORD-HTTP-ORD-MUTATED']);
        }
    });

    $this->postJson('/api/webhooks/payment', $relPayload)
        ->assertStatus(422)
        ->assertJsonPath('message', 'Order identity mismatch.');

    expect($mutated)->toBeTrue()
        ->and($relPayment->fresh()->status)->toBe(PaymentStatus::PENDING)
        ->and($relOrder->fresh()->status)->toBe('pending')
        ->and(PaymentWebhookLog::latest('id')->first()->processed)->toBeFalse();

    Queue::assertNothingPushed();
});

it('tetap mengembalikan HTTP 200 untuk duplicate, invalid_transition, late_settlement_requires_review, dan refund_requires_review', function () {
    Queue::fake();

    // 1. duplicate
    [$dupOrder, $dupPayment] = createOrderWithPendingPayment('ORD-HTTP-200-DUP', 20000);
    $dupOrder->update(['status' => 'paid']);
    $dupPayment->update(['status' => PaymentStatus::PAID, 'provider_status' => 'settlement']);
    $this->postJson('/api/webhooks/payment', buildWebhookPayload('ORD-HTTP-200-DUP', '20000.00', 'settlement'))
        ->assertStatus(200);

    // 2. invalid_transition (late pending on PAID payment)
    $this->postJson('/api/webhooks/payment', buildWebhookPayload('ORD-HTTP-200-DUP', '20000.00', 'pending'))
        ->assertStatus(200);

    // 3. late_settlement_requires_review (settlement on EXPIRED payment)
    [$lateOrder, $latePayment] = createOrderWithPendingPayment('ORD-HTTP-200-LATE', 20000);
    $lateOrder->update(['status' => 'expired']);
    $latePayment->update(['status' => PaymentStatus::EXPIRED, 'provider_status' => 'expire']);
    $this->postJson('/api/webhooks/payment', buildWebhookPayload('ORD-HTTP-200-LATE', '20000.00', 'settlement'))
        ->assertStatus(200);

    // 4. refund_requires_review (refund on processing order)
    [$revOrder, $revPayment] = createOrderWithPendingPayment('ORD-HTTP-200-REV', 20000);
    $revOrder->update(['status' => 'processing']);
    $revPayment->update(['status' => PaymentStatus::PAID, 'provider_status' => 'settlement']);
    $this->postJson('/api/webhooks/payment', buildWebhookPayload('ORD-HTTP-200-REV', '20000.00', 'refund'))
        ->assertStatus(200);

    Queue::assertNothingPushed();
});

it('webhook pending menyinkronkan metadata pada payment snap_uncertain dan requesting_snap tanpa menimpa metadata valid', function (string $initialProviderStatus) {
    Queue::fake();
    [$order, $payment] = createOrderWithPendingPayment("ORD-PEND-SYNC-{$initialProviderStatus}", 30000);
    $payment->update([
        'provider_status' => $initialProviderStatus,
        'midtrans_transaction_id' => null,
        'payment_method' => null,
    ]);

    $firstPayload = buildWebhookPayload($order->order_number, '30000.00', 'pending');
    $firstPayload['transaction_id'] = 'tx-pending-sync-001';
    $firstPayload['payment_type'] = 'qris';

    $this->postJson('/api/webhooks/payment', $firstPayload)->assertStatus(200);

    $freshPayment = $payment->fresh();
    expect($freshPayment->status)->toBe(PaymentStatus::PENDING)
        ->and($freshPayment->provider_status)->toBe('pending')
        ->and($freshPayment->midtrans_transaction_id)->toBe('tx-pending-sync-001')
        ->and($freshPayment->payment_method)->toBe('qris')
        ->and($order->fresh()->status)->toBe('pending');

    // Duplicate pending webhook with empty/null payment_type and missing transaction_id must not overwrite valid metadata
    $repeatPayload = buildWebhookPayload($order->order_number, '30000.00', 'pending');
    unset($repeatPayload['transaction_id']);
    $repeatPayload['payment_type'] = '';

    $this->postJson('/api/webhooks/payment', $repeatPayload)->assertStatus(200);

    $afterRepeat = $payment->fresh();
    expect($afterRepeat->status)->toBe(PaymentStatus::PENDING)
        ->and($afterRepeat->provider_status)->toBe('pending')
        ->and($afterRepeat->midtrans_transaction_id)->toBe('tx-pending-sync-001')
        ->and($afterRepeat->payment_method)->toBe('qris')
        ->and($order->fresh()->status)->toBe('pending');

    Queue::assertNothingPushed();
})->with([
    'snap_uncertain' => ['snap_uncertain'],
    'requesting_snap' => ['requesting_snap'],
]);

it('settlement ulang pada payment PAID dengan order expired atau failed mengembalikan late_settlement_requires_review tanpa mutasi atau dispatch job', function (string $orderStatus) {
    Queue::fake();
    [$order, $payment] = createOrderWithPendingPayment("ORD-PAID-LATE-{$orderStatus}", 35000);
    $order->update(['status' => $orderStatus]);
    $payment->update([
        'status' => PaymentStatus::PAID,
        'provider_status' => 'settlement',
        'midtrans_transaction_id' => 'tx-paid-late-001',
        'paid_at' => now()->subMinutes(10),
    ]);

    $topUpTx = TopUpTransaction::create([
        'order_id' => $order->id,
        'provider' => 'mock',
        'idempotency_key' => "TOPUP-{$order->order_number}",
        'status' => 'failed',
        'attempt_count' => 1,
        'submitted_at' => now()->subMinutes(9),
        'reconciliation_required' => true,
    ]);

    $payload = buildWebhookPayload($order->order_number, '35000.00', 'settlement');
    $payload['transaction_id'] = 'tx-paid-late-001';

    $log = PaymentWebhookLog::create([
        'source' => 'midtrans',
        'payload' => $payload,
        'signature_valid' => true,
        'processed' => false,
    ]);

    $result = app(PaymentWebhookService::class)->applyStatusPayload($payload, $log);
    expect($result['outcome'])->toBe('late_settlement_requires_review');

    // HTTP webhook endpoint still acknowledges safely with 200 without creating jobs or clearing flags
    $this->postJson('/api/webhooks/payment', $payload)->assertStatus(200);

    expect($payment->fresh()->status)->toBe(PaymentStatus::PAID)
        ->and($order->fresh()->status)->toBe($orderStatus)
        ->and($topUpTx->fresh()->reconciliation_required)->toBeTrue()
        ->and($log->fresh()->processed)->toBeTrue();

    Queue::assertNothingPushed();
})->with([
    'expired order' => ['expired'],
    'failed order' => ['failed'],
]);

it('settlement ulang pada payment PAID dengan order paid, processing, atau success tetap menghasilkan duplicate secara idempotent', function (string $orderStatus) {
    Queue::fake();
    [$order, $payment] = createOrderWithPendingPayment("ORD-PAID-SYNC-{$orderStatus}", 35000);
    $order->update(['status' => $orderStatus]);
    $payment->update([
        'status' => PaymentStatus::PAID,
        'provider_status' => 'settlement',
        'midtrans_transaction_id' => 'tx-paid-sync-001',
        'paid_at' => now()->subMinutes(5),
    ]);

    $payload = buildWebhookPayload($order->order_number, '35000.00', 'settlement');
    $payload['transaction_id'] = 'tx-paid-sync-001';

    $log = PaymentWebhookLog::create([
        'source' => 'midtrans',
        'payload' => $payload,
        'signature_valid' => true,
        'processed' => false,
    ]);

    $result = app(PaymentWebhookService::class)->applyStatusPayload($payload, $log);

    expect($result['outcome'])->toBe('duplicate')
        ->and($payment->fresh()->status)->toBe(PaymentStatus::PAID)
        ->and($order->fresh()->status)->toBe($orderStatus)
        ->and($log->fresh()->processed)->toBeTrue();

    Queue::assertNothingPushed();
})->with([
    'paid order' => ['paid'],
    'processing order' => ['processing'],
    'success order' => ['success'],
]);

it('menolak payload webhook dengan tipe non-string atau non-numeric dengan HTTP 422 tanpa HTTP 500 atau mutasi status', function (string $field, mixed $invalidValue) {
    Queue::fake();
    [$order, $payment] = createOrderWithPendingPayment('ORD-TYPE-GUARD-1', 25000);

    $payload = buildWebhookPayload($order->order_number, '25000.00', 'settlement');
    $payload[$field] = $invalidValue;

    $this->postJson('/api/webhooks/payment', $payload)
        ->assertStatus(422)
        ->assertJsonPath('message', 'Missing or invalid webhook payload fields.');

    expect($payment->fresh()->status)->toBe(PaymentStatus::PENDING)
        ->and($order->fresh()->status)->toBe('pending')
        ->and(PaymentWebhookLog::latest('id')->first()->signature_valid)->toBeFalse()
        ->and(PaymentWebhookLog::latest('id')->first()->processed)->toBeFalse();

    // Valid payload afterward must still succeed cleanly
    $validPayload = buildWebhookPayload($order->order_number, '25000.00', 'settlement');
    $this->postJson('/api/webhooks/payment', $validPayload)->assertStatus(200);
    expect($payment->fresh()->status)->toBe(PaymentStatus::PAID);
})->with([
    'order_id array' => ['order_id', ['ORD-TYPE-GUARD-1']],
    'order_id whitespace' => ['order_id', '   '],
    'order_id boolean' => ['order_id', true],
    'status_code array' => ['status_code', ['200']],
    'status_code object map' => ['status_code', ['code' => '200']],
    'status_code empty string' => ['status_code', ''],
    'signature_key array' => ['signature_key', ['sig']],
    'signature_key whitespace' => ['signature_key', '   '],
    'transaction_status array' => ['transaction_status', ['settlement']],
    'transaction_status empty string' => ['transaction_status', ''],
    'gross_amount array' => ['gross_amount', ['25000.00']],
    'gross_amount object map' => ['gross_amount', ['amount' => '25000.00']],
    'gross_amount boolean true' => ['gross_amount', true],
    'gross_amount boolean false' => ['gross_amount', false],
    'gross_amount negative' => ['gross_amount', '-25000.00'],
    'gross_amount scientific' => ['gross_amount', '2.5e4'],
]);

it('webhook valid menyamarkan signature_key pada log DB tanpa mengganggu verifikasi maupun pemrosesan', function () {
    Queue::fake();
    Log::spy();
    [$order, $payment] = createOrderWithPendingPayment('ORD-SIG-SAN-001', 25000);

    $payload = buildWebhookPayload($order->order_number, '25000.00', 'settlement');
    $rawSignature = $payload['signature_key'];

    $this->postJson('/api/webhooks/payment', $payload)->assertStatus(200);

    $log = PaymentWebhookLog::latest('id')->first();
    expect($log)->not->toBeNull()
        ->and($log->signature_valid)->toBeTrue()
        ->and($log->processed)->toBeTrue()
        ->and($log->payload['signature_key'] ?? null)->toBe('[REDACTED]')
        ->and($log->payload['order_id'] ?? null)->toBe($order->order_number)
        ->and(json_encode($log->payload))->not->toContain($rawSignature);

    expect($payment->fresh()->status)->toBe(PaymentStatus::PAID)
        ->and($order->fresh()->status)->toBe('paid');

    Queue::assertPushed(ProcessTopUp::class, 1);
    Log::shouldNotHaveReceived('warning');
});

it('webhook menolak request dengan HTTP 403 bila Midtrans is_production true atau Server Key merupakan Client Key yang salah tempat', function () {
    Queue::fake();
    $originalKey = config('services.midtrans.server_key');
    $originalIsProd = config('services.midtrans.is_production');

    try {
        [$order, $payment] = createOrderWithPendingPayment('ORD-WH-PROD-GUARD', 25000);

        config([
            'services.midtrans.server_key' => 'Mid-server-sandbox-demo-123',
            'services.midtrans.is_production' => true,
        ]);
        $payload = buildWebhookPayload($order->order_number, '25000.00', 'settlement');
        $this->postJson('/api/webhooks/payment', $payload)->assertStatus(403);

        config([
            'services.midtrans.server_key' => 'Mid-client-misplaced-secret-999',
            'services.midtrans.is_production' => false,
        ]);
        $misplacedPayload = buildWebhookPayload($order->order_number, '25000.00', 'settlement');
        $this->postJson('/api/webhooks/payment', $misplacedPayload)->assertStatus(403);

        expect($payment->fresh()->status)->toBe(PaymentStatus::PENDING)
            ->and($order->fresh()->status)->toBe('pending');
        Queue::assertNothingPushed();
    } finally {
        config([
            'services.midtrans.server_key' => $originalKey,
            'services.midtrans.is_production' => $originalIsProd,
        ]);
    }
});

it('webhook mendukung legacy fallback ke Server Key saat MIDTRANS_SIGNATURE_KEY kosong dan menolak jika Server Key tidak valid', function () {
    Queue::fake();
    $originalKey = config('services.midtrans.server_key');
    $originalSigKey = config('services.midtrans.signature_key');
    $originalIsProd = config('services.midtrans.is_production');

    try {
        [$order, $payment] = createOrderWithPendingPayment('ORD-WH-LEGACY-FB', 25000);

        config([
            'services.midtrans.server_key' => 'SB-Mid-server-legacy-001',
            'services.midtrans.signature_key' => '',
            'services.midtrans.is_production' => false,
        ]);

        $payload = buildWebhookPayload($order->order_number, '25000.00', 'settlement');
        $this->postJson('/api/webhooks/payment', $payload)->assertStatus(200);

        expect($payment->fresh()->status)->toBe(PaymentStatus::PAID)
            ->and($order->fresh()->status)->toBe('paid');
        Queue::assertPushed(ProcessTopUp::class, 1);

        // Fallback must fail with 403 when both signature_key is empty and server_key is empty/invalid
        [$order2, $payment2] = createOrderWithPendingPayment('ORD-WH-EMPTY-BOTH', 25000);
        config([
            'services.midtrans.server_key' => '',
            'services.midtrans.signature_key' => '',
        ]);
        $invalidPayload = [
            'order_id' => $order2->order_number,
            'status_code' => '200',
            'gross_amount' => '25000.00',
            'transaction_status' => 'settlement',
            'signature_key' => hash('sha512', $order2->order_number.'20025000.00'),
        ];
        $this->postJson('/api/webhooks/payment', $invalidPayload)->assertStatus(403);
        expect($payment2->fresh()->status)->toBe(PaymentStatus::PENDING);
    } finally {
        config([
            'services.midtrans.server_key' => $originalKey,
            'services.midtrans.signature_key' => $originalSigKey,
            'services.midtrans.is_production' => $originalIsProd,
        ]);
    }
});

it('webhook memverifikasi signature dengan MIDTRANS_SIGNATURE_KEY terpisah (opaque) serta menolak secret salah atau production mode', function () {
    Queue::fake();
    $originalKey = config('services.midtrans.server_key');
    $originalSigKey = config('services.midtrans.signature_key');
    $originalIsProd = config('services.midtrans.is_production');

    try {
        $serverKey = 'SB-Mid-server-api-only-001';
        $separateSignatureSecret = 'opaque-sandbox-webhook-secret-xyz';

        config([
            'services.midtrans.server_key' => $serverKey,
            'services.midtrans.signature_key' => $separateSignatureSecret,
            'services.midtrans.is_production' => false,
        ]);

        [$order, $payment] = createOrderWithPendingPayment('ORD-WH-SEP-SECRET', 30000);

        // Signing with wrong secret (including server_key when signature_key is set) must return 403
        $wrongPayload = buildWebhookPayload($order->order_number, '30000.00', 'settlement');
        $this->postJson('/api/webhooks/payment', $wrongPayload)->assertStatus(403);
        expect($payment->fresh()->status)->toBe(PaymentStatus::PENDING);

        // Signing with separate opaque Signature Secret Key must succeed (SHA-512 + hash_equals)
        $validPayload = $wrongPayload;
        $validPayload['signature_key'] = hash(
            'sha512',
            $order->order_number.'200'.'30000.00'.$separateSignatureSecret
        );

        $this->postJson('/api/webhooks/payment', $validPayload)->assertStatus(200);
        expect($payment->fresh()->status)->toBe(PaymentStatus::PAID)
            ->and($order->fresh()->status)->toBe('paid');
        Queue::assertPushed(ProcessTopUp::class, 1);

        // Production mode must still be rejected even when separate signature_key is provided
        [$orderProd, $paymentProd] = createOrderWithPendingPayment('ORD-WH-SEP-PROD', 30000);
        config(['services.midtrans.is_production' => true]);
        $prodPayload = $validPayload;
        $prodPayload['order_id'] = $orderProd->order_number;
        $prodPayload['signature_key'] = hash(
            'sha512',
            $orderProd->order_number.'200'.'30000.00'.$separateSignatureSecret
        );
        $this->postJson('/api/webhooks/payment', $prodPayload)->assertStatus(403);
        expect($paymentProd->fresh()->status)->toBe(PaymentStatus::PENDING);
    } finally {
        config([
            'services.midtrans.server_key' => $originalKey,
            'services.midtrans.signature_key' => $originalSigKey,
            'services.midtrans.is_production' => $originalIsProd,
        ]);
    }
});
