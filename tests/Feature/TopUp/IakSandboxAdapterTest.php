<?php

use App\Exceptions\TopUp\TopUpPreSubmissionException;
use App\Exceptions\TopUp\TopUpProviderRejectedException;
use App\Exceptions\TopUp\TopUpUncertainOutcomeException;
use App\Models\Game;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductProviderMapping;
use App\Models\TopUpTransaction;
use App\Models\User;
use App\Services\TopUp\Iak\IakClient;
use App\Services\TopUp\Iak\IakSandboxConfig;
use App\Services\TopUp\Iak\IakTopUpProvider;
use App\Services\TopUp\TopUpStatusInquiryResult;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

function createIakTestOrder(
    bool $withActiveMapping = true,
    bool $mappingActive = true,
    bool $requiresServerId = false,
): array {
    $user = User::factory()->create();
    $game = Game::factory()->create([
        'slug' => 'iak-test-'.uniqid(),
        'requires_server_id' => $requiresServerId,
        'is_active' => true,
    ]);
    $product = Product::factory()->create([
        'game_id' => $game->id,
        'name' => '86 Diamonds',
        'price' => 20000,
        'base_price' => 17000,
        'is_active' => true,
    ]);

    if ($withActiveMapping) {
        ProductProviderMapping::create([
            'product_id' => $product->id,
            'provider' => 'iak',
            'provider_product_code' => 'ML_86_SB',
            'provider_game_code' => '103',
            'is_active' => $mappingActive,
        ]);
    }

    $order = Order::create([
        'order_number' => 'ORD-IAK-'.strtoupper(uniqid()),
        'user_id' => $user->id,
        'product_id' => $product->id,
        'game_account_id' => '12345678',
        'game_server_id' => $requiresServerId ? '2024' : null,
        'product_name_snapshot' => $product->name,
        'price_snapshot' => 20000,
        'status' => 'processing',
    ]);

    return [$order, $product];
}

function enableValidIakSandboxConfig(): void
{
    config([
        'services.iak.enabled' => true,
        'services.iak.is_production' => false,
        'services.iak.base_url' => 'https://prepaid.iak.dev',
        'services.iak.username' => '081234567890',
        'services.iak.api_key' => 'sandbox-secret-key-xyz',
        'services.iak.connect_timeout' => 10,
        'services.iak.timeout' => 30,
    ]);
}

it('rejects disabled or invalid IAK sandbox configuration before any HTTP request', function (array $overrides) {
    Http::fake();
    [$order] = createIakTestOrder();

    enableValidIakSandboxConfig();
    config($overrides);

    $provider = app(IakTopUpProvider::class);

    expect(fn () => $provider->process($order, "TOPUP-{$order->order_number}"))
        ->toThrow(TopUpPreSubmissionException::class);

    Http::assertNothingSent();
})->with([
    'disabled by default' => [['services.iak.enabled' => false]],
    'production url' => [['services.iak.base_url' => 'https://prepaid.iak.id']],
    'http url' => [['services.iak.base_url' => 'http://prepaid.iak.dev']],
    'custom host' => [['services.iak.base_url' => 'https://evil.example.com']],
    'host spoofing' => [['services.iak.base_url' => 'https://prepaid.iak.dev.attacker.com']],
    'explicit port' => [['services.iak.base_url' => 'https://prepaid.iak.dev:8443']],
    'custom path' => [['services.iak.base_url' => 'https://prepaid.iak.dev/custom']],
    'query string' => [['services.iak.base_url' => 'https://prepaid.iak.dev?target=production']],
    'fragment' => [['services.iak.base_url' => 'https://prepaid.iak.dev#production']],
    'embedded credentials in url' => [['services.iak.base_url' => 'https://user:pass@prepaid.iak.dev']],
    'is_production true' => [['services.iak.is_production' => true]],
    'empty username' => [['services.iak.username' => '']],
    'empty api_key' => [['services.iak.api_key' => '   ']],
]);

it('keeps IAK disabled by default in config', function () {
    expect(config('services.iak.enabled'))->toBeFalse()
        ->and(config('services.iak.is_production'))->toBeFalse()
        ->and(config('services.iak.base_url'))->toBe(IakSandboxConfig::DEFAULT_SANDBOX_BASE_URL);
});

it('rejects missing or inactive IAK mapping before sending HTTP request', function (bool $withMapping, bool $isActive) {
    Http::fake();
    enableValidIakSandboxConfig();
    [$order] = createIakTestOrder(withActiveMapping: $withMapping, mappingActive: $isActive);

    $provider = app(IakTopUpProvider::class);

    expect(fn () => $provider->process($order, "TOPUP-{$order->order_number}"))
        ->toThrow(TopUpPreSubmissionException::class);

    Http::assertNothingSent();
})->with([
    'missing mapping' => [false, false],
    'inactive mapping' => [true, false],
]);

