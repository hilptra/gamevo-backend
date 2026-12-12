<?php

use App\Models\User;
use Laravel\Sanctum\TransientToken;

it('berhasil login dengan kredensial benar', function () {
    User::factory()->create([
        'email' => 'test@example.com',
        'password' => bcrypt('password123'),
    ]);

    $response = $this->postJson('/api/auth/login', [
        'email' => 'test@example.com',
        'password' => 'password123',
    ]);

    $response->assertStatus(200)->assertJsonStructure(['data' => ['user', 'token']]);
});

it('gagal login dengan password salah', function () {
    User::factory()->create([
        'email' => 'test@example.com',
        'password' => bcrypt('password123'),
    ]);

    $response = $this->postJson('/api/auth/login', [
        'email' => 'test@example.com',
        'password' => 'salah',
    ]);

    $response->assertStatus(401);
});

it('user yang login bisa mengakses endpoint /me', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user, 'sanctum')->getJson('/api/me');

    $response->assertStatus(200)->assertJsonPath('data.user.id', $user->id);
});

it('tanpa token tidak bisa mengakses endpoint terproteksi', function () {
    $response = $this->getJson('/api/me');

    $response->assertStatus(401);
});

it('berhasil logout menghapus token dari database', function () {
    $user = User::factory()->create();
    $token = $user->createToken('test');
    $plainTextToken = $token->plainTextToken;
    $tokenId = $token->accessToken->id;

    $this->withHeaders(['Authorization' => "Bearer {$plainTextToken}"])
        ->postJson('/api/auth/logout')
        ->assertStatus(200);

    $this->assertDatabaseMissing('personal_access_tokens', [
        'id' => $tokenId,
    ]);
});

it('logout hanya mencabut PersonalAccessToken aktif dan tidak menghapus token perangkat lain', function () {
    $user = User::factory()->create();
    $currentToken = $user->createToken('device-a');
    $otherToken = $user->createToken('device-b');

    $this->withToken($currentToken->plainTextToken)
        ->postJson('/api/auth/logout')
        ->assertStatus(200)
        ->assertExactJson([
            'message' => 'Logout Berhasil',
        ]);

    $this->assertDatabaseMissing('personal_access_tokens', [
        'id' => $currentToken->accessToken->id,
    ]);
    $this->assertDatabaseHas('personal_access_tokens', [
        'id' => $otherToken->accessToken->id,
    ]);

    $this->app['auth']->forgetGuards();

    $this->withToken($currentToken->plainTextToken)
        ->getJson('/api/me')
        ->assertStatus(401);

    $this->app['auth']->forgetGuards();

    $this->withToken($otherToken->plainTextToken)
        ->getJson('/api/me')
        ->assertStatus(200);
});

it('logout aman ketika currentAccessToken berupa TransientToken tanpa menghapus token API pengguna', function () {
    $user = User::factory()->create();
    $existingApiToken = $user->createToken('mobile-app');

    $userWithTransient = $user->withAccessToken(new TransientToken);

    $this->actingAs($userWithTransient, 'sanctum')
        ->postJson('/api/auth/logout')
        ->assertStatus(200)
        ->assertExactJson([
            'message' => 'Logout Berhasil',
        ]);

    $this->assertDatabaseHas('personal_access_tokens', [
        'id' => $existingApiToken->accessToken->id,
    ]);
});
