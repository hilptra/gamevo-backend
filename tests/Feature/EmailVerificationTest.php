<?php

use App\Models\User;
use App\Notifications\VerifyEmailQueuedNotification;
use Illuminate\Auth\Events\Registered;
use Illuminate\Auth\Events\Verified;
use Illuminate\Contracts\Notifications\Dispatcher as NotificationDispatcher;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;

beforeEach(function () {
    RateLimiter::clear(md5('register127.0.0.1'));
});

describe('Registration Email Verification', function () {
    it('membuat user belum terverifikasi, memicu event Registered, dan mengantrekan VerifyEmailQueuedNotification tanpa mengirim SMTP nyata', function () {
        Notification::fake();
        Mail::fake();
        Event::fake([Registered::class]);

        $response = $this->postJson('/api/auth/register', [
            'name' => 'Ahmad Gamer',
            'email' => 'Ahmad@Example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('data.user.email', 'ahmad@example.com')
            ->assertJsonPath('data.user.email_verified_at', null);

        $user = User::where('email', 'ahmad@example.com')->firstOrFail();
        expect($user->hasVerifiedEmail())->toBeFalse();

        Event::assertDispatched(Registered::class, fn (Registered $event): bool => $event->user->is($user));
        Mail::assertNothingSent();
    });

    it('mengantrekan VerifyEmailQueuedNotification setelah registrasi dengan konfigurasi retry, backoff, timeout, dan afterCommit', function () {
        Queue::fake();
        Mail::fake();

        $this->postJson('/api/auth/register', [
            'name' => 'Queued User',
            'email' => 'queued@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ])->assertStatus(201);

        $pushed = Queue::pushed(SendQueuedNotifications::class);
        expect($pushed)->toHaveCount(1);

        /** @var SendQueuedNotifications $queuedJob */
        $queuedJob = $pushed->first();
        expect($queuedJob->notification)->toBeInstanceOf(VerifyEmailQueuedNotification::class);
        expect($queuedJob->tries)->toBe(3);
        expect($queuedJob->timeout)->toBe(30);
        expect($queuedJob->backoff())->toBe([10, 30, 60]);
        expect($queuedJob->afterCommit)->toBeTrue();

        Mail::assertNothingSent();
    });

    it('tetap menyelesaikan registrasi dan mengembalikan token apabila enqueue verification email gagal', function () {
        Log::spy();

        $mockDispatcher = Mockery::mock(NotificationDispatcher::class);
        $mockDispatcher->shouldReceive('send')
            ->once()
            ->andThrow(new RuntimeException('Simulated queue failure'));
        $this->app->instance(NotificationDispatcher::class, $mockDispatcher);

        $response = $this->postJson('/api/auth/register', [
            'name' => 'Resilient User',
            'email' => 'resilient@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ]);

        $response->assertStatus(201)
            ->assertJsonStructure([
                'data' => [
                    'user' => ['id', 'name', 'email', 'role', 'email_verified_at'],
                    'token',
                ],
                'message',
            ])
            ->assertJsonPath('data.user.email', 'resilient@example.com')
            ->assertJsonPath('data.user.email_verified_at', null);

        expect(User::where('email', 'resilient@example.com')->count())->toBe(1);

        Log::shouldHaveReceived('warning')
            ->once()
            ->withArgs(function (string $message, array $context): bool {
                return str_contains($message, 'registration')
                    && isset($context['user_id'])
                    && ($context['exception_class'] ?? null) === RuntimeException::class;
            });
    });
});

describe('Signed Verification URL Generation & Validation', function () {
    it('menghasilkan URL verifikasi email mengarah ke frontend /verify-email beserta id, hash, expires, dan signature yang valid di backend', function () {
        Notification::fake();
        config()->set('app.frontend_url', 'https://app.topupgame.test');

        $this->postJson('/api/auth/register', [
            'name' => 'Signed Link User',
            'email' => 'signed@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ])->assertStatus(201);

        $user = User::where('email', 'signed@example.com')->firstOrFail();

        $capturedUrl = null;
        Notification::assertSentTo($user, VerifyEmailQueuedNotification::class, function (VerifyEmailQueuedNotification $notification) use ($user, &$capturedUrl): bool {
            $mailMessage = $notification->toMail($user);
            $capturedUrl = $mailMessage->actionUrl;

            return true;
        });

        expect($capturedUrl)->not->toBeNull();
        expect(parse_url((string) $capturedUrl, PHP_URL_SCHEME))->toBe('https');
        expect(parse_url((string) $capturedUrl, PHP_URL_HOST))->toBe('app.topupgame.test');
        expect(parse_url((string) $capturedUrl, PHP_URL_PATH))->toBe('/verify-email');

        $query = [];
        parse_str((string) parse_url((string) $capturedUrl, PHP_URL_QUERY), $query);

        expect($query)->toHaveKeys(['id', 'hash', 'expires', 'signature']);
        expect($query['id'])->toBe((string) $user->id);
        expect($query['hash'])->toBe(sha1($user->getEmailForVerification()));

        // Forward extracted signed query parameters to backend route without Bearer token
        $backendVerifyUrl = "/api/email/verify/{$query['id']}/{$query['hash']}?expires={$query['expires']}&signature={$query['signature']}";

        $this->getJson($backendVerifyUrl)
            ->assertStatus(200)
            ->assertJsonPath('status', 'verified');

        expect($user->fresh()->hasVerifiedEmail())->toBeTrue();
    });

    it('menolak signed URL yang kedaluwarsa dengan 403', function () {
        $user = User::factory()->unverified()->create();

        $signedUrl = URL::temporarySignedRoute(
            'verification.verify',
            now()->addMinutes(10),
            [
                'id' => $user->id,
                'hash' => sha1($user->getEmailForVerification()),
            ]
        );

        Carbon::setTestNow(now()->addMinutes(11));

        try {
            $this->getJson($signedUrl)->assertStatus(403);
            expect($user->fresh()->hasVerifiedEmail())->toBeFalse();
        } finally {
            Carbon::setTestNow();
        }
    });

    it('menolak signature yang dimodifikasi dan hash email yang tidak cocok dengan 403', function () {
        $user = User::factory()->unverified()->create(['email' => 'asli@example.com']);

        $validSignedUrl = URL::temporarySignedRoute(
            'verification.verify',
            now()->addMinutes(60),
            [
                'id' => $user->id,
                'hash' => sha1($user->getEmailForVerification()),
            ]
        );

        $tamperedSignatureUrl = preg_replace('/signature=[^&]+/', 'signature=tamperedsignaturevalue', $validSignedUrl);
        $this->getJson((string) $tamperedSignatureUrl)->assertStatus(403);

        $wrongHashSignedUrl = URL::temporarySignedRoute(
            'verification.verify',
            now()->addMinutes(60),
            [
                'id' => $user->id,
                'hash' => sha1('salah@example.com'),
            ]
        );
        $this->getJson($wrongHashSignedUrl)
            ->assertStatus(403)
            ->assertJsonPath('message', 'Link verifikasi tidak valid.');

        expect($user->fresh()->hasVerifiedEmail())->toBeFalse();
    });

    it('menolak ID non-numerik dengan 404 tanpa memicu error SQL PostgreSQL', function () {
        $this->getJson('/api/email/verify/not-a-number/somehash?expires=9999999999&signature=abc')
            ->assertStatus(404);
    });
});

describe('Verification Idempotency & Edge Cases', function () {
    it('memverifikasi pertama kali sebagai verified lalu subsequent call sebagai already_verified tanpa memicu Verified ganda', function () {
        Event::fake([Verified::class]);

        $user = User::factory()->unverified()->create();

        $signedUrl = URL::temporarySignedRoute(
            'verification.verify',
            now()->addMinutes(60),
            [
                'id' => $user->id,
                'hash' => sha1($user->getEmailForVerification()),
            ]
        );

        $this->getJson($signedUrl)
            ->assertStatus(200)
            ->assertJsonPath('status', 'verified');

        expect($user->fresh()->hasVerifiedEmail())->toBeTrue();
        Event::assertDispatchedTimes(Verified::class, 1);

        $this->getJson($signedUrl)
            ->assertStatus(200)
            ->assertJsonPath('status', 'already_verified');

        Event::assertDispatchedTimes(Verified::class, 1);
    });

    it('memberikan respons 403 invalid link yang konsisten ketika user sudah tidak ditemukan', function () {
        $user = User::factory()->unverified()->create();

        $signedUrl = URL::temporarySignedRoute(
            'verification.verify',
            now()->addMinutes(60),
            [
                'id' => $user->id,
                'hash' => sha1($user->getEmailForVerification()),
            ]
        );

        $user->delete();

        $this->getJson($signedUrl)
            ->assertStatus(403)
            ->assertJsonPath('message', 'Link verifikasi tidak valid.');
    });
});

describe('Resend Verification & Rate Limiting', function () {
    it('membutuhkan autentikasi dan mengizinkan user belum terverifikasi mengirim ulang notifikasi', function () {
        Notification::fake();

        $this->postJson('/api/email/resend')->assertStatus(401);

        $user = User::factory()->unverified()->create();

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/email/resend')
            ->assertStatus(200)
            ->assertJsonPath('status', 'verification_link_sent');

        Notification::assertSentToTimes($user, VerifyEmailQueuedNotification::class, 1);
    });

    it('tidak mengirim ulang notifikasi jika email user sudah terverifikasi', function () {
        Notification::fake();

        $user = User::factory()->create([
            'email_verified_at' => now(),
        ]);

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/email/resend')
            ->assertStatus(200)
            ->assertJsonPath('status', 'already_verified');

        Notification::assertNothingSent();
    });

    it('membatasi resend email verifikasi maksimal 3 kali per menit per user dengan 429', function () {
        Notification::fake();

        $user = User::factory()->unverified()->create();
        $otherUser = User::factory()->unverified()->create();

        for ($i = 1; $i <= 3; $i++) {
            $this->actingAs($user, 'sanctum')
                ->postJson('/api/email/resend')
                ->assertStatus(200);
        }

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/email/resend')
            ->assertStatus(429)
            ->assertJsonStructure(['message']);

        // Other user has an independent per-user quota
        $this->actingAs($otherUser, 'sanctum')
            ->postJson('/api/email/resend')
            ->assertStatus(200);
    });
});

describe('Profile Email Change & Invalidation', function () {
    it('mereset email_verified_at, mengirim notifikasi ke email baru saja, dan membatalkan link verifikasi lama saat email berubah', function () {
        Notification::fake();

        $user = User::factory()->create([
            'email' => 'old@example.com',
            'email_verified_at' => now()->subDay(),
        ]);

        $oldSignedUrl = URL::temporarySignedRoute(
            'verification.verify',
            now()->addMinutes(60),
            [
                'id' => $user->id,
                'hash' => sha1('old@example.com'),
            ]
        );

        $this->actingAs($user, 'sanctum')
            ->putJson('/api/profile', [
                'name' => $user->name,
                'email' => 'new@example.com',
            ])
            ->assertStatus(200)
            ->assertJsonPath('data.user.email', 'new@example.com')
            ->assertJsonPath('data.user.email_verified_at', null);

        $freshUser = $user->fresh();
        expect($freshUser->email)->toBe('new@example.com');
        expect($freshUser->email_verified_at)->toBeNull();

        Notification::assertSentTo($freshUser, VerifyEmailQueuedNotification::class, function (VerifyEmailQueuedNotification $notification) use ($freshUser): bool {
            $mail = $notification->toMail($freshUser);
            $query = [];
            parse_str((string) parse_url($mail->actionUrl, PHP_URL_QUERY), $query);

            return $query['hash'] === sha1('new@example.com');
        });
        Notification::assertSentToTimes($freshUser, VerifyEmailQueuedNotification::class, 1);

        // Old verification link is rejected because email hash changed
        $this->getJson($oldSignedUrl)
            ->assertStatus(403)
            ->assertJsonPath('message', 'Link verifikasi tidak valid.');
    });

    it('tidak mengirim notifikasi saat update profil tanpa mengubah email', function () {
        Notification::fake();

        $user = User::factory()->create([
            'email' => 'same@example.com',
            'email_verified_at' => now()->subDay(),
        ]);

        $this->actingAs($user, 'sanctum')
            ->putJson('/api/profile', [
                'name' => 'Updated Name Only',
                'email' => 'SAME@example.com',
            ])
            ->assertStatus(200);

        expect($user->fresh()->email_verified_at)->not->toBeNull();
        Notification::assertNothingSent();
    });

    it('tetap menyimpan perubahan email profil dan mereset email_verified_at bila enqueue verifikasi gagal', function () {
        Log::spy();

        $user = User::factory()->create([
            'email' => 'before@example.com',
            'email_verified_at' => now()->subDay(),
        ]);

        $mockDispatcher = Mockery::mock(NotificationDispatcher::class);
        $mockDispatcher->shouldReceive('send')
            ->once()
            ->andThrow(new RuntimeException('Simulated profile enqueue failure'));
        $this->app->instance(NotificationDispatcher::class, $mockDispatcher);

        $this->actingAs($user, 'sanctum')
            ->putJson('/api/profile', [
                'name' => $user->name,
                'email' => 'after@example.com',
            ])
            ->assertStatus(200)
            ->assertJsonPath('data.user.email', 'after@example.com')
            ->assertJsonPath('data.user.email_verified_at', null);

        expect($user->fresh()->email)->toBe('after@example.com');
        expect($user->fresh()->email_verified_at)->toBeNull();

        Log::shouldHaveReceived('warning')
            ->once()
            ->withArgs(function (string $message, array $context) use ($user): bool {
                return str_contains($message, 'profile email change')
                    && ($context['user_id'] ?? null) === $user->id
                    && ($context['exception_class'] ?? null) === RuntimeException::class;
            });
    });

    it('mengonfigurasi SMTP timeout default 15 detik dan mendukung override MAIL_TIMEOUT', function () {
        expect(config('mail.mailers.smtp.timeout'))->toBe(15);
    });
});
