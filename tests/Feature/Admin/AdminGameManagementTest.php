<?php

use App\Models\AdminAuditLog;
use App\Models\Game;
use App\Models\Genre;
use App\Models\Order;
use App\Models\Platform;
use App\Models\Product;
use App\Models\Tag;
use App\Models\User;

it('menolak guest mengakses seluruh endpoint admin games dengan HTTP 401', function () {
    $game = Game::factory()->create();

    $this->getJson('/api/admin/games')->assertStatus(401);
    $this->postJson('/api/admin/games', ['name' => 'Guest Game'])->assertStatus(401);
    $this->getJson("/api/admin/games/{$game->id}")->assertStatus(401);
    $this->putJson("/api/admin/games/{$game->id}", ['name' => 'Updated'])->assertStatus(401);
    $this->patchJson("/api/admin/games/{$game->id}/status", ['is_active' => false])->assertStatus(401);
    $this->deleteJson("/api/admin/games/{$game->id}")->assertStatus(401);
});

it('menolak user customer mengakses seluruh endpoint admin games dengan HTTP 403', function () {
    $customer = User::factory()->create();
    $game = Game::factory()->create();

    $this->actingAs($customer, 'sanctum')->getJson('/api/admin/games')->assertStatus(403);
    $this->actingAs($customer, 'sanctum')->postJson('/api/admin/games', ['name' => 'Customer Game'])->assertStatus(403);
    $this->actingAs($customer, 'sanctum')->getJson("/api/admin/games/{$game->id}")->assertStatus(403);
    $this->actingAs($customer, 'sanctum')->putJson("/api/admin/games/{$game->id}", ['name' => 'Updated'])->assertStatus(403);
    $this->actingAs($customer, 'sanctum')->patchJson("/api/admin/games/{$game->id}/status", ['is_active' => false])->assertStatus(403);
    $this->actingAs($customer, 'sanctum')->deleteJson("/api/admin/games/{$game->id}")->assertStatus(403);
});

it('menampilkan daftar game aktif dan nonaktif beserta filter, search, pagination, dan metadata taxonomy', function () {
    $admin = User::factory()->admin()->create();

    $mobile = Platform::create(['name' => 'Mobile', 'slug' => 'mobile', 'sort_order' => 1, 'is_active' => true]);
    $pc = Platform::create(['name' => 'PC', 'slug' => 'pc', 'sort_order' => 2, 'is_active' => true]);
    $rpg = Genre::create(['name' => 'RPG', 'slug' => 'rpg', 'sort_order' => 1, 'is_active' => true]);
    $popular = Tag::create(['name' => 'Popular', 'slug' => 'popular', 'sort_order' => 1, 'is_active' => true]);

    $alpha = Game::factory()->create(['name' => 'Alpha Legends', 'slug' => 'alpha-legends', 'is_active' => true]);
    $beta = Game::factory()->create(['name' => 'Beta Quest', 'slug' => 'beta-quest-custom', 'is_active' => false]);
    $gamma = Game::factory()->create(['name' => 'Gamma Arena', 'slug' => 'gamma-arena', 'is_active' => true]);

    $alpha->platforms()->sync([$mobile->id]);
    $alpha->genres()->sync([$rpg->id]);
    $alpha->tags()->sync([$popular->id]);
    $beta->platforms()->sync([$pc->id]);

    Product::factory()->count(2)->create(['game_id' => $alpha->id]);

    // List all (active + inactive), deterministic order (name ASC, id ASC), pagination
    $response = $this->actingAs($admin, 'sanctum')
        ->getJson('/api/admin/games?per_page=2&page=1')
        ->assertStatus(200)
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('meta.total', 3)
        ->assertJsonPath('meta.per_page', 2)
        ->assertJsonPath('data.0.slug', 'alpha-legends')
        ->assertJsonPath('data.0.products_count', 2)
        ->assertJsonPath('data.1.slug', 'beta-quest-custom')
        ->assertJsonPath('data.1.is_active', false);

    expect($response->json('meta.filters.platforms'))->toHaveCount(2);
    expect($response->json('meta.filters.genres'))->toHaveCount(1);
    expect($response->json('meta.filters.tags'))->toHaveCount(1);

    // Search by slug
    $this->actingAs($admin, 'sanctum')
        ->getJson('/api/admin/games?q=quest-custom')
        ->assertStatus(200)
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $beta->id);

    // Filter by is_active=false
    $this->actingAs($admin, 'sanctum')
        ->getJson('/api/admin/games?is_active=false')
        ->assertStatus(200)
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $beta->id);

    // Filter by taxonomy
    $this->actingAs($admin, 'sanctum')
        ->getJson('/api/admin/games?platform=mobile&genre=rpg&tag=popular')
        ->assertStatus(200)
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $alpha->id);

    expect($gamma->id)->toBeGreaterThan(0);
});

