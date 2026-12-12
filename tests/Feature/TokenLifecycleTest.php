<?php

use App\Models\User;
use Illuminate\Support\Facades\Password;

it('token yang melewati SANCTUM_EXPIRATION ditolak 401 saat mengakses /api/me', function () {
    config()->set('sanctum.expiration', 60);

    $user = User::factory()->create();
    $token = $user->createToken('expired-token');

    $token->accessToken->forceFill([
        'created_at' => now()->subMinutes(61),
    ])->save();

    $this->withToken($token->plainTextToken)
        ->getJson('/api/me')
        ->assertStatus(401);
});

it('token setelah logout tidak dapat digunakan kembali untuk mengakses /api/me', function () {
    $user = User::factory()->create();
    $token = $user->createToken('logout-token');

    $this->withToken($token->plainTextToken)
        ->postJson('/api/auth/logout')
        ->assertStatus(200);

    $this->app['auth']->forgetGuards();

    $this->withToken($token->plainTextToken)
        ->getJson('/api/me')
        ->assertStatus(401);
});

it('token lama setelah change password tidak dapat digunakan kembali', function () {
    $user = User::factory()->create([
        'password' => bcrypt('password123'),
    ]);

    $currentToken = $user->createToken('current');
    $revokedToken = $user->createToken('revoked');

    $this->withToken($currentToken->plainTextToken)
        ->putJson('/api/profile/password', [
            'current_password' => 'password123',
            'password' => 'updated12345',
            'password_confirmation' => 'updated12345',
        ])
        ->assertStatus(200);

    $this->app['auth']->forgetGuards();

    $this->withToken($revokedToken->plainTextToken)
        ->getJson('/api/me')
        ->assertStatus(401);
});

it('token setelah password reset tidak dapat digunakan kembali', function () {
    $user = User::factory()->create([
        'email' => 'resetsec@example.com',
        'password' => bcrypt('password123'),
    ]);

    $tokenBeforeReset = $user->createToken('before-reset');
    $resetToken = Password::createToken($user);

    $this->postJson('/api/auth/reset-password', [
        'token' => $resetToken,
        'email' => 'resetsec@example.com',
        'password' => 'newreset123',
        'password_confirmation' => 'newreset123',
    ])->assertStatus(200);

    $this->app['auth']->forgetGuards();

    $this->withToken($tokenBeforeReset->plainTextToken)
        ->getJson('/api/me')
        ->assertStatus(401);
});
