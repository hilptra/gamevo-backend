<?php

use App\Exceptions\TopUp\IakPriceListException;
use App\Exceptions\TopUp\TopUpPreSubmissionException;
use App\Models\Product;
use App\Models\ProductProviderMapping;
use App\Services\TopUp\Iak\IakClient;
use App\Services\TopUp\Iak\IakPriceListItem;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

function enableIakPriceListSandboxConfig(): void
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

it('sends POST /api/pricelist with pl MD5 signature and valid status filters', function (?string $statusOption, ?string $expectedPayloadStatus) {
    enableIakPriceListSandboxConfig();

    Http::fake([
        'https://prepaid.iak.dev/api/pricelist' => Http::response([
            'rc' => '00',
            'message' => 'Success',
            'data' => ['pricelist' => []],
        ], 200),
    ]);

    $result = app(IakClient::class)->fetchPriceList($statusOption);

    expect($result->isEmpty())->toBeTrue()
        ->and($result->receivedCount)->toBe(0);

    Http::assertSentCount(1);
    Http::assertSent(function (Request $request) use ($expectedPayloadStatus): bool {
        $expectedSign = md5('081234567890'.'sandbox-secret-key-xyz'.'pl');
        $statusOk = $expectedPayloadStatus === null
            ? ! array_key_exists('status', $request->data())
            : ($request['status'] ?? null) === $expectedPayloadStatus;

        return $request->method() === 'POST'
            && $request->url() === 'https://prepaid.iak.dev/api/pricelist'
            && $request['username'] === '081234567890'
            && $request['sign'] === $expectedSign
            && $request['sign'] !== md5('081234567890'.'sandbox-secret-key-xyz'.'TOPUP-1')
            && $statusOk;
    });
})->with([
    'omitted status' => [null, null],
    'active status' => ['active', 'active'],
    'all status' => ['all', 'all'],
    'non active status' => ['non active', 'non active'],
]);

it('rejects invalid status filter and production host before sending any HTTP request', function () {
    Http::fake();
    enableIakPriceListSandboxConfig();

    expect(fn () => app(IakClient::class)->fetchPriceList('invalid_status'))
        ->toThrow(IakPriceListException::class);

    config(['services.iak.base_url' => 'https://prepaid.iak.id']);
    expect(fn () => app(IakClient::class)->fetchPriceList('active'))
        ->toThrow(TopUpPreSubmissionException::class);

    Http::assertNothingSent();
});

it('normalizes valid pricelist items and filters invalid or duplicate items safely', function () {
    enableIakPriceListSandboxConfig();

    Http::fake([
        'https://prepaid.iak.dev/api/pricelist' => Http::response([
            'rc' => '00',
            'message' => 'Success',
            'data' => [
                'pricelist' => [
                    [
                        'product_code' => '00123',
                        'product_description' => 'Mobile Legends',
                        'product_nominal' => '86 Diamonds',
                        'product_details' => 'MLBB 86 Diamonds',
                        'product_price' => 17000,
                        'product_type' => 'game',
                        'product_category' => 'Games',
                        'active_period' => '0',
                        'status' => 'active',
                        'icon_url' => 'https://cdn.example.com/ml.png',
                    ],
                    [
                        'product_code' => 'ml172',
                        'product_description' => 'Mobile Legends',
                        'product_nominal' => '172 Diamonds',
                        'product_details' => 'MLBB 172 Diamonds',
                        'product_price' => '33500.5',
                        'product_type' => 'game',
                        'status' => 'non active',
                        'icon_url' => 'javascript:alert(1)',
                    ],
                    [
                        // Duplicate product_code
                        'product_code' => '00123',
                        'product_description' => 'Duplicate ML',
                        'product_price' => 18000,
                        'status' => 'active',
                    ],
                    [
                        // Invalid price <= 0
                        'product_code' => 'badprice',
                        'product_description' => 'Bad Price',
                        'product_price' => 0,
                        'status' => 'active',
                    ],
                    [
                        // Missing description
                        'product_code' => 'nodesc',
                        'product_price' => 10000,
                        'status' => 'active',
                    ],
                ],
            ],
        ], 200),
    ]);

    $result = app(IakClient::class)->fetchPriceList('all');

    expect($result->receivedCount)->toBe(5)
        ->and($result->validCount)->toBe(2)
        ->and($result->invalidCount)->toBe(3)
        ->and($result->duplicateCount)->toBe(1)
        ->and($result->activeCount)->toBe(1)
        ->and($result->nonActiveCount)->toBe(1)
        ->and($result->items[0])->toBeInstanceOf(IakPriceListItem::class)
        ->and($result->items[0]->productCode)->toBe('00123')
        ->and($result->items[0]->productPrice)->toBe('17000.00')
        ->and($result->items[0]->iconUrl)->toBe('https://cdn.example.com/ml.png')
        ->and($result->items[1]->productPrice)->toBe('33500.50')
        ->and($result->items[1]->iconUrl)->toBeNull();
});