it('mengembalikan detail game termasuk taxonomy ids dan menolak route non-numerik', function () {
    $admin = User::factory()->admin()->create();
    $platform = Platform::create(['name' => 'Mobile', 'slug' => 'mobile', 'sort_order' => 1, 'is_active' => true]);
    $game = Game::factory()->create(['is_active' => false]);
    $game->platforms()->sync([$platform->id]);

    $this->actingAs($admin, 'sanctum')
        ->getJson("/api/admin/games/{$game->id}")
        ->assertStatus(200)
        ->assertJsonPath('data.id', $game->id)
        ->assertJsonPath('data.is_active', false)
        ->assertJsonPath('data.platform_ids.0', $platform->id);

    $this->actingAs($admin, 'sanctum')
        ->getJson('/api/admin/games/not-a-number')
        ->assertStatus(404);
});

it('dapat membuat game baru dengan taxonomy sync, auto-slug unik, dan mencatat audit log', function () {
    $admin = User::factory()->admin()->create();
    $platform = Platform::create(['name' => 'Mobile', 'slug' => 'mobile', 'sort_order' => 1, 'is_active' => true]);
    $genre = Genre::create(['name' => 'MOBA', 'slug' => 'moba', 'sort_order' => 1, 'is_active' => true]);
    $tag = Tag::create(['name' => 'Trending', 'slug' => 'trending', 'sort_order' => 1, 'is_active' => true]);

    Game::factory()->create(['name' => 'Starlight Clash', 'slug' => 'starlight-clash']);

    $response = $this->actingAs($admin, 'sanctum')
        ->postJson('/api/admin/games', [
            'name' => 'Starlight Clash',
            'thumbnail' => '/images/games/starlight-clash.webp',
            'requires_server_id' => true,
            'is_active' => true,
            'platform_ids' => [$platform->id],
            'genre_ids' => [$genre->id],
            'tag_ids' => [$tag->id],
        ])
        ->assertStatus(201)
        ->assertJsonPath('data.slug', 'starlight-clash-2')
        ->assertJsonPath('data.requires_server_id', true)
        ->assertJsonPath('data.is_active', true)
        ->assertJsonPath('data.platform_ids.0', $platform->id)
        ->assertJsonPath('data.genre_ids.0', $genre->id)
        ->assertJsonPath('data.tag_ids.0', $tag->id);

    $createdId = $response->json('data.id');

    $audit = AdminAuditLog::query()
        ->where('action', 'game.created')
        ->where('target_type', 'game')
        ->where('target_id', $createdId)
        ->first();

    expect($audit)->not->toBeNull();
    expect($audit->admin_user_id)->toBe($admin->id);

    // Long name (255 chars) auto-slug collision stays within 255 chars
    $longName = str_repeat('a', 255);
    $firstLong = $this->actingAs($admin, 'sanctum')
        ->postJson('/api/admin/games', ['name' => $longName])
        ->assertStatus(201);
    $secondLong = $this->actingAs($admin, 'sanctum')
        ->postJson('/api/admin/games', ['name' => $longName])
        ->assertStatus(201);

    expect(strlen($firstLong->json('data.slug')))->toBeLessThanOrEqual(255);
    expect(strlen($secondLong->json('data.slug')))->toBeLessThanOrEqual(255);
    expect($secondLong->json('data.slug'))->toEndWith('-2');
});

