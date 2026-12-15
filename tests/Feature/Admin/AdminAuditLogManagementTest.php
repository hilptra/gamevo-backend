<?php

use App\Models\AdminAuditLog;
use App\Models\User;

it('menolak guest dan customer mengakses endpoint admin audit logs serta tidak menyediakan mutasi', function () {
    $customer = User::factory()->create();

    $this->getJson('/api/admin/audit-logs')->assertStatus(401);
    $this->actingAs($customer, 'sanctum')->getJson('/api/admin/audit-logs')->assertStatus(403);

    $admin = User::factory()->admin()->create();
    $this->actingAs($admin, 'sanctum')->getJson('/api/admin/audit-logs')->assertStatus(200);
    $this->actingAs($admin, 'sanctum')->getJson('/api/admin/audit-logs/1')->assertStatus(404);
    $this->actingAs($admin, 'sanctum')->postJson('/api/admin/audit-logs', [])->assertStatus(405);
    $this->actingAs($admin, 'sanctum')->patchJson('/api/admin/audit-logs', [])->assertStatus(405);
    $this->actingAs($admin, 'sanctum')->deleteJson('/api/admin/audit-logs')->assertStatus(405);
});

it('mengembalikan empty list dan meta filters saat belum ada audit log', function () {
    $admin = User::factory()->admin()->create();

    $response = $this->actingAs($admin, 'sanctum')
        ->getJson('/api/admin/audit-logs')
        ->assertStatus(200)
        ->assertJsonPath('data', [])
        ->assertJsonPath('meta.total', 0)
        ->assertJsonPath('meta.filters.actions', [])
        ->assertJsonPath('meta.filters.target_types', [])
        ->assertJsonPath('meta.filters.admins', []);

    expect($response->json('meta.per_page'))->toBe(15);
});

it('menampilkan audit log terbaru terlebih dahulu dengan search, filter, date range, pagination, dan batas max per_page', function () {
    $adminA = User::factory()->admin()->create([
        'name' => 'Alpha Admin',
        'email' => 'alpha.admin@example.com',
    ]);
    $adminB = User::factory()->admin()->create([
        'name' => 'Beta Admin',
        'email' => 'beta.admin@example.com',
    ]);

    $olderLog = AdminAuditLog::create([
        'admin_user_id' => $adminA->id,
        'action' => 'game.created',
        'target_type' => 'game',
        'target_id' => 101,
        'description' => 'Membuat game 100% Promo.',
        'metadata' => [
            'after' => ['name' => 'Promo Game', 'is_active' => true],
        ],
        'ip_address' => '127.0.0.1',
        'user_agent' => 'PestTest/1.0',
        'created_at' => now()->subDays(3),
    ]);

    $newerLog = AdminAuditLog::create([
        'admin_user_id' => $adminB->id,
        'action' => 'product.updated',
        'target_type' => 'product',
        'target_id' => 202,
        'description' => 'Memperbarui produk Diamond 100.',
        'metadata' => [
            'changed_fields' => ['price'],
            'before' => ['price' => '15000.00'],
            'after' => ['price' => '16000.00'],
        ],
        'ip_address' => '127.0.0.2',
        'user_agent' => 'PestTest/2.0',
        'created_at' => now()->subDay(),
    ]);

    // Ordering newest first
    $this->actingAs($adminA, 'sanctum')
        ->getJson('/api/admin/audit-logs')
        ->assertStatus(200)
        ->assertJsonPath('data.0.id', $newerLog->id)
        ->assertJsonPath('data.1.id', $olderLog->id)
        ->assertJsonPath('meta.filters.actions', ['game.created', 'product.updated'])
        ->assertJsonPath('meta.filters.target_types', ['game', 'product']);

    // Search by actor name
    $this->actingAs($adminA, 'sanctum')
        ->getJson('/api/admin/audit-logs?q=Beta')
        ->assertStatus(200)
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $newerLog->id)
        ->assertJsonPath('data.0.admin_user.email', 'beta.admin@example.com');

    // Search with SQL wildcard literal (%)
    $this->actingAs($adminA, 'sanctum')
        ->getJson('/api/admin/audit-logs?q='.urlencode('100%'))
        ->assertStatus(200)
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $olderLog->id);

    // Search by numeric target_id
    $this->actingAs($adminA, 'sanctum')
        ->getJson('/api/admin/audit-logs?q=202')
        ->assertStatus(200)
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $newerLog->id);

    // Filter by action, admin_user_id, and target_type
    $this->actingAs($adminA, 'sanctum')
        ->getJson("/api/admin/audit-logs?action=game.created&admin_user_id={$adminA->id}&target_type=game")
        ->assertStatus(200)
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $olderLog->id);

    // Date range filter
    $from = now()->subDays(2)->toDateString();
    $to = now()->toDateString();
    $this->actingAs($adminA, 'sanctum')
        ->getJson("/api/admin/audit-logs?from={$from}&to={$to}")
        ->assertStatus(200)
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $newerLog->id);

    // Invalid date range returns 422
    $this->actingAs($adminA, 'sanctum')
        ->getJson('/api/admin/audit-logs?from=2026-12-15&to=2026-12-10')
        ->assertStatus(422);

    // Max per_page capped at 50
    for ($i = 0; $i < 55; $i++) {
        AdminAuditLog::create([
            'admin_user_id' => $adminA->id,
            'action' => 'game.status_updated',
            'target_type' => 'game',
            'target_id' => 300 + $i,
            'description' => "Bulk status update {$i}",
            'created_at' => now()->subMinutes($i),
        ]);
    }

    $cappedResponse = $this->actingAs($adminA, 'sanctum')
        ->getJson('/api/admin/audit-logs?per_page=200')
        ->assertStatus(200);

    expect($cappedResponse->json('meta.per_page'))->toBe(50);
    expect(count($cappedResponse->json('data')))->toBe(50);
});