it('throws IakPriceListException on missing pricelist, malformed JSON, non-00 rc, HTTP 4xx/5xx, redirects, and timeouts without retrying or leaking secrets', function (
    mixed $fakeResponse,
    string $expectedCategory,
) {
    Log::spy();
    enableIakPriceListSandboxConfig();

    if ($fakeResponse === 'connection_exception') {
        Http::fake(fn () => throw new ConnectionException('Connection timed out'));
    } else {
        Http::fake([
            'https://prepaid.iak.dev/api/pricelist' => $fakeResponse,
        ]);
    }

    try {
        app(IakClient::class)->fetchPriceList('active');
        $this->fail('Expected IakPriceListException');
    } catch (IakPriceListException $e) {
        expect($e->category)->toBe($expectedCategory)
            ->and($e->getMessage())->not->toContain('081234567890')
            ->and($e->getMessage())->not->toContain('sandbox-secret-key-xyz');
    }

    if ($fakeResponse !== 'connection_exception') {
        Http::assertSentCount(1);
    }
})->with([
    'missing data.pricelist' => [fn () => Http::response(['rc' => '00', 'data' => []], 200), IakPriceListException::CATEGORY_INVALID_RESPONSE],
    'malformed json' => [fn () => Http::response('{invalid', 200), IakPriceListException::CATEGORY_INVALID_RESPONSE],
    'empty body' => [fn () => Http::response('', 200), IakPriceListException::CATEGORY_INVALID_RESPONSE],
    'non-00 rc' => [fn () => Http::response(['rc' => '102', 'message' => 'INVALID IP'], 200), IakPriceListException::CATEGORY_API_REJECTION],
    'HTTP 403' => [fn () => Http::response(['message' => 'Forbidden'], 403), IakPriceListException::CATEGORY_API_REJECTION],
    'HTTP 500' => [fn () => Http::response(['message' => 'Server Error'], 500), IakPriceListException::CATEGORY_TRANSPORT_FAILURE],
    'HTTP 302 redirect' => [fn () => Http::response('', 302, ['Location' => 'https://prepaid.iak.id/api/pricelist']), IakPriceListException::CATEGORY_TRANSPORT_FAILURE],
    'connection exception' => ['connection_exception', IakPriceListException::CATEGORY_TRANSPORT_FAILURE],
]);

it('runs iak:price-list Artisan command read-only and returns failure on API error', function () {
    enableIakPriceListSandboxConfig();

    Http::fake([
        'https://prepaid.iak.dev/api/pricelist' => Http::sequence()
            ->push([
                'rc' => '00',
                'message' => 'Success',
                'data' => [
                    'pricelist' => [
                        [
                            'product_code' => 'ml86',
                            'product_description' => 'Mobile Legends',
                            'product_nominal' => '86 Diamonds',
                            'product_details' => 'MLBB 86',
                            'product_price' => 17000,
                            'product_type' => 'game',
                            'status' => 'non active',
                        ],
                        [
                            'product_code' => 'invalid_item',
                            'product_description' => 'Broken Item',
                            'product_price' => -10,
                            'status' => 'active',
                        ],
                    ],
                ],
            ], 200)
            ->push(['rc' => '102', 'message' => 'INVALID IP'], 200),
    ]);

    $initialMappingCount = ProductProviderMapping::count();
    $initialProductCount = Product::count();

    $this->artisan('iak:price-list', ['--status' => 'non-active'])
        ->expectsOutputToContain('Summary — Received: 2 | Valid: 1 | Invalid: 1 | Duplicates: 0 | Active: 0 | Non-active: 1')
        ->expectsOutputToContain('Terdapat item invalid atau duplikat')
        ->assertSuccessful();

    Http::assertSent(fn (Request $req) => ($req['status'] ?? null) === 'non active');

    $this->artisan('iak:price-list')
        ->assertFailed();

    expect(ProductProviderMapping::count())->toBe($initialMappingCount)
        ->and(Product::count())->toBe($initialProductCount);
});
