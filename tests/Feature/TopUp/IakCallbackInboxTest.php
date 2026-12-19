<?php

use App\Enums\PaymentStatus;
use App\Models\Game;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\TopUpCallbackLog;
use App\Models\TopUpTransaction;
use App\Models\User;
use Illuminate\Support\Facades\Queue;

function enableValidIakCallbackConfig(): void
{
    config([
        'services.iak.is_production' => false,
        'services.iak.username' => '081234567890',
        'services.iak.api_key' => 'sandbox-secret-key-xyz',
        'services.iak.callback.enabled' => true,
        'services.iak.callback.allowed_ips' => ['13.250.70.112'],
    ]);
}

function createCallbackFixture(
    string $orderNumber = 'ORD-CB-001',
    string $orderStatus = 'processing',
    PaymentStatus $paymentStatus = PaymentStatus::PAID,
    string $txStatus = 'reconciling',
    string $provider = 'iak',
    ?string $providerRef = '3482',
    bool $withSnapshot = true,
): array {
    $user = User::factory()->create();
    $game = Game::factory()->create(['slug' => 'cb-game-'.uniqid(), 'requires_server_id' => false]);
    $product = Product::factory()->create(['game_id' => $game->id, 'price' => 20000]);

    $order = Order::create([
        'order_number' => $orderNumber,
        'user_id' => $user->id,
        'product_id' => $product->id,
        'game_account_id' => '12345678',
        'product_name_snapshot' => $product->name,
        'price_snapshot' => 20000,
        'status' => $orderStatus,
    ]);

    $payment = Payment::create([
        'order_id' => $order->id,
        'attempt_number' => 1,
        'midtrans_order_id' => $orderNumber,
        'amount' => 20000,
        'status' => $paymentStatus,
        'provider_status' => $paymentStatus === PaymentStatus::PAID ? 'settlement' : $paymentStatus->value,
        'paid_at' => now()->subMinutes(5),
    ]);

    $refId = "TOPUP-{$orderNumber}";
    $requestPayload = $withSnapshot
        ? [
            'ref_id' => $refId,
            'product_code' => 'ML_86_SB',
            'customer_id' => '12345678',
        ]
        : [
            'idempotency_key' => $refId,
            'order_number' => $orderNumber,
        ];

    $transaction = TopUpTransaction::create([
        'order_id' => $order->id,
        'provider' => $provider,
        'provider_reference_id' => $providerRef,
        'idempotency_key' => $refId,
        'status' => $txStatus,
        'request_payload' => $requestPayload,
        'attempt_count' => 1,
        'submitted_at' => now()->subMinute(),
        'reconciliation_required' => true,
    ]);

    return [$order, $payment, $transaction, $refId];
}

function buildIakCallbackPayload(string $refId, array $dataOverrides = [], ?string $signOverride = null): array
{
    $data = array_merge([
        'ref_id' => $refId,
        'tr_id' => 3482,
        'product_code' => 'ML_86_SB',
        'customer_id' => '12345678',
        'status' => 1,
        'rc' => '00',
        'message' => 'SUCCESS',
        'price' => 16500,
        'balance' => 999999,
        'sn' => 'SECRET-SN-PIN-12345',
    ], $dataOverrides);

    return [
        'data' => $data,
        'sign' => $signOverride ?? md5('081234567890'.'sandbox-secret-key-xyz'.$data['ref_id']),
    ];
}

function postIakCallback(array $payload, string $remoteIp = '13.250.70.112')
{
    return test()->withServerVariables(['REMOTE_ADDR' => $remoteIp])
        ->postJson('/api/webhooks/topup/iak', $payload);
}

it('rejects callback when disabled, in production mode, or from unauthorized/missing source IP', function () {
    [, , , $refId] = createCallbackFixture();
    $payload = buildIakCallbackPayload($refId);

    // Disabled by default
    postIakCallback($payload)->assertForbidden();

    // Production flag enabled
    enableValidIakCallbackConfig();
    config(['services.iak.is_production' => true]);
    postIakCallback($payload)->assertForbidden();

    // APP_ENV=production
    $originalEnv = app()->environment();
    app()->detectEnvironment(fn () => 'production');
    config(['services.iak.is_production' => false, 'app.env' => 'production']);
    try {
        postIakCallback($payload)->assertForbidden();
    } finally {
        app()->detectEnvironment(fn () => $originalEnv);
        config(['app.env' => 'testing']);
    }

    // Empty allowlist
    enableValidIakCallbackConfig();
    config(['services.iak.callback.allowed_ips' => []]);
    postIakCallback($payload)->assertForbidden();

    // Unauthorized IP
    enableValidIakCallbackConfig();
    postIakCallback($payload, '203.0.113.99')->assertForbidden();

    expect(TopUpCallbackLog::count())->toBe(0);
});

