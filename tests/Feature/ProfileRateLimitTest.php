<?php

use App\Models\User;
use Illuminate\Support\Facades\Hash;

it('membatasi percobaan ubah password maksimal 6 kali per menit dan tetap memvalidasi otentikasi', function () {
    $this->putJson('/api/profile/password', [
        'current_password' => 'OldPass123!',
        'password' => 'NewPass123!',
        'password_confirmation' => 'NewPass123!',
    ])->assertStatus(401);

    $user = User::factory()->create([
        'password' => Hash::make('OldPass123!'),
    ]);

    // 5 failed attempts with wrong current_password return 422
    for ($i = 0; $i < 5; $i++) {
        $this->actingAs($user, 'sanctum')
            ->putJson('/api/profile/password', [
                'current_password' => 'WrongPass123!',
                'password' => 'NewPass123!',
                'password_confirmation' => 'NewPass123!',
            ])
            ->assertStatus(422);
    }

    // 6th attempt within limit with valid payload succeeds
    $this->actingAs($user, 'sanctum')
        ->putJson('/api/profile/password', [
            'current_password' => 'OldPass123!',
            'password' => 'NewPass123!',
            'password_confirmation' => 'NewPass123!',
        ])
        ->assertStatus(200);

    // 7th attempt exceeds 6/min limit and returns 429
    $this->actingAs($user, 'sanctum')
        ->putJson('/api/profile/password', [
            'current_password' => 'NewPass123!',
            'password' => 'AnotherPass123!',
            'password_confirmation' => 'AnotherPass123!',
        ])
        ->assertStatus(429);
});

it('membatasi endpoint me dan update profile pada 30 request per menit', function () {
    $user = User::factory()->create();

    for ($i = 0; $i < 30; $i++) {
        $this->actingAs($user, 'sanctum')
            ->getJson('/api/me')
            ->assertStatus(200);
    }

    $this->actingAs($user, 'sanctum')
        ->getJson('/api/me')
        ->assertStatus(429);

    $this->actingAs($user, 'sanctum')
        ->putJson('/api/profile', ['name' => 'Updated Name'])
        ->assertStatus(429);
});
