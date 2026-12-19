<?php

use App\Models\AdminAuditLog;
use App\Models\Game;
use App\Models\Product;
use App\Models\ProductProviderMapping;
use App\Models\User;
use Laravel\Sanctum\Sanctum;

function createMappingTestProduct(string $gameSlug = 'mobile-legends'): Product
{
    $game = Game::factory()->create([
        'slug' => $gameSlug.'-'.uniqid(),
        'requires_server_id' => true,
        'is_active' => true,
    ]);

    return Product::factory()->create([
        'game_id' => $game->id,
        'name' => '86 Diamonds',
        'price' => 20000,
        'base_price' => 17000,
        'is_active' => true,
    ]);
}

it('enforces admin authorization on all provider mapping endpoints', function () {
    $product = createMappingTestProduct();
    $mapping = ProductProviderMapping::create([
        'product_id' => $product->id,
        'provider' => 'iak',
        'provider_product_code' => 'ML86',
    ]);

    $this->getJson('/api/admin/provider-mappings')->assertUnauthorized();
    $this->postJson('/api/admin/provider-mappings', [])->assertUnauthorized();
    $this->getJson("/api/admin/provider-mappings/{$mapping->id}")->assertUnauthorized();
    $this->patchJson("/api/admin/provider-mappings/{$mapping->id}", [])->assertUnauthorized();
    $this->patchJson("/api/admin/provider-mappings/{$mapping->id}/status", ['is_active' => true])->assertUnauthorized();

    $customer = User::factory()->create(['role' => 'customer']);
    Sanctum::actingAs($customer);

    $this->getJson('/api/admin/provider-mappings')->assertForbidden();
    $this->postJson('/api/admin/provider-mappings', [])->assertForbidden();
    $this->getJson("/api/admin/provider-mappings/{$mapping->id}")->assertForbidden();
    $this->patchJson("/api/admin/provider-mappings/{$mapping->id}", [])->assertForbidden();
    $this->patchJson("/api/admin/provider-mappings/{$mapping->id}/status", ['is_active' => true])->assertForbidden();
});

it('creates provider mapping with inactive default, casts, relationships, and audit log', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $product = createMappingTestProduct();

    Sanctum::actingAs($admin);

    $response = $this->postJson('/api/admin/provider-mappings', [
        'product_id' => $product->id,
        'provider' => '  IAK  ',
        'provider_product_code' => ' ML_86 ',
        'provider_game_code' => '103',
        'provider_currency' => 'idr',
        'provider_cost' => '16500.00',
        'account_rules' => [
            'format' => '{userid}|{zoneid}',
            'requires_server_id' => true,
        ],
        'priority' => 2,
        'is_active' => true,
    ]);

    $response->assertCreated()
        ->assertJsonPath('data.product_id', $product->id)
        ->assertJsonPath('data.provider', 'iak')
        ->assertJsonPath('data.provider_product_code', 'ML_86')
        ->assertJsonPath('data.provider_game_code', '103')
        ->assertJsonPath('data.provider_currency', 'IDR')
        ->assertJsonPath('data.provider_cost', '16500.00')
        ->assertJsonPath('data.account_rules.format', '{userid}|{zoneid}')
        ->assertJsonPath('data.priority', 2)
        ->assertJsonPath('data.is_active', false);

    $mappingId = $response->json('data.id');
    $mapping = ProductProviderMapping::findOrFail($mappingId);

    expect($mapping->is_active)->toBeFalse()
        ->and($mapping->product->is($product))->toBeTrue()
        ->and($product->providerMappings()->count())->toBe(1)
        ->and(ProductProviderMapping::active()->count())->toBe(0)
        ->and(ProductProviderMapping::forProvider('IAK')->count())->toBe(1);

    $audit = AdminAuditLog::where('action', 'provider_mapping.created')
        ->where('target_id', $mapping->id)
        ->first();

    expect($audit)->not->toBeNull()
        ->and($audit->admin_user_id)->toBe($admin->id)
        ->and($audit->target_type)->toBe('product_provider_mapping');
});

it('rejects duplicate product and provider mapping while allowing distinct providers', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $product = createMappingTestProduct();

    Sanctum::actingAs($admin);

    $this->postJson('/api/admin/provider-mappings', [
        'product_id' => $product->id,
        'provider' => 'iak',
        'provider_product_code' => 'ML86',
    ])->assertCreated();

    $this->postJson('/api/admin/provider-mappings', [
        'product_id' => $product->id,
        'provider' => 'IAK',
        'provider_product_code' => 'ML86_DUP',
    ])->assertUnprocessable()
        ->assertJsonValidationErrors(['provider']);

    $this->postJson('/api/admin/provider-mappings', [
        'product_id' => $product->id,
        'provider' => 'other_vendor',
        'provider_product_code' => 'OV_ML86',
    ])->assertCreated();
});