it('rejects oversized body, malformed JSON, missing fields, and invalid signature without mutating state', function () {
    enableValidIakCallbackConfig();
    [$order, , $tx, $refId] = createCallbackFixture('ORD-CB-INVALID');

    // Oversized (> 64 KB)
    $huge = json_encode(['data' => ['ref_id' => $refId, 'pad' => str_repeat('a', 70000)], 'sign' => 'abc']);
    $this->withServerVariables(['REMOTE_ADDR' => '13.250.70.112'])
        ->call('POST', '/api/webhooks/topup/iak', [], [], [], ['CONTENT_TYPE' => 'application/json'], $huge)
        ->assertStatus(413);

    // Malformed JSON
    $this->withServerVariables(['REMOTE_ADDR' => '13.250.70.112'])
        ->call('POST', '/api/webhooks/topup/iak', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{bad-json')
        ->assertStatus(422);

    // Missing required fields
    postIakCallback(['data' => ['ref_id' => $refId], 'sign' => 'abc'])->assertStatus(422);

    // Invalid signature
    $invalidSig = buildIakCallbackPayload($refId, [], 'invalid-md5-signature');
    postIakCallback($invalidSig)->assertForbidden();

    $sigLog = TopUpCallbackLog::where('outcome', 'invalid_signature')->firstOrFail();
    expect($sigLog->signature_valid)->toBeFalse()
        ->and($sigLog->processed)->toBeFalse()
        ->and($sigLog->payload)->not->toHaveKeys(['sign', 'api_key', 'username', 'balance', 'sn']);

    expect($order->fresh()->status)->toBe('processing')
        ->and($tx->fresh()->status)->toBe('reconciling');
});

it('rejects unknown ref_id, wrong provider, mismatched tr_id, mismatched product_code/customer_id, and missing snapshot', function () {
    enableValidIakCallbackConfig();

    // Unknown ref_id
    postIakCallback(buildIakCallbackPayload('TOPUP-UNKNOWN-999'))->assertNotFound();

    // Wrong provider
    [, , , $mockRef] = createCallbackFixture('ORD-CB-WRONGPROV', provider: 'mock');
    postIakCallback(buildIakCallbackPayload($mockRef))->assertStatus(422)
        ->assertJsonPath('outcome', 'provider_mismatch');

    // Mismatched tr_id
    [, , , $refTr] = createCallbackFixture('ORD-CB-TRMISMATCH', providerRef: '3482');
    postIakCallback(buildIakCallbackPayload($refTr, ['tr_id' => 9999]))->assertStatus(422)
        ->assertJsonPath('outcome', 'reference_mismatch');

    // Mismatched product_code
    [, , , $refProd] = createCallbackFixture('ORD-CB-PRODMISMATCH');
    postIakCallback(buildIakCallbackPayload($refProd, ['product_code' => 'OTHER_SKU']))->assertStatus(422)
        ->assertJsonPath('outcome', 'product_code_mismatch');

    // Mismatched customer_id
    [, , , $refCust] = createCallbackFixture('ORD-CB-CUSTMISMATCH');
    postIakCallback(buildIakCallbackPayload($refCust, ['customer_id' => '99999999']))->assertStatus(422)
        ->assertJsonPath('outcome', 'customer_id_mismatch');

    // Missing snapshot (legacy/unverified)
    [, , , $refNoSnap] = createCallbackFixture('ORD-CB-NOSNAP', withSnapshot: false);
    postIakCallback(buildIakCallbackPayload($refNoSnap))->assertStatus(422)
        ->assertJsonPath('outcome', 'identity_unverified');
});

it('ingests SUCCESS and FAILED events durably without mutating Order, Payment, TopUpTransaction, or dispatching jobs, and deduplicates replays', function () {
    Queue::fake();
    enableValidIakCallbackConfig();

    [$order, $payment, $tx, $refId] = createCallbackFixture('ORD-CB-SUCCESS');
    $successPayload = buildIakCallbackPayload($refId);

    postIakCallback($successPayload)
        ->assertOk()
        ->assertJsonPath('outcome', 'queued_for_reconciliation');

    // Duplicate replay
    postIakCallback($successPayload)
        ->assertOk()
        ->assertJsonPath('outcome', 'duplicate');

    // FAILED event ingestion on a distinct transaction
    [$failedOrder, $failedPayment, $failedTx, $failedRef] = createCallbackFixture('ORD-CB-FAILED');
    postIakCallback(buildIakCallbackPayload($failedRef, ['status' => 2, 'rc' => '07', 'message' => 'FAILED']))
        ->assertOk()
        ->assertJsonPath('outcome', 'queued_for_reconciliation');

    $stored = TopUpCallbackLog::where('ref_id', $refId)->where('outcome', 'queued_for_reconciliation')->firstOrFail();
    expect($stored->signature_valid)->toBeTrue()
        ->and($stored->processed)->toBeTrue()
        ->and($stored->source_ip)->toBe('13.250.70.112')
        ->and($stored->provider_reference_id)->toBe('3482')
        ->and($stored->payload)->not->toHaveKeys(['sign', 'api_key', 'username', 'balance', 'sn']);

    // Assert zero business state mutations & zero fulfillment dispatches
    expect($order->fresh()->status)->toBe('processing')
        ->and($payment->fresh()->status)->toBe(PaymentStatus::PAID)
        ->and($tx->fresh()->status)->toBe('reconciling')
        ->and($tx->fresh()->reconciliation_required)->toBeTrue()
        ->and($failedOrder->fresh()->status)->toBe('processing')
        ->and($failedPayment->fresh()->status)->toBe(PaymentStatus::PAID)
        ->and($failedTx->fresh()->status)->toBe('reconciling');

    Queue::assertNothingPushed();
});

it('records refunded_manual_review and in_flight_queued outcomes safely without state mutation', function () {
    Queue::fake();
    enableValidIakCallbackConfig();

    [$refundedOrder, , $refundedTx, $refundedRef] = createCallbackFixture(
        orderNumber: 'ORD-CB-REFUND',
        paymentStatus: PaymentStatus::REFUNDED,
    );
    postIakCallback(buildIakCallbackPayload($refundedRef))
        ->assertOk()
        ->assertJsonPath('outcome', 'refunded_manual_review');

    [$inFlightOrder, , $inFlightTx, $inFlightRef] = createCallbackFixture(
        orderNumber: 'ORD-CB-INFLIGHT',
        txStatus: 'in_flight',
    );
    postIakCallback(buildIakCallbackPayload($inFlightRef))
        ->assertOk()
        ->assertJsonPath('outcome', 'in_flight_queued');

    expect($refundedOrder->fresh()->status)->toBe('processing')
        ->and($refundedTx->fresh()->status)->toBe('reconciling')
        ->and($refundedTx->fresh()->reconciliation_required)->toBeTrue()
        ->and($inFlightOrder->fresh()->status)->toBe('processing')
        ->and($inFlightTx->fresh()->status)->toBe('in_flight');

    Queue::assertNothingPushed();
});

it('rejects spoofed X-Forwarded-For from untrusted REMOTE_ADDR with HTTP 403', function () {
    Queue::fake();
    enableValidIakCallbackConfig();

    [$order, $payment, $tx, $refId] = createCallbackFixture('ORD-CB-SPOOF');
    $payload = buildIakCallbackPayload($refId);

    $this->withServerVariables([
        'REMOTE_ADDR' => '203.0.113.99',
        'HTTP_X_FORWARDED_FOR' => '13.250.70.112',
    ])->postJson('/api/webhooks/topup/iak', $payload)
        ->assertForbidden();

    expect(TopUpCallbackLog::count())->toBe(0)
        ->and($order->fresh()->status)->toBe('processing')
        ->and($payment->fresh()->status)->toBe(PaymentStatus::PAID)
        ->and($tx->fresh()->status)->toBe('reconciling');

    Queue::assertNothingPushed();
});

it('rejects unsupported and contradictory status/rc callbacks with HTTP 422 and processed=false', function (
    mixed $status,
    mixed $rc,
    string $expectedOutcome,
    bool $expectLogRow,
) {
    Queue::fake();
    enableValidIakCallbackConfig();

    [$order, $payment, $tx, $refId] = createCallbackFixture('ORD-CB-STRC-'.uniqid());
    $payload = buildIakCallbackPayload($refId, [
        'status' => $status,
        'rc' => $rc,
    ]);

    $response = postIakCallback($payload)->assertStatus(422);

    if ($expectLogRow) {
        $response->assertJsonPath('outcome', $expectedOutcome);
        $log = TopUpCallbackLog::where('ref_id', $refId)->latest('id')->firstOrFail();

        expect($log->processed)->toBeFalse()
            ->and($log->outcome)->toBe($expectedOutcome)
            ->and($log->payload)->not->toHaveKeys(['sign', 'api_key', 'username', 'balance', 'sn']);
    }

    expect($order->fresh()->status)->toBe('processing')
        ->and($payment->fresh()->status)->toBe(PaymentStatus::PAID)
        ->and($tx->fresh()->status)->toBe('reconciling')
        ->and(TopUpCallbackLog::where('ref_id', $refId)->where('outcome', 'queued_for_reconciliation')->exists())->toBeFalse();

    Queue::assertNothingPushed();
})->with([
    'unsupported status 999' => [999, '00', 'unsupported_status', true],
    'unsupported status 0' => [0, '00', 'unsupported_status', true],
    'contradictory status 1 with rc 07' => [1, '07', 'contradictory_status', true],
    'contradictory status 2 with rc 00' => [2, '00', 'contradictory_status', true],
    'status boolean rejected' => [true, '00', 'invalid_payload', false],
    'status array rejected' => [['1'], '00', 'invalid_payload', false],
    'rc boolean rejected' => [1, true, 'invalid_payload', false],
    'rc array rejected' => [1, ['00'], 'invalid_payload', false],
    'rc empty rejected' => [1, '   ', 'invalid_payload', false],
]);
