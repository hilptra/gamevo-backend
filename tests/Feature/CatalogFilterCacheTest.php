<?php

use App\Enums\ProductType;
use App\Models\Game;
use App\Models\Genre;
use App\Models\Order;
use App\Models\Platform;
use App\Models\Product;
use App\Models\Tag;
use App\Models\User;
use App\Services\Admin\AdminAuditLogger;
use App\Services\Catalog\CatalogQueryService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/**
 * Execute callback while capturing executed SQL queries.
 *
 * @return array{result: mixed, total_queries: int, metadata_queries: int, queries: list<string>}
 */
function captureCatalogQueries(callable $callback): array
{
    DB::flushQueryLog();
    DB::enableQueryLog();

    try {
        $result = $callback();
    } finally {
        $log = DB::getQueryLog();
        DB::disableQueryLog();
        DB::flushQueryLog();
    }

    $queries = array_map(static fn (array $entry): string => $entry['query'], $log);
    $metadataQueries = array_values(array_filter(
        $queries,
        static fn (string $sql): bool => preg_match('/from ["`]?(platforms|genres|tags)["`]? where/i', $sql) === 1
    ));

    return [
        'result' => $result,
        'total_queries' => count($queries),
        'metadata_queries' => count($metadataQueries),
        'queries' => $queries,
    ];
}

it('melakukan query metadata pada request pertama lalu menggunakan cache pada request berikutnya dengan struktur identik', function () {
    $this->seed(DatabaseSeeder::class);
    Cache::forget(CatalogQueryService::ACTIVE_FILTER_OPTIONS_CACHE_KEY);

    $uncachedDirect = app(CatalogQueryService::class)->getActiveFilterOptions();
    Cache::forget(CatalogQueryService::ACTIVE_FILTER_OPTIONS_CACHE_KEY);

    expect(Cache::has(CatalogQueryService::ACTIVE_FILTER_OPTIONS_CACHE_KEY))->toBeFalse();

    $first = captureCatalogQueries(fn () => $this->getJson('/api/games')->assertOk());

    expect($first['metadata_queries'])->toBe(3)
        ->and($first['total_queries'])->toBe(7)
        ->and(Cache::has(CatalogQueryService::ACTIVE_FILTER_OPTIONS_CACHE_KEY))->toBeTrue();

    $second = captureCatalogQueries(fn () => $this->getJson('/api/games')->assertOk());

    expect($second['metadata_queries'])->toBe(0)
        ->and($second['total_queries'])->toBe(4);

    $filtered = captureCatalogQueries(fn () => $this->getJson('/api/games?platform=mobile')->assertOk());

    expect($filtered['metadata_queries'])->toBe(0);

    expect($first['result']->json('meta.filters'))->toBe($uncachedDirect)
        ->and($second['result']->json('meta.filters'))->toBe($first['result']->json('meta.filters'))
        ->and($filtered['result']->json('meta.filters'))->toBe($first['result']->json('meta.filters'))
        ->and($second['result']->json())->toBe($first['result']->json());
});