it('validates provider mapping fields strictly', function (array $payload, string $expectedErrorField) {
    $admin = User::factory()->create(['role' => 'admin']);
    $product = createMappingTestProduct();

    Sanctum::actingAs($admin);

    $base = [
        'product_id' => $product->id,
        'provider' => 'iak',
        'provider_product_code' => 'ML86',
    ];

    $this->postJson('/api/admin/provider-mappings', array_merge($base, $payload))
        ->assertUnprocessable()
        ->assertJsonValidationErrors([$expectedErrorField]);
})->with([
    'missing product' => [['product_id' => 999999], 'product_id'],
    'empty provider' => [['provider' => ''], 'provider'],
    'empty product code' => [['provider_product_code' => '   '], 'provider_product_code'],
    'invalid currency' => [['provider_currency' => 'RUPIAH'], 'provider_currency'],
    'negative provider cost' => [['provider_cost' => -100], 'provider_cost'],
    'zero priority' => [['priority' => 0], 'priority'],
    'excessive priority' => [['priority' => 70000], 'priority'],
    'non-array account rules' => [['account_rules' => 'not-json-object'], 'account_rules'],
]);

it('updates, activates, deactivates, lists, and audits provider mappings', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $product = createMappingTestProduct();

    $mapping = ProductProviderMapping::create([
        'product_id' => $product->id,
        'provider' => 'iak',
        'provider_product_code' => 'ML86',
        'is_active' => false,
    ]);

    Sanctum::actingAs($admin);

    $this->getJson('/api/admin/provider-mappings?provider=iak&is_active=0&q=ML86')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $mapping->id);

    $this->getJson("/api/admin/provider-mappings/{$mapping->id}")
        ->assertOk()
        ->assertJsonPath('data.product.id', $product->id);

    $this->patchJson("/api/admin/provider-mappings/{$mapping->id}", [
        'provider_cost' => '16250.00',
        'priority' => 3,
        'provider_currency' => 'IDR',
    ])->assertOk()
        ->assertJsonPath('data.provider_cost', '16250.00')
        ->assertJsonPath('data.priority', 3);

    $updateAudit = AdminAuditLog::where('target_id', $mapping->id)
        ->where('action', 'provider_mapping.updated')
        ->firstOrFail();

    expect($updateAudit->metadata['updated_fields'])->toBe(['provider_cost', 'priority'])
        ->and($updateAudit->metadata['before'])->toBe(['provider_cost' => null, 'priority' => 1])
        ->and($updateAudit->metadata['after'])->toBe(['provider_cost' => '16250.00', 'priority' => 3]);

    // Unchanged status must not create a duplicate audit log.
    $this->patchJson("/api/admin/provider-mappings/{$mapping->id}/status", [
        'is_active' => false,
    ])->assertOk()
        ->assertJsonPath('data.is_active', false);

    $this->patchJson("/api/admin/provider-mappings/{$mapping->id}/status", [
        'is_active' => true,
    ])->assertOk()
        ->assertJsonPath('data.is_active', true);

    // Repeating same active status must not create a duplicate audit log.
    $this->patchJson("/api/admin/provider-mappings/{$mapping->id}/status", [
        'is_active' => true,
    ])->assertOk()
        ->assertJsonPath('data.is_active', true);

    $this->patchJson("/api/admin/provider-mappings/{$mapping->id}/status", [
        'is_active' => false,
    ])->assertOk()
        ->assertJsonPath('data.is_active', false);

    $logs = AdminAuditLog::where('target_id', $mapping->id)->orderBy('id')->get();

    expect($logs->pluck('action')->all())
        ->toBe([
            'provider_mapping.updated',
            'provider_mapping.activated',
            'provider_mapping.deactivated',
        ])
        ->and($logs[1]->metadata['before'])->toBe(['is_active' => false])
        ->and($logs[1]->metadata['after'])->toBe(['is_active' => true])
        ->and($logs[2]->metadata['before'])->toBe(['is_active' => true])
        ->and($logs[2]->metadata['after'])->toBe(['is_active' => false]);
});
