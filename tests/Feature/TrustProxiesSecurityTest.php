<?php

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\URL;

beforeEach(function () {
    Cache::flush();
});

function loadTrustedProxyConfigWithEnv(?string $rawValue): mixed
{
    $key = 'TRUSTED_PROXIES';
    $hadServer = array_key_exists($key, $_SERVER);
    $originalServer = $_SERVER[$key] ?? null;
    $hadEnv = array_key_exists($key, $_ENV);
    $originalEnv = $_ENV[$key] ?? null;
    $originalGetenv = getenv($key);

    try {
        if ($rawValue === null) {
            unset($_SERVER[$key], $_ENV[$key]);
            putenv($key);
        } else {
            $_SERVER[$key] = $rawValue;
            $_ENV[$key] = $rawValue;
            putenv("{$key}={$rawValue}");
        }

        return require config_path('trustedproxy.php');
    } finally {
        if ($hadServer) {
            $_SERVER[$key] = $originalServer;
        } else {
            unset($_SERVER[$key]);
        }

        if ($hadEnv) {
            $_ENV[$key] = $originalEnv;
        } else {
            unset($_ENV[$key]);
        }

        if ($originalGetenv === false) {
            putenv($key);
        } else {
            putenv("{$key}={$originalGetenv}");
        }
    }
}

it('default trusted proxies kosong (fail-closed) dan menolak wildcard atau entry tidak valid', function () {
    expect(config('trustedproxy.proxies'))->toBeNull();

    expect(loadTrustedProxyConfigWithEnv(null)['proxies'])->toBeNull();
    expect(loadTrustedProxyConfigWithEnv('')['proxies'])->toBeNull();
    expect(loadTrustedProxyConfigWithEnv('   ,  , ')['proxies'])->toBeNull();
    expect(loadTrustedProxyConfigWithEnv('*')['proxies'])->toBeNull();
    expect(loadTrustedProxyConfigWithEnv('**')['proxies'])->toBeNull();
    expect(loadTrustedProxyConfigWithEnv('invalid-host, 999.999.999.999, 10.0.0.1/33, 2001:db8::/129')['proxies'])->toBeNull();
});

it('konfigurasi beberapa IP dan CIDR diparsing dengan benar serta membersihkan whitespace dan duplikat', function () {
    $parsed = loadTrustedProxyConfigWithEnv('  127.0.0.1 , , ::1 , 10.0.0.0/8 , 127.0.0.1 , 192.168.1.0/24 , invalid-entry , 2001:db8::/32 , ::1  ');

    expect($parsed['proxies'])->toBe([
        '127.0.0.1',
        '::1',
        '10.0.0.0/8',
        '192.168.1.0/24',
        '2001:db8::/32',
    ]);
});

it('mengabaikan X-Forwarded-For dan X-Forwarded-Proto dari client tidak tepercaya dan menjaga perilaku default localhost', function () {
    config()->set('trustedproxy.proxies', null);

    $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
        ->getJson('/api/games')
        ->assertStatus(200);

    expect($this->app->make('request')->ip())->toBe('127.0.0.1')
        ->and($this->app->make('request')->getScheme())->toBe('http');

    $this->withServerVariables([
        'REMOTE_ADDR' => '203.0.113.50',
        'HTTPS' => 'off',
        'SERVER_PORT' => 80,
    ])
        ->withHeaders([
            'X-Forwarded-For' => '198.51.100.77',
            'X-Forwarded-Proto' => 'https',
            'X-Forwarded-Host' => 'spoofed.example.com',
        ])
        ->getJson('/api/games')
        ->assertStatus(200);

    $request = $this->app->make('request');

    $expectedDefaultHost = parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'localhost';

    expect($request->ip())->toBe('203.0.113.50')
        ->and($request->getScheme())->toBe('http')
        ->and($request->getHost())->toBe($expectedDefaultHost)
        ->and($request->getHost())->not->toBe('spoofed.example.com');
});

it('mempercayai proxy loopback dan CIDR tepercaya serta menolak pemalsuan IP dari REMOTE_ADDR tidak terdaftar', function () {
    config()->set('trustedproxy.proxies', ['127.0.0.1', '::1', '10.10.0.0/16']);

    // Trusted IPv4 loopback (e.g. local ngrok or Nginx)
    $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
        ->withHeaders(['X-Forwarded-For' => '198.51.100.25'])
        ->getJson('/api/games')
        ->assertStatus(200);

    expect($this->app->make('request')->ip())->toBe('198.51.100.25');

    // Trusted IPv6 loopback
    $this->withServerVariables(['REMOTE_ADDR' => '::1'])
        ->withHeaders(['X-Forwarded-For' => '198.51.100.26'])
        ->getJson('/api/games')
        ->assertStatus(200);

    expect($this->app->make('request')->ip())->toBe('198.51.100.26');

    // Trusted CIDR hop strips proxy IP from right side and ignores spoofed left-most client header
    $this->withServerVariables(['REMOTE_ADDR' => '10.10.5.12'])
        ->withHeaders(['X-Forwarded-For' => '1.2.3.4, 198.51.100.27'])
        ->getJson('/api/games')
        ->assertStatus(200);

    expect($this->app->make('request')->ip())->toBe('198.51.100.27');

    // Untrusted REMOTE_ADDR cannot spoof IP even when trusted proxies are configured
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.88'])
        ->withHeaders([
            'X-Forwarded-For' => '198.51.100.99',
            'X-Forwarded-Proto' => 'https',
        ])
        ->getJson('/api/games')
        ->assertStatus(200);

    expect($this->app->make('request')->ip())->toBe('203.0.113.88')
        ->and($this->app->make('request')->getScheme())->toBe('http');
});