it('menginvalidasi cache filter saat game dibuat, diperbarui, diubah statusnya, atau dihapus oleh admin', function () {
    $admin = User::factory()->admin()->create();
    $mobile = Platform::create(['name' => 'Mobile', 'slug' => 'mobile', 'sort_order' => 1, 'is_active' => true]);

    $warmCatalog = function (): void {
        Cache::forget(CatalogQueryService::ACTIVE_FILTER_OPTIONS_CACHE_KEY);
        $this->getJson('/api/games')->assertOk();
        expect(Cache::has(CatalogQueryService::ACTIVE_FILTER_OPTIONS_CACHE_KEY))->toBeTrue();
    };

    // 1. Create game
    $warmCatalog();
    $createResponse = $this->actingAs($admin, 'sanctum')
        ->postJson('/api/admin/games', [
            'name' => 'Cache Invalidator Game',
            'slug' => 'cache-invalidator-game',
            'platform_ids' => [$mobile->id],
            'is_active' => true,
        ])
        ->assertStatus(201);

    $gameId = (int) $createResponse->json('data.id');
    expect(Cache::has(CatalogQueryService::ACTIVE_FILTER_OPTIONS_CACHE_KEY))->toBeFalse();

    // 2. Update game
    $warmCatalog();
    $this->actingAs($admin, 'sanctum')
        ->putJson("/api/admin/games/{$gameId}", [
            'name' => 'Cache Invalidator Game Renamed',
        ])
        ->assertOk();
    expect(Cache::has(CatalogQueryService::ACTIVE_FILTER_OPTIONS_CACHE_KEY))->toBeFalse();

    // 3. No-op status update preserves cache
    $warmCatalog();
    $this->actingAs($admin, 'sanctum')
        ->patchJson("/api/admin/games/{$gameId}/status", [
            'is_active' => true,
        ])
        ->assertOk();
    expect(Cache::has(CatalogQueryService::ACTIVE_FILTER_OPTIONS_CACHE_KEY))->toBeTrue();

    // 4. Actual deactivation + reactivation invalidate cache
    $this->actingAs($admin, 'sanctum')
        ->patchJson("/api/admin/games/{$gameId}/status", [
            'is_active' => false,
        ])
        ->assertOk();
    expect(Cache::has(CatalogQueryService::ACTIVE_FILTER_OPTIONS_CACHE_KEY))->toBeFalse();

    $warmCatalog();
    $this->actingAs($admin, 'sanctum')
        ->patchJson("/api/admin/games/{$gameId}/status", [
            'is_active' => true,
        ])
        ->assertOk();
    expect(Cache::has(CatalogQueryService::ACTIVE_FILTER_OPTIONS_CACHE_KEY))->toBeFalse();

    // 5. Delete game
    $warmCatalog();
    $this->actingAs($admin, 'sanctum')
        ->deleteJson("/api/admin/games/{$gameId}")
        ->assertOk();
    expect(Cache::has(CatalogQueryService::ACTIVE_FILTER_OPTIONS_CACHE_KEY))->toBeFalse();
});

it('menginvalidasi cache filter saat produk dibuat, diperbarui, diubah statusnya, atau dihapus oleh admin', function () {
    $admin = User::factory()->admin()->create();
    $game = Game::factory()->create(['is_active' => true]);

    $warmCatalog = function (): void {
        Cache::forget(CatalogQueryService::ACTIVE_FILTER_OPTIONS_CACHE_KEY);
        $this->getJson('/api/games')->assertOk();
        expect(Cache::has(CatalogQueryService::ACTIVE_FILTER_OPTIONS_CACHE_KEY))->toBeTrue();
    };

    // 1. Create product
    $warmCatalog();
    $createResponse = $this->actingAs($admin, 'sanctum')
        ->postJson('/api/admin/products', [
            'game_id' => $game->id,
            'name' => '100 Gems',
            'price' => 15000,
            'product_type' => ProductType::CURRENCY->value,
            'is_active' => true,
        ])
        ->assertStatus(201);

    $productId = (int) $createResponse->json('data.id');
    expect(Cache::has(CatalogQueryService::ACTIVE_FILTER_OPTIONS_CACHE_KEY))->toBeFalse();

    // 2. Update product
    $warmCatalog();
    $this->actingAs($admin, 'sanctum')
        ->patchJson("/api/admin/products/{$productId}", [
            'name' => '120 Gems',
        ])
        ->assertOk();
    expect(Cache::has(CatalogQueryService::ACTIVE_FILTER_OPTIONS_CACHE_KEY))->toBeFalse();

    // 3. No-op status update preserves cache
    $warmCatalog();
    $this->actingAs($admin, 'sanctum')
        ->patchJson("/api/admin/products/{$productId}/status", [
            'is_active' => true,
        ])
        ->assertOk();
    expect(Cache::has(CatalogQueryService::ACTIVE_FILTER_OPTIONS_CACHE_KEY))->toBeTrue();

    // 4. Actual deactivation + reactivation invalidate cache
    $this->actingAs($admin, 'sanctum')
        ->patchJson("/api/admin/products/{$productId}/status", [
            'is_active' => false,
        ])
        ->assertOk();
    expect(Cache::has(CatalogQueryService::ACTIVE_FILTER_OPTIONS_CACHE_KEY))->toBeFalse();

    $warmCatalog();
    $this->actingAs($admin, 'sanctum')
        ->patchJson("/api/admin/products/{$productId}/status", [
            'is_active' => true,
        ])
        ->assertOk();
    expect(Cache::has(CatalogQueryService::ACTIVE_FILTER_OPTIONS_CACHE_KEY))->toBeFalse();

    // 5. Delete product
    $warmCatalog();
    $this->actingAs($admin, 'sanctum')
        ->deleteJson("/api/admin/products/{$productId}")
        ->assertOk();
    expect(Cache::has(CatalogQueryService::ACTIVE_FILTER_OPTIONS_CACHE_KEY))->toBeFalse();
});

