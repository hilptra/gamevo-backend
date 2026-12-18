<?php

use App\Models\User;
use App\Notifications\VerifyEmailQueuedNotification;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\URL;

beforeEach(function () {
    Cache::flush();
});

it('register menyimpan email canonical lowercase tanpa whitespace dan menolak duplikat beda kapitalisasi', function () {
    $firstResponse = $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.10'])
        ->postJson('/api/auth/register', [
            'name' => 'First User',
            'email' => '  User@Example.COM  ',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ]);

    $firstResponse->assertStatus(201)
        ->assertJsonPath('data.user.email', 'user@example.com');

    $this->assertDatabaseHas('users', [
        'email' => 'user@example.com',
    ]);

    $duplicateLower = $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.11'])
        ->postJson('/api/auth/register', [
            'name' => 'Second User',
            'email' => 'user@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ]);

    $duplicateLower->assertStatus(422)
        ->assertJsonValidationErrors('email');

    $duplicateMixed = $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.12'])
        ->postJson('/api/auth/register', [
            'name' => 'Third User',
            'email' => '  USER@example.com  ',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ]);

    $duplicateMixed->assertStatus(422)
        ->assertJsonValidationErrors('email');

    expect(User::count())->toBe(1);
});

it('model User menormalisasi email secara langsung saat dibuat melalui Eloquent', function () {
    $user = User::create([
        'name' => 'Direct Eloquent',
        'email' => '  ModelDirect@Example.COM  ',
        'password' => 'password123',
    ]);

    expect($user->email)->toBe('modeldirect@example.com')
        ->and($user->fresh()->email)->toBe('modeldirect@example.com');
});

it('login case-insensitive dan dengan whitespace di awal atau akhir tetap berhasil', function () {
    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.20'])
        ->postJson('/api/auth/register', [
            'name' => 'Case Login',
            'email' => 'CaseLogin@Example.COM',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ])
        ->assertStatus(201);

    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.21'])
        ->postJson('/api/auth/login', [
            'email' => 'caselogin@example.com',
            'password' => 'password123',
        ])
        ->assertStatus(200)
        ->assertJsonPath('data.user.email', 'caselogin@example.com');

    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.22'])
        ->postJson('/api/auth/login', [
            'email' => '  CASELOGIN@Example.com  ',
            'password' => 'password123',
        ])
        ->assertStatus(200)
        ->assertJsonPath('data.user.email', 'caselogin@example.com');
});

it('forgot password dan reset password menerima variasi kapitalisasi serta whitespace', function () {
    Notification::fake();

    $user = User::factory()->create([
        'email' => 'ResetFlow@Example.COM',
        'password' => bcrypt('oldpassword123'),
    ]);

    $oldApiToken = $user->createToken('pre-reset-device');

    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.30'])
        ->postJson('/api/auth/forgot-password', [
            'email' => '  RESETFLOW@example.com  ',
        ])
        ->assertStatus(200);

    Notification::assertSentTo($user, ResetPassword::class);

    $this->assertDatabaseHas('password_reset_tokens', [
        'email' => 'resetflow@example.com',
    ]);

    $resetToken = Password::broker()->createToken($user);

    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.31'])
        ->postJson('/api/auth/reset-password', [
            'token' => $resetToken,
            'email' => '  ResetFlow@EXAMPLE.com  ',
            'password' => 'newpassword123',
            'password_confirmation' => 'newpassword123',
        ])
        ->assertStatus(200);

    expect(Hash::check('newpassword123', $user->fresh()->password))->toBeTrue()
        ->and($user->tokens()->whereKey($oldApiToken->accessToken->id)->exists())->toBeFalse();
});

it('update profile dengan perubahan kapitalisasi saja tidak mereset email_verified_at sedangkan email berbeda meresetnya', function () {
    $verifiedAt = now()->subHour()->startOfSecond();
    $user = User::factory()->create([
        'email' => 'verified@example.com',
        'email_verified_at' => $verifiedAt,
    ]);

    $this->actingAs($user, 'sanctum')
        ->putJson('/api/profile', [
            'name' => 'Updated Name',
            'email' => '  VERIFIED@Example.COM  ',
        ])
        ->assertStatus(200)
        ->assertJsonPath('data.user.email', 'verified@example.com');

    $user->refresh();
    expect($user->email)->toBe('verified@example.com')
        ->and($user->email_verified_at)->not->toBeNull()
        ->and($user->email_verified_at->equalTo($verifiedAt))->toBeTrue();

    $this->actingAs($user, 'sanctum')
        ->putJson('/api/profile', [
            'email' => '  BrandNew@Example.COM  ',
        ])
        ->assertStatus(200)
        ->assertJsonPath('data.user.email', 'brandnew@example.com');

    $user->refresh();
    expect($user->email)->toBe('brandnew@example.com')
        ->and($user->email_verified_at)->toBeNull();
});

it('update profile menolak perubahan email ke alamat milik akun lain dengan variasi kapitalisasi', function () {
    $owner = User::factory()->create(['email' => 'taken@example.com']);
    $actor = User::factory()->create(['email' => 'actor@example.com']);

    $this->actingAs($actor, 'sanctum')
        ->putJson('/api/profile', [
            'email' => '  TAKEN@Example.COM  ',
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('email');

    expect($owner->fresh()->email)->toBe('taken@example.com')
        ->and($actor->fresh()->email)->toBe('actor@example.com');
});

it('input email non-string tetap menghasilkan HTTP 422 pada seluruh endpoint auth dan profile', function (mixed $nonStringEmail) {
    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.40'])
        ->postJson('/api/auth/register', [
            'name' => 'Invalid Email Type',
            'email' => $nonStringEmail,
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('email');

    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.41'])
        ->postJson('/api/auth/login', [
            'email' => $nonStringEmail,
            'password' => 'password123',
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('email');

    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.42'])
        ->postJson('/api/auth/forgot-password', [
            'email' => $nonStringEmail,
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('email');

    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.43'])
        ->postJson('/api/auth/reset-password', [
            'token' => 'some-token',
            'email' => $nonStringEmail,
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('email');

    $user = User::factory()->create();

    $this->actingAs($user, 'sanctum')
        ->putJson('/api/profile', [
            'email' => $nonStringEmail,
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('email');
})->with([
    'array' => [['array@example.com']],
    'associative object' => [['nested' => 'obj@example.com']],
    'integer' => [123456],
    'boolean' => [true],
    'null' => [null],
]);

it('unique expression index database menolak direct insert duplikat LOWER(TRIM(email)) pada users dan password_reset_tokens', function () {
    $now = now();

    DB::table('users')->insert([
        'name' => 'Raw User One',
        'email' => 'RawDup@Example.com',
        'password' => bcrypt('password123'),
        'role' => 'customer',
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    expect(fn () => DB::transaction(fn () => DB::table('users')->insert([
        'name' => 'Raw User Lower',
        'email' => 'rawdup@example.com',
        'password' => bcrypt('password123'),
        'role' => 'customer',
        'created_at' => $now,
        'updated_at' => $now,
    ])))->toThrow(UniqueConstraintViolationException::class);

    expect(fn () => DB::transaction(fn () => DB::table('users')->insert([
        'name' => 'Raw User Whitespace',
        'email' => '  RAWDUP@EXAMPLE.COM  ',
        'password' => bcrypt('password123'),
        'role' => 'customer',
        'created_at' => $now,
        'updated_at' => $now,
    ])))->toThrow(UniqueConstraintViolationException::class);

    DB::table('password_reset_tokens')->insert([
        'email' => 'TokenDup@Example.com',
        'token' => 'hashed-token-1',
        'created_at' => $now,
    ]);

    expect(fn () => DB::transaction(fn () => DB::table('password_reset_tokens')->insert([
        'email' => 'tokendup@example.com',
        'token' => 'hashed-token-2',
        'created_at' => $now,
    ])))->toThrow(UniqueConstraintViolationException::class);

    expect(fn () => DB::transaction(fn () => DB::table('password_reset_tokens')->insert([
        'email' => '  TOKENDUP@EXAMPLE.COM  ',
        'token' => 'hashed-token-3',
        'created_at' => $now,
    ])))->toThrow(UniqueConstraintViolationException::class);
});

it('alur email verification tetap berfungsi dengan email canonical hasil normalisasi', function () {
    Notification::fake();

    $registerResponse = $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.50'])
        ->postJson('/api/auth/register', [
            'name' => 'Verify User',
            'email' => '  VerifyFlow@Example.COM  ',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ])
        ->assertStatus(201);

    $user = User::findOrFail($registerResponse->json('data.user.id'));
    expect($user->hasVerifiedEmail())->toBeFalse()
        ->and($user->email)->toBe('verifyflow@example.com');

    $this->actingAs($user, 'sanctum')
        ->postJson('/api/email/resend')
        ->assertStatus(200);

    Notification::assertSentTo($user, VerifyEmailQueuedNotification::class);

    $invalidSignedUrl = URL::temporarySignedRoute(
        'verification.verify',
        now()->addMinutes(30),
        [
            'id' => $user->id,
            'hash' => sha1('VerifyFlow@Example.COM'),
        ]
    );

    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.51'])
        ->getJson($invalidSignedUrl)
        ->assertStatus(403);

    $validSignedUrl = URL::temporarySignedRoute(
        'verification.verify',
        now()->addMinutes(30),
        [
            'id' => $user->id,
            'hash' => sha1($user->getEmailForVerification()),
        ]
    );

    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.52'])
        ->getJson($validSignedUrl)
        ->assertStatus(200);

    expect($user->fresh()->hasVerifiedEmail())->toBeTrue();
});