it('submits valid IAK sandbox top-up request with MD5 signature and sanitized success response', function () {
    Log::spy();
    enableValidIakSandboxConfig();
    [$order] = createIakTestOrder(requiresServerId: true);
    $refId = "TOPUP-{$order->order_number}";

    Http::fake([
        'https://prepaid.iak.dev/api/top-up' => Http::response([
            'data' => [
                'ref_id' => $refId,
                'status' => 1,
                'product_code' => 'ML_86_SB',
                'customer_id' => '12345678|2024',
                'price' => 16500,
                'message' => 'SUCCESS',
                'tr_id' => '123456789',
                'rc' => '00',
                'sn' => 'SECRET-VOUCHER-SN-999/123456',
                'sign' => 'echoed-signature',
            ],
        ], 200),
    ]);

    $result = app(IakTopUpProvider::class)->process($order, $refId);

    Http::assertSent(function (Request $request) use ($refId): bool {
        $expectedSign = md5('081234567890'.'sandbox-secret-key-xyz'.$refId);

        return $request->method() === 'POST'
            && $request->url() === 'https://prepaid.iak.dev/api/top-up'
            && $request['username'] === '081234567890'
            && $request['ref_id'] === $refId
            && $request['customer_id'] === '12345678|2024'
            && $request['product_code'] === 'ML_86_SB'
            && $request['sign'] === $expectedSign;
    });

    expect($result['status'])->toBe('success')
        ->and($result['provider_reference_id'])->toBe('123456789')
        ->and($result['response_payload'])->toBe([
            'rc' => '00',
            'status' => 1,
            'message' => 'SUCCESS',
            'tr_id' => '123456789',
            'ref_id' => $refId,
            'product_code' => 'ML_86_SB',
            'price' => 16500,
        ])
        ->and($result['response_payload'])->not->toHaveKeys(['sn', 'sign', 'api_key', 'username']);

    Log::shouldNotHaveReceived('info');
    Log::shouldNotHaveReceived('warning');
    Log::shouldNotHaveReceived('error');
});

it('classifies IAK rc=39 as pending and rc=106/141/142 as definitive provider rejection', function () {
    enableValidIakSandboxConfig();
    [$pendingOrder] = createIakTestOrder();
    $pendingRef = "TOPUP-{$pendingOrder->order_number}";

    Http::fake([
        'https://prepaid.iak.dev/api/top-up' => Http::sequence()
            ->push(['data' => ['rc' => '39', 'status' => 0, 'tr_id' => 'TR-PEND-1', 'message' => 'PROCESS']], 200)
            ->push(['data' => ['rc' => '106', 'status' => 2, 'message' => 'PRODUCT OUT OF SERVICE']], 200)
            ->push(['data' => ['rc' => '141', 'status' => 2, 'message' => 'INVALID USER ID / ZONE ID']], 200)
            ->push(['data' => ['rc' => '142', 'status' => 2, 'message' => 'INVALID USER ID']], 200),
    ]);

    $provider = app(IakTopUpProvider::class);

    $pending = $provider->process($pendingOrder, $pendingRef);
    expect($pending['status'])->toBe('pending')
        ->and($pending['provider_reference_id'])->toBe('TR-PEND-1');

    foreach (['106', '141', '142'] as $expectedCode) {
        [$order] = createIakTestOrder();
        try {
            $provider->process($order, "TOPUP-{$order->order_number}");
            $this->fail("Expected TopUpProviderRejectedException for rc={$expectedCode}");
        } catch (TopUpProviderRejectedException $e) {
            expect($e->providerCode)->toBe($expectedCode);
        }
    }
});

it('treats unknown rc, rc=201, missing tr_id on rc=00, HTTP 5xx, empty/malformed JSON, and ConnectionException as uncertain', function (
    mixed $fakeResponse,
) {
    enableValidIakSandboxConfig();
    [$order] = createIakTestOrder();

    if ($fakeResponse === 'connection_exception') {
        Http::fake(fn () => throw new ConnectionException('Connection timed out'));
    } else {
        Http::fake([
            'https://prepaid.iak.dev/api/top-up' => $fakeResponse,
        ]);
    }

    expect(fn () => app(IakTopUpProvider::class)->process($order, "TOPUP-{$order->order_number}"))
        ->toThrow(TopUpUncertainOutcomeException::class);
})->with([
    'rc=201 undefined' => [fn () => Http::response(['data' => ['rc' => '201', 'status' => 0, 'message' => 'UNDEFINED']], 200)],
    'unknown rc' => [fn () => Http::response(['data' => ['rc' => '999', 'status' => 1, 'tr_id' => 'TR-999']], 200)],
    'rc=00 missing tr_id' => [fn () => Http::response(['data' => ['rc' => '00', 'status' => 1, 'message' => 'SUCCESS']], 200)],
    'HTTP 500' => [fn () => Http::response(['message' => 'Server error'], 500)],
    'HTTP 503' => [fn () => Http::response('Service Unavailable', 503)],
    'empty body' => [fn () => Http::response('', 200)],
    'malformed json' => [fn () => Http::response('{invalid-json', 200)],
    'connection timeout' => ['connection_exception'],
]);