it('langsung merefleksikan aktivasi, penonaktifan, dan penghapusan metadata taxonomy serta status game atau produk', function () {
    $admin = User::factory()->admin()->create();
    $mobile = Platform::create(['name' => 'Mobile', 'slug' => 'mobile', 'sort_order' => 1, 'is_active' => true]);
    $console = Platform::create(['name' => 'Console', 'slug' => 'console', 'sort_order' => 2, 'is_active' => false]);
    $rpg = Genre::create(['name' => 'RPG', 'slug' => 'rpg', 'sort_order' => 1, 'is_active' => true]);
    $popular = Tag::create(['name' => 'Popular', 'slug' => 'popular', 'sort_order' => 1, 'is_active' => true]);

    $game = Game::factory()->create(['slug' => 'cached-visibility-game', 'is_active' => true]);
    $game->platforms()->sync([$mobile->id]);
    $game->genres()->sync([$rpg->id]);
    $game->tags()->sync([$popular->id]);

    $product = Product::factory()->create([
        'game_id' => $game->id,
        'name' => 'Visible Pass',
        'price' => 30000,
        'is_active' => true,
    ]);

    // Warm cache: only 'mobile' active
    $initial = $this->getJson('/api/games')->assertOk();
    expect(collect($initial->json('meta.filters.platforms'))->pluck('slug')->all())->toBe(['mobile']);

    // Activate 'console' platform and 'esports' tag
    $console->update(['is_active' => true]);
    Tag::create(['name' => 'Esports', 'slug' => 'esports', 'sort_order' => 2, 'is_active' => true]);

    expect(Cache::has(CatalogQueryService::ACTIVE_FILTER_OPTIONS_CACHE_KEY))->toBeFalse();

    $afterActivation = $this->getJson('/api/games')->assertOk();
    expect(collect($afterActivation->json('meta.filters.platforms'))->pluck('slug')->all())->toBe(['mobile', 'console'])
        ->and(collect($afterActivation->json('meta.filters.tags'))->pluck('slug')->all())->toBe(['popular', 'esports']);

    // Deactivate genre 'rpg' and delete platform 'console'
    $rpg->update(['is_active' => false]);
    $console->delete();

    $afterDeactivation = $this->getJson('/api/games')->assertOk();
    expect(collect($afterDeactivation->json('meta.filters.platforms'))->pluck('slug')->all())->toBe(['mobile'])
        ->and($afterDeactivation->json('meta.filters.genres'))->toBe([]);

    // Admin deactivates product and game: detail and catalog reflect changes cleanly
    $this->actingAs($admin, 'sanctum')
        ->patchJson("/api/admin/products/{$product->id}/status", ['is_active' => false])
        ->assertOk();
    $this->getJson('/api/games/cached-visibility-game')
        ->assertOk()
        ->assertJsonCount(0, 'data.products');

    $this->actingAs($admin, 'sanctum')
        ->patchJson("/api/admin/games/{$game->id}/status", ['is_active' => false])
        ->assertOk();
    $this->getJson('/api/games')->assertOk()->assertJsonCount(0, 'data');

    $this->actingAs($admin, 'sanctum')
        ->patchJson("/api/admin/games/{$game->id}/status", ['is_active' => true])
        ->assertOk();
    $this->getJson('/api/games')->assertOk()->assertJsonCount(1, 'data');
});