it('dapat melakukan partial update tanpa menghapus relasi taxonomy yang tidak dikirim dan mencatat audit log', function () {
    $admin = User::factory()->admin()->create();
    $platform1 = Platform::create(['name' => 'Mobile', 'slug' => 'mobile', 'sort_order' => 1, 'is_active' => true]);
    $platform2 = Platform::create(['name' => 'PC', 'slug' => 'pc', 'sort_order' => 2, 'is_active' => true]);
    $genre = Genre::create(['name' => 'RPG', 'slug' => 'rpg', 'sort_order' => 1, 'is_active' => true]);

    $game = Game::factory()->create([
        'name' => 'Old Name',
        'slug' => 'old-name',
        'requires_server_id' => false,
    ]);
    $game->platforms()->sync([$platform1->id]);
    $game->genres()->sync([$genre->id]);

    // Partial update: only name & platform_ids; genre_ids omitted so it must be preserved
    $this->actingAs($admin, 'sanctum')
        ->patchJson("/api/admin/games/{$game->id}", [
            'name' => 'New Name',
            'platform_ids' => [$platform2->id],
        ])
        ->assertStatus(200)
        ->assertJsonPath('data.name', 'New Name')
        ->assertJsonPath('data.slug', 'old-name')
        ->assertJsonPath('data.platform_ids', [$platform2->id])
        ->assertJsonPath('data.genre_ids', [$genre->id]);

    $audit = AdminAuditLog::query()
        ->where('action', 'game.updated')
        ->where('target_id', $game->id)
        ->latest('id')
        ->first();

    expect($audit)->not->toBeNull();
    expect($audit->metadata['before']['name'])->toBe('Old Name');
    expect($audit->metadata['after']['name'])->toBe('New Name');
});

it('menolak input tidak valid pada create dan update game', function () {
    $admin = User::factory()->admin()->create();
    $existing = Game::factory()->create(['slug' => 'existing-slug']);
    $other = Game::factory()->create(['slug' => 'other-slug']);

    // Missing required name
    $this->actingAs($admin, 'sanctum')
        ->postJson('/api/admin/games', [])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['name']);

    // Duplicate slug
    $this->actingAs($admin, 'sanctum')
        ->postJson('/api/admin/games', ['name' => 'Test', 'slug' => 'existing-slug'])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['slug']);

    // Update duplicate slug on another game
    $this->actingAs($admin, 'sanctum')
        ->putJson("/api/admin/games/{$other->id}", ['slug' => $existing->slug])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['slug']);

    // Invalid slug format
    $this->actingAs($admin, 'sanctum')
        ->postJson('/api/admin/games', ['name' => 'Test', 'slug' => 'Invalid Slug!'])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['slug']);

    // Invalid thumbnails
    foreach (['//evil.com/x.png', '/images/../secret.png', "/images/games/bad\n.png", 'C:\\games\\a.png', 'ftp://cdn.test/a.png', 'games/a.png'] as $badThumb) {
        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/admin/games', ['name' => 'Test', 'thumbnail' => $badThumb])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['thumbnail']);
    }

    // Invalid taxonomy ID & boolean
    $this->actingAs($admin, 'sanctum')
        ->postJson('/api/admin/games', [
            'name' => 'Test',
            'requires_server_id' => 'bukan-boolean',
            'is_active' => 'bukan-boolean',
            'platform_ids' => [999999],
            'genre_ids' => [999999],
            'tag_ids' => [999999],
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['requires_server_id', 'is_active', 'platform_ids.0', 'genre_ids.0', 'tag_ids.0']);
});

