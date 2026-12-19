<?php

use App\Models\User;
use Laravel\Sanctum\TransientToken;

it('menolak change password tanpa autentikasi dengan 401 JSON', function () {
    $this->put('/api/profile/password', [
        'current_password' => 'password123',
        'password' => 'newpassword123',
        'password_confirmation' => 'newpassword123',
    ])
        ->assertStatus(401)
        ->assertHeader('content-type', 'application/json');
});

it('menolak change password dengan current_password salah dengan 422', function () {
    $user = User::factory()->create([
        'password' => bcrypt('password123'),
    ]);

    $this->actingAs($user, 'sanctum')
        ->putJson('/api/profile/password', [
            'current_password' => 'salah-password',
            'password' => 'newpassword123',
            'password_confirmation' => 'newpassword123',
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('current_password');
});

it('change password aman ketika currentAccessToken adalah TransientToken dan mencabut token API lain', function () {
    $user = User::factory()->create([
        'password' => bcrypt('password123'),
    ]);

    $existingApiToken = $user->createToken('mobile-app');

    $userWithTransient = $user->withAccessToken(new TransientToken);

    $this->actingAs($userWithTransient, 'sanctum')
        ->putJson('/api/profile/password', [
            'current_password' => 'password123',
            'password' => 'newpassword123',
            'password_confirmation' => 'newpassword123',
        ])
        ->assertStatus(200)
        ->assertJsonMissingPath('data.password');

    $this->assertDatabaseMissing('personal_access_tokens', [
        'id' => $existingApiToken->accessToken->id,
    ]);
});

it('berhasil change password mencabut token lain namun mempertahankan token aktif dan password baru bisa login', function () {
    $user = User::factory()->create([
        'email' => 'pwchange@example.com',
        'password' => bcrypt('password123'),
    ]);

    $activeToken = $user->createToken('current-device');
    $otherToken = $user->createToken('old-device');

    $this->withToken($activeToken->plainTextToken)
        ->putJson('/api/profile/password', [
            'current_password' => 'password123',
            'password' => 'newpassword123',
            'password_confirmation' => 'newpassword123',
        ])
        ->assertStatus(200);

    // Other token is revoked
    $this->app['auth']->forgetGuards();
    $this->withToken($otherToken->plainTextToken)
        ->getJson('/api/me')
        ->assertStatus(401);

    // Current active token remains valid
    $this->app['auth']->forgetGuards();
    $this->withToken($activeToken->plainTextToken)
        ->getJson('/api/me')
        ->assertStatus(200);

    // New password can authenticate
    $this->postJson('/api/auth/login', [
        'email' => 'pwchange@example.com',
        'password' => 'newpassword123',
    ])->assertStatus(200)->assertJsonStructure(['data' => ['user', 'token']]);
});
