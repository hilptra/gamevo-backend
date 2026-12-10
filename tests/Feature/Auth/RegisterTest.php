<?php

use App\Models\User;
use Illuminate\Support\Facades\RateLimiter;

beforeEach(function () {
    RateLimiter::clear(md5('register127.0.0.1'));
});

it('berhasil register dengan data valid', function () {
    $response = $this->postJson('/api/auth/register', [
        'name' => 'Test User',
        'email' => 'test@example.com',
        'password' => 'password123',
        'password_confirmation' => 'password123',
    ]);

    $response->assertStatus(201)
        ->assertJsonPath('data.user.email', 'test@example.com')
        ->assertJsonPath('data.user.role', 'customer');

    $this->assertDatabaseHas('users', ['email' => 'test@example.com']);
});

it('tidak bisa register dengan role dipaksa jadi admin', function () {
    $response = $this->postJson('/api/auth/register', [
        'name' => 'Hacker',
        'email' => 'hacker@example.com',
        'password' => 'password123',
        'password_confirmation' => 'password123',
        'role' => 'admin',
    ]);

    $response->assertStatus(201)
        ->assertJsonPath('data.user.role', 'customer');
});

it('gagal register dengan email yang sudah terdaftar', function () {
    User::factory()->create(['email' => 'existing@example.com']);

    $response = $this->postJson('/api/auth/register', [
        'name' => 'Test',
        'email' => 'existing@example.com',
        'password' => 'password123',
        'password_confirmation' => 'password123',
    ]);

    $response->assertStatus(422)->assertJsonValidationErrors('email');
});

it('gagal register jika konfirmasi password tidak cocok', function () {
    $response = $this->postJson('/api/auth/register', [
        'name' => 'Test',
        'email' => 'test@example.com',
        'password' => 'password123',
        'password_confirmation' => 'beda123',
    ]);

    $response->assertStatus(422)->assertJsonValidationErrors('password');
});

it('mass assignment User::create mengabaikan role dan mekanisme internal tetap bisa menetapkan role', function () {
    $user = User::create([
        'name' => 'Mass Assign Test',
        'email' => 'mass@example.com',
        'password' => 'password123',
        'role' => 'admin',
    ])->refresh();

    expect($user->role)->toBe('customer');

    $user->forceFill(['role' => 'admin'])->save();
    expect($user->fresh()->role)->toBe('admin');
});

it('membatasi request registrasi melebihi 5 per menit dengan 429', function () {
    for ($i = 1; $i <= 5; $i++) {
        $this->postJson('/api/auth/register', [
            'name' => "User {$i}",
            'email' => "ratelimit{$i}@example.com",
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ])->assertStatus(201);
    }

    $this->postJson('/api/auth/register', [
        'name' => 'User 6',
        'email' => 'ratelimit6@example.com',
        'password' => 'password123',
        'password_confirmation' => 'password123',
    ])->assertStatus(429);
});