it('mengubah status game secara eksplisit dan idempotent tanpa audit log duplikat', function () {
    $admin = User::factory()->admin()->create();
    $game = Game::factory()->create(['is_active' => true]);

    // Idempotent call with same status: no audit log created
    $this->actingAs($admin, 'sanctum')
        ->patchJson("/api/admin/games/{$game->id}/status", ['is_active' => true])
        ->assertStatus(200)
        ->assertJsonPath('data.is_active', true);

    expect(AdminAuditLog::where('action', 'game.status_updated')->where('target_id', $game->id)->count())->toBe(0);

    // Deactivate
    $this->actingAs($admin, 'sanctum')
        ->patchJson("/api/admin/games/{$game->id}/status", ['is_active' => false])
        ->assertStatus(200)
        ->assertJsonPath('data.is_active', false);

    expect(AdminAuditLog::where('action', 'game.status_updated')->where('target_id', $game->id)->count())->toBe(1);
    expect($game->fresh()->is_active)->toBeFalse();
});

it('melindungi penghapusan game yang memiliki produk atau order historis dan mengizinkan hapus game kosong', function () {
    $admin = User::factory()->admin()->create();
    $customer = User::factory()->create();

    $gameWithProduct = Game::factory()->create(['name' => 'Protected Game', 'slug' => 'protected-game']);
    $product = Product::factory()->create(['game_id' => $gameWithProduct->id]);
    $order = Order::create([
        'order_number' => 'ORD-GAME-DEL-1',
        'user_id' => $customer->id,
        'product_id' => $product->id,
        'game_account_id' => '123456',
        'product_name_snapshot' => $product->name,
        'price_snapshot' => $product->price,
        'status' => 'pending',
    ]);

    $this->actingAs($admin, 'sanctum')
        ->deleteJson("/api/admin/games/{$gameWithProduct->id}")
        ->assertStatus(409);

    expect(Game::find($gameWithProduct->id))->not->toBeNull();
    expect(Product::find($product->id))->not->toBeNull();
    expect(Order::find($order->id))->not->toBeNull();
    expect(AdminAuditLog::where('action', 'game.deleted')->where('target_id', $gameWithProduct->id)->count())->toBe(0);

    // Game without products can be deleted
    $emptyGame = Game::factory()->create(['name' => 'Empty Game', 'slug' => 'empty-game']);

    $this->actingAs($admin, 'sanctum')
        ->deleteJson("/api/admin/games/{$emptyGame->id}")
        ->assertStatus(200);

    expect(Game::find($emptyGame->id))->toBeNull();
    expect(AdminAuditLog::where('action', 'game.deleted')->where('target_id', $emptyGame->id)->count())->toBe(1);
});

it('menjaga kompatibilitas katalog publik saat game dinonaktifkan tanpa mengubah kontrak GameResource', function () {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create();

    $game = Game::factory()->create([
        'name' => 'Public Game',
        'slug' => 'public-game',
        'requires_server_id' => false,
        'is_active' => true,
    ]);

    // Active game appears in public catalog and lacks admin-only fields
    $publicList = $this->getJson('/api/games')->assertStatus(200);
    expect(collect($publicList->json('data'))->pluck('slug'))->toContain('public-game');
    expect($publicList->json('data.0'))->not->toHaveKey('is_active');

    // Deactivate via admin API
    $this->actingAs($admin, 'sanctum')
        ->patchJson("/api/admin/games/{$game->id}/status", ['is_active' => false])
        ->assertStatus(200);

    // Disappears from public catalog, detail returns 404, account validation returns 404
    $afterList = $this->getJson('/api/games')->assertStatus(200);
    expect(collect($afterList->json('data'))->pluck('slug'))->not->toContain('public-game');

    $this->getJson('/api/games/public-game')->assertStatus(404);

    $this->actingAs($user, 'sanctum')
        ->postJson("/api/games/{$game->id}/validate-account", ['game_account_id' => '12345'])
        ->assertStatus(404);
});
