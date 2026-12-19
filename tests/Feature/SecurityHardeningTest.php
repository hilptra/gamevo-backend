<?php

use App\Models\PaymentWebhookLog;
use App\Models\User;

it('route /api/user sudah dihapus sementara /api/me tetap mengembalikan profil tanpa data sensitif', function () {
    $user = User::factory()->create();

    $this->actingAs($user, 'sanctum')
        ->getJson('/api/user')
        ->assertStatus(404);

    $this->actingAs($user, 'sanctum')
        ->getJson('/api/me')
        ->assertStatus(200)
        ->assertJsonPath('data.user.id', $user->id)
        ->assertJsonMissingPath('data.user.password')
        ->assertJsonMissingPath('data.user.remember_token');
});

it('mengubah email me-reset email_verified_at sedangkan update nama mempertahankannya', function () {
    $verifiedAt = now()->subDay();
    $user = User::factory()->create([
        'email' => 'lama@example.com',
        'email_verified_at' => $verifiedAt,
    ]);

    // Update name only: email_verified_at preserved
    $this->actingAs($user, 'sanctum')
        ->putJson('/api/profile', [
            'name' => 'Nama Baru',
            'email_verified_at' => now()->toIso8601String(),
        ])
        ->assertStatus(200);

    expect($user->fresh()->name)->toBe('Nama Baru');
    expect($user->fresh()->email_verified_at)->not->toBeNull();

    // Update email: email_verified_at reset to null even if client tries mass-assigning it
    $this->actingAs($user, 'sanctum')
        ->putJson('/api/profile', [
            'email' => 'baru@example.com',
            'email_verified_at' => now()->toIso8601String(),
        ])
        ->assertStatus(200);

    expect($user->fresh()->email)->toBe('baru@example.com');
    expect($user->fresh()->email_verified_at)->toBeNull();
});

it('endpoint API selalu mengembalikan JSON meski tanpa header Accept dan web route tetap HTML', function () {
    $this->get('/api/me')
        ->assertStatus(401)
        ->assertHeader('content-type', 'application/json')
        ->assertJsonStructure(['message']);

    $this->get('/api/games/tidak-ada')
        ->assertStatus(404)
        ->assertHeader('content-type', 'application/json');

    $webResponse = $this->get('/');
    $webResponse->assertStatus(200);
    expect($webResponse->headers->get('content-type'))->toContain('text/html');
});

it('webhook menolak payload terlalu besar dengan 413 sebelum menyimpan log', function () {
    $oversized = str_repeat('a', 70000);

    $this->call('POST', '/api/webhooks/payment', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
    ], json_encode(['data' => $oversized]))
        ->assertStatus(413);

    expect(PaymentWebhookLog::count())->toBe(0);
});

it('webhook dengan payload tidak lengkap menyimpan diagnostik minimal dan mengembalikan 422', function () {
    $this->postJson('/api/webhooks/payment', [
        'order_id' => 'ORD-INC-001',
        'unexpected_secret_blob' => 'should-not-be-stored-raw',
    ])->assertStatus(422);

    $log = PaymentWebhookLog::first();
    expect($log)->not->toBeNull();
    expect($log->signature_valid)->toBeFalse();
    expect($log->payload['_error'] ?? null)->toBe('missing_or_invalid_required_fields');
    expect($log->payload)->not->toHaveKey('unexpected_secret_blob');
});
