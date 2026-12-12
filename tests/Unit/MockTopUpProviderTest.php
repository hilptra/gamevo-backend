<?php

use App\Models\Order;
use App\Services\TopUp\MockTopUpProvider;
use App\Services\TopUp\TopUpProviderInterface;
use Illuminate\Support\Facades\Log;

uses(Tests\TestCase::class);

function makeDummyOrder(): Order
{
    return new Order([
        'order_number' => 'ORD-MOCK-UNIT-001',
    ]);
}

it('resolves TopUpProviderInterface ke MockTopUpProvider dengan default always_success', function () {
    $provider = app(TopUpProviderInterface::class);

    expect($provider)->toBeInstanceOf(MockTopUpProvider::class);
    expect(config('services.topup.mock_mode'))->toBe('always_success');
    expect($provider->resolveMode())->toBe(MockTopUpProvider::MODE_ALWAYS_SUCCESS);
});

it('mode always_success selalu mengembalikan status success secara deterministik', function () {
    config()->set('services.topup.mock_mode', MockTopUpProvider::MODE_ALWAYS_SUCCESS);
    $provider = app(TopUpProviderInterface::class);
    $order = makeDummyOrder();

    for ($i = 0; $i < 3; $i++) {
        $result = $provider->process($order);

        expect($result['status'])->toBe('success');
        expect($result['provider_reference_id'])->toStartWith('MOCK-');
        expect($result['response_payload']['provider'])->toBe('mock');
        expect($result['response_payload']['mode'])->toBe('always_success');
        expect($result['response_payload']['message'])->toBe('Top up berhasil diproses.');
    }
});

it('mode always_pending selalu mengembalikan status pending secara deterministik', function () {
    config()->set('services.topup.mock_mode', MockTopUpProvider::MODE_ALWAYS_PENDING);
    $provider = app(TopUpProviderInterface::class);
    $order = makeDummyOrder();

    for ($i = 0; $i < 2; $i++) {
        $result = $provider->process($order);

        expect($result['status'])->toBe('pending');
        expect($result['provider_reference_id'])->toStartWith('MOCK-');
        expect($result['response_payload']['provider'])->toBe('mock');
        expect($result['response_payload']['mode'])->toBe('always_pending');
        expect($result['response_payload']['message'])->toBe('Top up sedang diproses oleh provider.');
    }
});

it('mode always_failed selalu mengembalikan status failed secara deterministik', function () {
    config()->set('services.topup.mock_mode', MockTopUpProvider::MODE_ALWAYS_FAILED);
    $provider = app(TopUpProviderInterface::class);
    $order = makeDummyOrder();

    for ($i = 0; $i < 2; $i++) {
        $result = $provider->process($order);

        expect($result['status'])->toBe('failed');
        expect($result['provider_reference_id'])->toStartWith('MOCK-');
        expect($result['response_payload']['provider'])->toBe('mock');
        expect($result['response_payload']['mode'])->toBe('always_failed');
        expect($result['response_payload']['message'])->toBe('Top up gagal, saldo provider tidak mencukupi.');
    }
});

it('menormalisasi whitespace dan huruf kapital serta fallback aman ke always_success untuk nilai kosong atau tidak dikenal', function () {
    $provider = new MockTopUpProvider;

    config()->set('services.topup.mock_mode', ' ALWAYS_PENDING ');
    expect($provider->resolveMode())->toBe(MockTopUpProvider::MODE_ALWAYS_PENDING);

    foreach ([null, '', '   '] as $emptyValue) {
        config()->set('services.topup.mock_mode', $emptyValue);
        expect($provider->resolveMode())->toBe(MockTopUpProvider::MODE_ALWAYS_SUCCESS);
    }

    Log::spy();

    foreach (['unknown_mode', 'chaos', 123, false, ['random']] as $invalidValue) {
        config()->set('services.topup.mock_mode', $invalidValue);
        expect($provider->resolveMode())->toBe(MockTopUpProvider::MODE_ALWAYS_SUCCESS);
    }

    Log::shouldHaveReceived('warning')->times(5);

    config()->set('services.topup.mock_mode', 'invalid_mode');
    $result = $provider->process(makeDummyOrder());

    expect($result['status'])->toBe('success');
    expect($result['response_payload']['mode'])->toBe('always_success');
});

it('mode random tetap mengembalikan kontrak payload yang valid tanpa bergantung pada outcome acak tertentu', function () {
    config()->set('services.topup.mock_mode', MockTopUpProvider::MODE_RANDOM);
    $provider = app(TopUpProviderInterface::class);

    expect($provider->resolveMode())->toBe(MockTopUpProvider::MODE_RANDOM);

    $result = $provider->process(makeDummyOrder());

    $expectedMessages = [
        'success' => 'Top up berhasil diproses.',
        'pending' => 'Top up sedang diproses oleh provider.',
        'failed' => 'Top up gagal, saldo provider tidak mencukupi.',
    ];

    expect($result['status'])->toBeIn(array_keys($expectedMessages));
    expect($result['provider_reference_id'])->toStartWith('MOCK-');
    expect($result['response_payload']['provider'])->toBe('mock');
    expect($result['response_payload']['mode'])->toBe('random');
    expect($result['response_payload']['message'])->toBe($expectedMessages[$result['status']]);
});