it('mensanitasi metadata sensitif pada response tanpa mengubah catatan audit historis', function () {
    $admin = User::factory()->admin()->create();

    $rawHistoricalMetadata = [
        'changed_fields' => ['name', 'price'],
        'before' => [
            'name' => 'Old Name',
            'password' => 'secret-pass-123',
            'api_key' => 'live-api-key',
            'snap_token' => 'snap-xyz',
        ],
        'after' => [
            'name' => 'New Name',
            'server_key' => 'Mid-server-secret',
            'signature_key' => 'sig-secret',
            'idempotency_key' => 'idem-12345',
            'authorization_header' => 'Bearer abc',
            'session_cookie' => 'sess=abc',
        ],
        'raw_payload' => ['va_number' => '123456', 'signature_key' => 'abc'],
        'webhook_payload' => ['order_id' => 'ORD-1'],
        'request_payload' => ['secret' => 'x'],
        'response_payload' => ['token' => 'y'],
        'credentials' => ['client_key' => 'z'],
        'idempotency_key' => 'idem-top-level',
        'password' => 'top-level-secret',
    ];

    $log = AdminAuditLog::create([
        'admin_user_id' => $admin->id,
        'action' => 'product.updated',
        'target_type' => 'product',
        'target_id' => 99,
        'description' => 'Memperbarui produk sensitif.',
        'metadata' => $rawHistoricalMetadata,
        'ip_address' => '10.0.0.1',
        'user_agent' => 'SensitiveUserAgent/1.0',
        'created_at' => now(),
    ]);

    $response = $this->actingAs($admin, 'sanctum')
        ->getJson('/api/admin/audit-logs')
        ->assertStatus(200);

    $item = $response->json('data.0');

    expect($item)->not->toHaveKey('user_agent');
    expect($item['admin_user'])->toBe([
        'id' => $admin->id,
        'name' => $admin->name,
        'email' => $admin->email,
    ]);

    // Unallowlisted top-level metadata keys are stripped
    expect($item['metadata'])->toHaveKeys(['changed_fields', 'before', 'after']);
    expect($item['metadata'])->not->toHaveKey('raw_payload');
    expect($item['metadata'])->not->toHaveKey('webhook_payload');
    expect($item['metadata'])->not->toHaveKey('request_payload');
    expect($item['metadata'])->not->toHaveKey('response_payload');
    expect($item['metadata'])->not->toHaveKey('credentials');
    expect($item['metadata'])->not->toHaveKey('idempotency_key');
    expect($item['metadata'])->not->toHaveKey('password');

    // Nested sensitive keys inside allowed blocks are redacted
    expect($item['metadata']['before'])->toBe([
        'name' => 'Old Name',
        'password' => '[REDACTED]',
        'api_key' => '[REDACTED]',
        'snap_token' => '[REDACTED]',
    ]);
    expect($item['metadata']['after'])->toBe([
        'name' => 'New Name',
        'server_key' => '[REDACTED]',
        'signature_key' => '[REDACTED]',
        'idempotency_key' => '[REDACTED]',
        'authorization_header' => '[REDACTED]',
        'session_cookie' => '[REDACTED]',
    ]);

    // Historical database record remains untouched
    expect($log->fresh()->metadata)->toBe($rawHistoricalMetadata);
});