it('does not follow HTTP 3xx redirects and classifies them as uncertain outcome', function (int $statusCode) {
    enableValidIakSandboxConfig();
    [$order] = createIakTestOrder();

    Http::fake([
        'https://prepaid.iak.dev/api/top-up' => Http::response('', $statusCode, [
            'Location' => 'https://prepaid.iak.id/api/top-up',
        ]),
    ]);

    expect(fn () => app(IakTopUpProvider::class)->process($order, "TOPUP-{$order->order_number}"))
        ->toThrow(TopUpUncertainOutcomeException::class);

    Http::assertSentCount(1);
    Http::assertNotSent(fn (Request $req) => str_contains($req->url(), 'prepaid.iak.id'));
})->with([301, 302, 307, 308]);

it('rejects rc=00 when ref_id mismatches, status contradicts rc=00, or tr_id is malformed', function (array $payload) {
    enableValidIakSandboxConfig();
    [$order] = createIakTestOrder();
    $refId = "TOPUP-{$order->order_number}";

    if (($payload['ref_id'] ?? null) === '__USE_ORDER_REF__') {
        $payload['ref_id'] = $refId;
    }

    Http::fake([
        'https://prepaid.iak.dev/api/top-up' => Http::response(['data' => $payload], 200),
    ]);

    expect(fn () => app(IakTopUpProvider::class)->process($order, $refId))
        ->toThrow(TopUpUncertainOutcomeException::class);
})->with([
    'ref_id mismatch' => [['rc' => '00', 'status' => 1, 'tr_id' => 'TR-100', 'ref_id' => 'TOPUP-OTHER-ORDER']],
    'status numeric failed' => [['rc' => '00', 'status' => 2, 'tr_id' => 'TR-100', 'ref_id' => '__USE_ORDER_REF__']],
    'status string failed' => [['rc' => '00', 'status' => 'failed', 'tr_id' => 'TR-100', 'ref_id' => '__USE_ORDER_REF__']],
    'malformed tr_id' => [['rc' => '00', 'status' => 1, 'tr_id' => 'bad tr id!', 'ref_id' => '__USE_ORDER_REF__']],
]);

it('keeps IAK status inquiry fail-closed without sending HTTP requests regardless of mapping changes', function () {
    Http::fake();
    enableValidIakSandboxConfig();
    [$order, $product] = createIakTestOrder();
    $refId = "TOPUP-{$order->order_number}";

    $provider = app(IakTopUpProvider::class);

    // 1. Without snapshot -> fail-closed, no HTTP
    $withoutSnapshot = $provider->inquireStatus($refId, 'TR-1', $order);
    expect($withoutSnapshot->status)->toBe(TopUpStatusInquiryResult::STATUS_UNKNOWN)
        ->and($withoutSnapshot->isSuccess())->toBeFalse()
        ->and($withoutSnapshot->isDefinitiveFailure())->toBeFalse();

    // 2. With valid snapshot, even if mapping is deactivated/changed -> fail-closed, no HTTP
    $tx = TopUpTransaction::create([
        'order_id' => $order->id,
        'provider' => 'iak',
        'provider_reference_id' => 'TR-MATCH-1',
        'idempotency_key' => $refId,
        'status' => 'reconciling',
        'request_payload' => [
            'ref_id' => $refId,
            'product_code' => 'ML_86_SB',
            'customer_id' => '12345678',
        ],
        'attempt_count' => 1,
        'submitted_at' => now()->subMinute(),
        'reconciliation_required' => true,
    ]);

    ProductProviderMapping::where('product_id', $product->id)->update([
        'provider_product_code' => 'CHANGED_CODE',
        'is_active' => false,
    ]);

    $withSnapshot = $provider->inquireStatus($refId, 'TR-MATCH-1', $order->fresh('topUpTransaction'));
    expect($withSnapshot->status)->toBe(TopUpStatusInquiryResult::STATUS_UNKNOWN)
        ->and($withSnapshot->providerReferenceId)->toBe('TR-MATCH-1')
        ->and($withSnapshot->isSuccess())->toBeFalse();

    // 3. With mismatched providerReferenceId -> fail-closed, no HTTP
    $mismatch = $provider->inquireStatus($refId, 'TR-OTHER-999', $order->fresh('topUpTransaction'));
    expect($mismatch->status)->toBe(TopUpStatusInquiryResult::STATUS_UNKNOWN)
        ->and($mismatch->providerReferenceId)->toBe('TR-MATCH-1');

    // 4. With mismatched snapshot ref_id -> fail-closed, no HTTP
    $tx->update([
        'request_payload' => [
            'ref_id' => 'TOPUP-DIFFERENT',
            'product_code' => 'ML_86_SB',
            'customer_id' => '12345678',
        ],
    ]);
    $refMismatch = $provider->inquireStatus($refId, 'TR-MATCH-1', $order->fresh('topUpTransaction'));
    expect($refMismatch->status)->toBe(TopUpStatusInquiryResult::STATUS_UNKNOWN)
        ->and($refMismatch->isSuccess())->toBeFalse();

    Http::assertNothingSent();

    expect(app(IakClient::class)->verifySignature($refId, md5('081234567890'.'sandbox-secret-key-xyz'.$refId)))->toBeTrue()
        ->and(app(IakClient::class)->verifySignature($refId, 'wrong-signature'))->toBeFalse();
});
