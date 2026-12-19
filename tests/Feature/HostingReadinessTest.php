<?php

use App\Enums\PaymentStatus;
use App\Exceptions\InvalidTopUpProviderException;
use App\Jobs\ProcessTopUp;
use App\Models\Game;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\TopUpTransaction;
use App\Models\User;
use App\Notifications\VerifyEmailQueuedNotification;
use App\Providers\AppServiceProvider;
use App\Services\TopUp\MockTopUpProvider;
use App\Services\TopUp\TopUpProviderManager;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;

/**
 * Evaluate a config file with temporary environment overrides and cleanly restore previous env state.
 *
 * @param  array<string, string|null>  $overrides
 * @return array<string, mixed>
 */
function loadConfigWithTemporaryEnv(string $relativePath, array $overrides): array
{
    $backup = [];

    foreach ($overrides as $key => $value) {
        $backup[$key] = [
            'has_server' => array_key_exists($key, $_SERVER),
            'server' => $_SERVER[$key] ?? null,
            'has_env' => array_key_exists($key, $_ENV),
            'env' => $_ENV[$key] ?? null,
            'getenv' => getenv($key),
        ];

        if ($value === null) {
            unset($_SERVER[$key], $_ENV[$key]);
            putenv($key);
        } else {
            $_SERVER[$key] = $value;
            $_ENV[$key] = $value;
            putenv("{$key}={$value}");
        }
    }

    try {
        /** @var array<string, mixed> $loaded */
        $loaded = require base_path($relativePath);

        return $loaded;
    } finally {
        foreach ($backup as $key => $state) {
            if ($state['has_server']) {
                $_SERVER[$key] = $state['server'];
            } else {
                unset($_SERVER[$key]);
            }

            if ($state['has_env']) {
                $_ENV[$key] = $state['env'];
            } else {
                unset($_ENV[$key]);
            }

            if ($state['getenv'] === false) {
                putenv($key);
            } else {
                putenv("{$key}={$state['getenv']}");
            }
        }
    }
}

it('memperbolehkan MockTopUpProvider pada environment staging dan tetap menolaknya pada production', function () {
    Http::fake();

    $user = User::factory()->create();
    $game = Game::factory()->create(['slug' => 'hosting-mock-game', 'is_active' => true]);
    $product = Product::factory()->create([
        'game_id' => $game->id,
        'price' => '15000.00',
        'is_active' => true,
    ]);
    $order = Order::create([
        'order_number' => 'ORD-STAGE-'.strtoupper(bin2hex(random_bytes(4))),
        'user_id' => $user->id,
        'product_id' => $product->id,
        'game_account_id' => '12345678',
        'game_server_id' => null,
        'product_name_snapshot' => $product->name,
        'price_snapshot' => $product->price,
        'status' => 'paid',
    ]);
    Payment::create([
        'order_id' => $order->id,
        'midtrans_order_id' => 'PAY-STAGE-'.$order->id.'-1',
        'attempt_number' => 1,
        'amount' => $order->price_snapshot,
        'status' => PaymentStatus::PAID,
        'paid_at' => now(),
    ]);

    try {
        // Production remains strictly blocked
        app()->detectEnvironment(static fn (): string => 'production');
        config()->set('services.topup.provider', 'mock');

        expect(fn () => app(TopUpProviderManager::class)->resolve())
            ->toThrow(InvalidTopUpProviderException::class);

        // Staging allows MockTopUpProvider cleanly
        app()->detectEnvironment(static fn (): string => 'staging');

        $resolved = app(TopUpProviderManager::class)->resolve();
        expect($resolved)->toBeInstanceOf(MockTopUpProvider::class);

        ProcessTopUp::dispatchSync($order);

        $order->refresh();
        $tx = TopUpTransaction::where('order_id', $order->id)->firstOrFail();

        expect($order->status)->toBe('success')
            ->and($tx->status)->toBe('success')
            ->and($tx->response_payload['is_simulated'] ?? null)->toBeTrue()
            ->and($tx->response_payload['environment'] ?? null)->toBe('demo');
    } finally {
        app()->detectEnvironment(static fn (): string => 'testing');
    }

    Http::assertNothingSent();
});

it('membaca DB_SSLMODE pada konfigurasi pgsql dengan default prefer', function () {
    $defaultConfig = loadConfigWithTemporaryEnv('config/database.php', ['DB_SSLMODE' => null]);
    expect($defaultConfig['connections']['pgsql']['sslmode'])->toBe('prefer');

    $requireConfig = loadConfigWithTemporaryEnv('config/database.php', ['DB_SSLMODE' => 'require']);
    expect($requireConfig['connections']['pgsql']['sslmode'])->toBe('require');

    $verifyFullConfig = loadConfigWithTemporaryEnv('config/database.php', ['DB_SSLMODE' => 'verify-full']);
    expect($verifyFullConfig['connections']['pgsql']['sslmode'])->toBe('verify-full');
});