it('tidak memicu ConflictingHeadersException ketika header Forwarded dan X-Forwarded-For dikirim bersamaan', function () {
    config()->set('trustedproxy.proxies', ['127.0.0.1']);

    $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
        ->withHeaders([
            'Forwarded' => 'for=198.51.100.88;proto=https',
            'X-Forwarded-For' => '198.51.100.77',
        ])
        ->getJson('/api/games')
        ->assertStatus(200);

    expect($this->app->make('request')->ip())->toBe('198.51.100.77');
});

it('signed URL HTTPS dapat diverifikasi dari proxy tepercaya dan ditolak jika forwarded proto berasal dari client tidak tepercaya', function () {
    config()->set('trustedproxy.proxies', ['127.0.0.1', '::1']);

    $user = User::factory()->unverified()->create();

    try {
        URL::forceScheme('https');
        URL::forceRootUrl('https://demo.ngrok-free.app');

        $signedUrl = URL::temporarySignedRoute(
            'verification.verify',
            now()->addMinutes(30),
            [
                'id' => $user->id,
                'hash' => sha1($user->getEmailForVerification()),
            ]
        );
    } finally {
        URL::forceScheme(null);
        URL::forceRootUrl(null);
    }

    $pathWithQuery = parse_url($signedUrl, PHP_URL_PATH).'?'.parse_url($signedUrl, PHP_URL_QUERY);

    // Untrusted direct client spoofing X-Forwarded-Proto=https must fail signature verification
    $this->withServerVariables([
        'REMOTE_ADDR' => '203.0.113.50',
        'HTTPS' => 'off',
        'SERVER_PORT' => 80,
    ])
        ->withHeaders([
            'X-Forwarded-For' => '198.51.100.30',
            'X-Forwarded-Proto' => 'https',
            'X-Forwarded-Host' => 'demo.ngrok-free.app',
            'X-Forwarded-Port' => '443',
        ])
        ->getJson($pathWithQuery)
        ->assertStatus(403);

    expect($user->fresh()->hasVerifiedEmail())->toBeFalse();

    // Trusted loopback proxy forwarding HTTPS metadata passes signature verification
    $this->withServerVariables([
        'REMOTE_ADDR' => '127.0.0.1',
        'HTTPS' => 'off',
        'SERVER_PORT' => 80,
    ])
        ->withHeaders([
            'X-Forwarded-For' => '198.51.100.30',
            'X-Forwarded-Proto' => 'https',
            'X-Forwarded-Host' => 'demo.ngrok-free.app',
            'X-Forwarded-Port' => '443',
        ])
        ->getJson($pathWithQuery)
        ->assertStatus(200);

    expect($user->fresh()->hasVerifiedEmail())->toBeTrue();
});

it('rate limiter menggunakan IP hasil resolusi trusted proxy dan tidak dapat dibypass dengan header spoofing', function () {
    // 1. Untrusted client cannot bypass register rate limit (5/min) by rotating X-Forwarded-For
    config()->set('trustedproxy.proxies', ['127.0.0.1']);

    for ($i = 1; $i <= 5; $i++) {
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.200'])
            ->withHeaders(['X-Forwarded-For' => "198.51.100.{$i}"])
            ->postJson('/api/auth/register', [
                'name' => "Spoof {$i}",
                'email' => "spoof{$i}@example.com",
                'password' => 'password123',
                'password_confirmation' => 'password123',
            ])
            ->assertStatus(201);
    }

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.200'])
        ->withHeaders(['X-Forwarded-For' => '198.51.100.99'])
        ->postJson('/api/auth/register', [
            'name' => 'Spoof 6',
            'email' => 'spoof6@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ])
        ->assertStatus(429);

    Cache::flush();

    // 2. Through trusted proxy 127.0.0.1, rate limiter isolates distinct forwarded client IPs
    for ($i = 1; $i <= 5; $i++) {
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
            ->withHeaders(['X-Forwarded-For' => '198.51.100.51'])
            ->postJson('/api/auth/register', [
                'name' => "Proxy Client A {$i}",
                'email' => "proxyclienta{$i}@example.com",
                'password' => 'password123',
                'password_confirmation' => 'password123',
            ])
            ->assertStatus(201);
    }

    $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
        ->withHeaders(['X-Forwarded-For' => '198.51.100.51'])
        ->postJson('/api/auth/register', [
            'name' => 'Proxy Client A 6',
            'email' => 'proxyclienta6@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ])
        ->assertStatus(429);

    // Different client IP behind the same trusted proxy still has its own quota
    $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
        ->withHeaders(['X-Forwarded-For' => '198.51.100.52'])
        ->postJson('/api/auth/register', [
            'name' => 'Proxy Client B 1',
            'email' => 'proxyclientb1@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ])
        ->assertStatus(201);
});

it('menggunakan header forwarded aman tanpa menyertakan X-Forwarded-AWS-ELB atau Forwarded standar', function () {
    $this->getJson('/api/games')->assertStatus(200);

    expect(Request::getTrustedHeaderSet())->toBe(
        Request::HEADER_X_FORWARDED_FOR
        | Request::HEADER_X_FORWARDED_HOST
        | Request::HEADER_X_FORWARDED_PORT
        | Request::HEADER_X_FORWARDED_PROTO
    );
});
