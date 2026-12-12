<?php

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;

beforeEach(function () {
    Cache::flush();
});

function buildEmailWithLength(int $length): string
{
    $localPart = str_repeat('a', 60);
    $fixedLabels = '@'.str_repeat('b', 60).'.'.str_repeat('c', 60).'.'.str_repeat('d', 60).'.';
    $suffix = '.com';
    $remaining = $length - strlen($localPart.$fixedLabels.$suffix);

    return $localPart.$fixedLabels.str_repeat('e', $remaining).$suffix;
}

it('menolak password bertipe array atau integer pada reset password dengan 422', function (mixed $invalidPassword) {
    $user = User::factory()->create(['email' => 'reset-invalid-type@example.com']);
    $token = Password::broker()->createToken($user);

    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.10'])
        ->postJson('/api/auth/reset-password', [
            'token' => $token,
            'email' => $user->email,
            'password' => $invalidPassword,
            'password_confirmation' => $invalidPassword,
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('password');
})->with([
    'array payload 8 elemen' => [['a', 'b', 'c', 'd', 'e', 'f', 'g', 'h']],
    'array payload tunggal' => [['secret123']],
    'integer pendek >= 8' => [9],
]);

it('menolak email lebih dari 255 karakter pada forgot password, reset password, dan update profile', function () {
    $oversizedEmail = buildEmailWithLength(256);
    expect(strlen($oversizedEmail))->toBe(256);

    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.20'])
        ->postJson('/api/auth/forgot-password', [
            'email' => $oversizedEmail,
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('email');

    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.21'])
        ->postJson('/api/auth/reset-password', [
            'token' => 'dummy-token',
            'email' => $oversizedEmail,
            'password' => 'newpassword123',
            'password_confirmation' => 'newpassword123',
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('email');

    $user = User::factory()->create(['email' => 'profile-limit@example.com']);

    $this->actingAs($user, 'sanctum')
        ->putJson('/api/profile', [
            'email' => $oversizedEmail,
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('email');
});

it('tetap menerima input valid termasuk email 255 karakter pada forgot password, reset password, dan update profile', function () {
    $maxValidEmail = buildEmailWithLength(255);
    expect(strlen($maxValidEmail))->toBe(255);

    $user = User::factory()->create([
        'email' => 'valid-reset@example.com',
        'password' => bcrypt('oldpassword123'),
    ]);

    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.30'])
        ->postJson('/api/auth/forgot-password', [
            'email' => $user->email,
        ])
        ->assertStatus(200);

    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.31'])
        ->postJson('/api/auth/forgot-password', [
            'email' => $maxValidEmail,
        ])
        ->assertStatus(200);

    $token = Password::broker()->createToken($user);

    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.32'])
        ->postJson('/api/auth/reset-password', [
            'token' => $token,
            'email' => $user->email,
            'password' => 'newpassword123',
            'password_confirmation' => 'newpassword123',
        ])
        ->assertStatus(200);

    expect(Hash::check('newpassword123', $user->fresh()->password))->toBeTrue();

    $this->actingAs($user, 'sanctum')
        ->putJson('/api/profile', [
            'name' => 'Updated Name',
            'email' => $maxValidEmail,
        ])
        ->assertStatus(200)
        ->assertJsonPath('data.user.email', $maxValidEmail);

    expect($user->fresh()->email)->toBe($maxValidEmail);
});