it('membaca QUEUE_CRON_ENABLED pada config/queue.php dengan default false', function () {
    $defaultConfig = loadConfigWithTemporaryEnv('config/queue.php', ['QUEUE_CRON_ENABLED' => null]);
    expect($defaultConfig['cron']['enabled'])->toBeFalse();

    $enabledConfig = loadConfigWithTemporaryEnv('config/queue.php', ['QUEUE_CRON_ENABLED' => 'true']);
    expect($enabledConfig['cron']['enabled'])->toBeTrue();
});

it('menegakkan HTTPS scheme untuk signed URL verifikasi ketika APP_URL HTTPS dan mempertahankan fail-closed proxy guard', function () {
    $originalAppUrl = config('app.url');
    $originalFrontendUrl = config('app.frontend_url');
    $originalProxies = config('trustedproxy.proxies');

    try {
        // 1. HTTP APP_URL keeps http scheme when no HTTPS request is active
        config()->set('app.url', 'http://localhost');
        (new AppServiceProvider(app()))->boot();

        $httpSignedUrl = URL::temporarySignedRoute(
            'verification.verify',
            now()->addMinutes(30),
            ['id' => 1, 'hash' => sha1('http@example.com')]
        );
        expect(parse_url($httpSignedUrl, PHP_URL_SCHEME))->toBe('http');

        // 2. HTTPS APP_URL forces https scheme on generated signed URLs
        config()->set('app.url', 'https://api-demo.alwaysdata.net');
        config()->set('app.frontend_url', 'https://gamevo-store.vercel.app');
        config()->set('trustedproxy.proxies', null);

        (new AppServiceProvider(app()))->boot();

        $forcedHttpsSignedUrl = URL::temporarySignedRoute(
            'verification.verify',
            now()->addMinutes(30),
            ['id' => 1, 'hash' => sha1('https@example.com')]
        );
        expect(parse_url($forcedHttpsSignedUrl, PHP_URL_SCHEME))->toBe('https');

        // 3. Simulate Alwaysdata HTTPS host and verify TRUSTED_PROXIES remains fail-closed
        URL::forceRootUrl('https://api-demo.alwaysdata.net');

        Notification::fake();
        $user = User::factory()->unverified()->create();
        $user->sendEmailVerificationNotification();

        $actionUrl = null;
        Notification::assertSentTo($user, VerifyEmailQueuedNotification::class, function (VerifyEmailQueuedNotification $notification) use ($user, &$actionUrl): bool {
            $actionUrl = $notification->toMail($user)->actionUrl;

            return true;
        });

        expect($actionUrl)->not->toBeNull();
        $query = [];
        parse_str((string) parse_url((string) $actionUrl, PHP_URL_QUERY), $query);

        $verifyHttpUrl = "http://api-demo.alwaysdata.net/api/email/verify/{$query['id']}/{$query['hash']}?expires={$query['expires']}&signature={$query['signature']}";

        // Matching HTTPS proxy/host passes verification (URL::forceScheme + TRUSTED_PROXIES)
        config()->set('trustedproxy.proxies', ['127.0.0.1']);

        $this->withServerVariables([
            'REMOTE_ADDR' => '127.0.0.1',
        ])
            ->withHeaders([
                'X-Forwarded-Proto' => 'https',
                'X-Forwarded-Host' => 'api-demo.alwaysdata.net',
                'X-Forwarded-Port' => '443',
            ])
            ->getJson($verifyHttpUrl)
            ->assertStatus(200)
            ->assertJsonPath('status', 'verified');

        // Untrusted REMOTE_ADDR spoofing X-Forwarded-Proto=https still fails signature check (fail-closed)
        $untrustedUser = User::factory()->unverified()->create();
        $untrustedUser->sendEmailVerificationNotification();
        $untrustedActionUrl = null;
        Notification::assertSentTo($untrustedUser, VerifyEmailQueuedNotification::class, function (VerifyEmailQueuedNotification $notification) use ($untrustedUser, &$untrustedActionUrl): bool {
            $untrustedActionUrl = $notification->toMail($untrustedUser)->actionUrl;

            return true;
        });

        $untrustedQuery = [];
        parse_str((string) parse_url((string) $untrustedActionUrl, PHP_URL_QUERY), $untrustedQuery);
        $untrustedVerifyHttpUrl = "http://api-demo.alwaysdata.net/api/email/verify/{$untrustedQuery['id']}/{$untrustedQuery['hash']}?expires={$untrustedQuery['expires']}&signature={$untrustedQuery['signature']}";

        $this->withServerVariables([
            'REMOTE_ADDR' => '203.0.113.50',
        ])
            ->withHeaders([
                'X-Forwarded-Proto' => 'https',
                'X-Forwarded-Host' => 'api-demo.alwaysdata.net',
                'X-Forwarded-Port' => '443',
            ])
            ->getJson($untrustedVerifyHttpUrl)
            ->assertStatus(403);

        expect($untrustedUser->fresh()->hasVerifiedEmail())->toBeFalse();
    } finally {
        URL::forceScheme(null);
        URL::forceRootUrl(null);
        config()->set('app.url', $originalAppUrl);
        config()->set('app.frontend_url', $originalFrontendUrl);
        config()->set('trustedproxy.proxies', $originalProxies);
    }
});