it('tidak merusak atau menginvalidasi cache saat transaksi gagal atau di-rollback', function () {
    $admin = User::factory()->admin()->create();
    $customer = User::factory()->create();
    $mobile = Platform::create(['name' => 'Mobile', 'slug' => 'mobile', 'sort_order' => 1, 'is_active' => true]);
    $game = Game::factory()->create(['is_active' => true]);
    $product = Product::factory()->create(['game_id' => $game->id, 'is_active' => true]);

    Order::create([
        'order_number' => 'ORD-CACHE-GUARD-1',
        'user_id' => $customer->id,
        'product_id' => $product->id,
        'game_account_id' => '123456',
        'product_name_snapshot' => $product->name,
        'price_snapshot' => $product->price,
        'status' => 'pending',
    ]);

    // Warm cache
    Cache::forget(CatalogQueryService::ACTIVE_FILTER_OPTIONS_CACHE_KEY);
    $baseline = $this->getJson('/api/games')->assertOk()->json('meta.filters');
    expect(Cache::has(CatalogQueryService::ACTIVE_FILTER_OPTIONS_CACHE_KEY))->toBeTrue();

    // Domain failure (409 conflict): delete game with products / product with orders must preserve warm cache
    $this->actingAs($admin, 'sanctum')->deleteJson("/api/admin/games/{$game->id}")->assertStatus(409);
    $this->actingAs($admin, 'sanctum')->deleteJson("/api/admin/products/{$product->id}")->assertStatus(409);
    expect(Cache::get(CatalogQueryService::ACTIVE_FILTER_OPTIONS_CACHE_KEY))->toBe($baseline);

    // Explicit nested DB rollback: mutation inside rolled-back transaction must NOT invalidate cache or leak state
    DB::beginTransaction();
    Platform::create(['name' => 'Rolled Back Platform', 'slug' => 'rolled-back', 'sort_order' => 99, 'is_active' => true]);
    expect(Cache::has(CatalogQueryService::ACTIVE_FILTER_OPTIONS_CACHE_KEY))->toBeTrue();
    DB::rollBack();

    expect(Cache::get(CatalogQueryService::ACTIVE_FILTER_OPTIONS_CACHE_KEY))->toBe($baseline);

    // Failed service transaction (e.g. audit logger throws inside DB::transaction) preserves warm cache
    $mockLogger = Mockery::mock(AdminAuditLogger::class);
    $mockLogger->shouldReceive('log')->once()->andThrow(new RuntimeException('Simulated audit failure'));
    $this->app->instance(AdminAuditLogger::class, $mockLogger);

    $this->actingAs($admin, 'sanctum')
        ->postJson('/api/admin/games', [
            'name' => 'Rolled Back Game',
            'platform_ids' => [$mobile->id],
        ])
        ->assertStatus(500);

    expect(Game::where('name', 'Rolled Back Game')->exists())->toBeFalse()
        ->and(Cache::get(CatalogQueryService::ACTIVE_FILTER_OPTIONS_CACHE_KEY))->toBe($baseline);
});

it('tidak menginvalidasi cache filter akibat mutasi yang tidak berkaitan', function () {
    $customer = User::factory()->create(['name' => 'Customer One']);
    Platform::create(['name' => 'Mobile', 'slug' => 'mobile', 'sort_order' => 1, 'is_active' => true]);

    Cache::forget(CatalogQueryService::ACTIVE_FILTER_OPTIONS_CACHE_KEY);
    $this->getJson('/api/games')->assertOk();
    expect(Cache::has(CatalogQueryService::ACTIVE_FILTER_OPTIONS_CACHE_KEY))->toBeTrue();

    // Unrelated user profile update
    $this->actingAs($customer, 'sanctum')
        ->putJson('/api/profile', ['name' => 'Customer Updated'])
        ->assertOk();

    // Unrelated new user creation
    User::factory()->create();

    expect(Cache::has(CatalogQueryService::ACTIVE_FILTER_OPTIONS_CACHE_KEY))->toBeTrue();

    $repeat = captureCatalogQueries(fn () => $this->getJson('/api/games')->assertOk());
    expect($repeat['metadata_queries'])->toBe(0);
});

it('bekerja dengan benar pada driver cache file lokal termasuk hit, miss, dan invalidasi', function () {
    $tempCacheDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'topup-filter-cache-'.uniqid('', true);
    File::ensureDirectoryExists($tempCacheDir);

    $previousDefault = config('cache.default');
    $previousPath = config('cache.stores.file.path');
    $previousLockPath = config('cache.stores.file.lock_path');

    config([
        'cache.default' => 'file',
        'cache.stores.file.path' => $tempCacheDir,
        'cache.stores.file.lock_path' => $tempCacheDir,
    ]);
    Cache::purge('file');

    try {
        Platform::create(['name' => 'Mobile', 'slug' => 'mobile', 'sort_order' => 1, 'is_active' => true]);
        Genre::create(['name' => 'MOBA', 'slug' => 'moba', 'sort_order' => 1, 'is_active' => true]);
        Tag::create(['name' => 'Popular', 'slug' => 'popular', 'sort_order' => 1, 'is_active' => true]);
        $game = Game::factory()->create(['is_active' => true]);

        Cache::forget(CatalogQueryService::ACTIVE_FILTER_OPTIONS_CACHE_KEY);

        $cold = captureCatalogQueries(fn () => $this->getJson('/api/games')->assertOk());
        expect($cold['metadata_queries'])->toBe(3)
            ->and(Cache::driver('file')->has(CatalogQueryService::ACTIVE_FILTER_OPTIONS_CACHE_KEY))->toBeTrue()
            ->and(File::allFiles($tempCacheDir))->not->toBeEmpty();

        $warm = captureCatalogQueries(fn () => $this->getJson('/api/games')->assertOk());
        expect($warm['metadata_queries'])->toBe(0)
            ->and($warm['result']->json('meta.filters'))->toBe($cold['result']->json('meta.filters'));

        // Direct taxonomy addition invalidates file cache cleanly
        $pc = Platform::create(['name' => 'PC', 'slug' => 'pc', 'sort_order' => 2, 'is_active' => true]);
        expect(Cache::driver('file')->has(CatalogQueryService::ACTIVE_FILTER_OPTIONS_CACHE_KEY))->toBeFalse();

        $refreshed = captureCatalogQueries(fn () => $this->getJson('/api/games')->assertOk());
        expect($refreshed['metadata_queries'])->toBe(3)
            ->and(collect($refreshed['result']->json('meta.filters.platforms'))->pluck('slug')->all())
            ->toBe(['mobile', 'pc']);

        // Unused variable guard
        expect($game->id)->toBeInt()->and($pc->id)->toBeInt();
    } finally {
        config([
            'cache.default' => $previousDefault,
            'cache.stores.file.path' => $previousPath,
            'cache.stores.file.lock_path' => $previousLockPath,
        ]);
        Cache::purge('file');
        File::deleteDirectory($tempCacheDir);
    }
});
