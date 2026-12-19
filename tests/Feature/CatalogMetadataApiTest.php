<?php

use App\Enums\ProductType;
use App\Http\Resources\GameResource;
use App\Models\Game;
use App\Models\Genre;
use App\Models\Platform;
use App\Models\Product;
use App\Models\Tag;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\DB;

it('mengembalikan seluruh game aktif tanpa paginasi saat page dan per_page tidak dikirim serta menyertakan meta.filters', function () {
    $this->seed(DatabaseSeeder::class);

    $response = $this->getJson('/api/games')->assertOk();

    $response->assertJsonCount(20, 'data')
        ->assertJsonMissingPath('links')
        ->assertJsonCount(3, 'meta.filters.platforms')
        ->assertJsonCount(15, 'meta.filters.genres')
        ->assertJsonCount(9, 'meta.filters.tags')
        ->assertJsonPath('meta.filters.product_types', [
            ['value' => 'currency', 'label' => 'In-Game Currency'],
            ['value' => 'membership', 'label' => 'Membership & Pass'],
            ['value' => 'wallet_balance', 'label' => 'Wallet Balance'],
        ]);

    $ml = collect($response->json('data'))->firstWhere('slug', 'mobile-legends');
    expect($ml)->not->toBeNull()
        ->and(collect($ml['platforms'])->pluck('slug')->all())->toBe(['mobile'])
        ->and(collect($ml['genres'])->pluck('slug')->all())->toBe(['moba'])
        ->and(collect($ml['tags'])->pluck('slug')->sort()->values()->all())->toBe(['esports', 'popular']);
});

it('mendukung pagination kondisional pada GET /api/games dengan batas maksimal per_page 50', function () {
    Game::factory()->count(55)->create(['is_active' => true]);

    $pageResponse = $this->getJson('/api/games?page=2&per_page=10')->assertOk();
    $pageResponse->assertJsonCount(10, 'data')
        ->assertJsonPath('meta.current_page', 2)
        ->assertJsonPath('meta.per_page', 10)
        ->assertJsonPath('meta.total', 55)
        ->assertJsonStructure(['data', 'links', 'meta' => ['filters']]);

    $maxResponse = $this->getJson('/api/games?per_page=500')->assertOk();
    $maxResponse->assertJsonCount(50, 'data')
        ->assertJsonPath('meta.per_page', 50)
        ->assertJsonPath('meta.total', 55);
});

it('memfilter game berdasarkan platform, genre, tag tunggal dan kombinasi AND tanpa duplikasi', function () {
    $mobile = Platform::create(['name' => 'Mobile', 'slug' => 'mobile', 'sort_order' => 1, 'is_active' => true]);
    $pc = Platform::create(['name' => 'PC', 'slug' => 'pc', 'sort_order' => 2, 'is_active' => true]);
    $moba = Genre::create(['name' => 'MOBA', 'slug' => 'moba', 'sort_order' => 1, 'is_active' => true]);
    $rpg = Genre::create(['name' => 'RPG', 'slug' => 'rpg', 'sort_order' => 2, 'is_active' => true]);
    $esports = Tag::create(['name' => 'Esports', 'slug' => 'esports', 'sort_order' => 1, 'is_active' => true]);
    $gacha = Tag::create(['name' => 'Gacha', 'slug' => 'gacha', 'sort_order' => 2, 'is_active' => true]);

    $ml = Game::factory()->create(['name' => 'Mobile Legends', 'slug' => 'mobile-legends', 'is_active' => true]);
    $ml->platforms()->sync([$mobile->id]);
    $ml->genres()->sync([$moba->id]);
    $ml->tags()->sync([$esports->id]);

    $crossRpg = Game::factory()->create(['name' => 'Astral Quest', 'slug' => 'astral-quest', 'is_active' => true]);
    $crossRpg->platforms()->sync([$mobile->id, $pc->id]);
    $crossRpg->genres()->sync([$moba->id, $rpg->id]);
    $crossRpg->tags()->sync([$esports->id, $gacha->id]);

    $pcOnly = Game::factory()->create(['name' => 'Valorant', 'slug' => 'valorant', 'is_active' => true]);
    $pcOnly->platforms()->sync([$pc->id]);
    $pcOnly->genres()->sync([$moba->id]);
    $pcOnly->tags()->sync([$esports->id]);

    $this->getJson('/api/games?platform=mobile')
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.slug', 'astral-quest')
        ->assertJsonPath('data.1.slug', 'mobile-legends');

    $this->getJson('/api/games?genre=rpg')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.slug', 'astral-quest');

    $this->getJson('/api/games?tag=esports')
        ->assertOk()
        ->assertJsonCount(3, 'data');

    $this->getJson('/api/games?platform=mobile&genre=moba&tag=esports&q=mobile')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.slug', 'mobile-legends');
});

it('mengabaikan game nonaktif dan metadata nonaktif serta tetap mengembalikan meta.filters saat hasil kosong', function () {
    $activePlatform = Platform::create(['name' => 'Mobile', 'slug' => 'mobile', 'sort_order' => 1, 'is_active' => true]);
    $inactivePlatform = Platform::create(['name' => 'Legacy', 'slug' => 'legacy', 'sort_order' => 2, 'is_active' => false]);
    $inactiveGenre = Genre::create(['name' => 'Hidden Genre', 'slug' => 'hidden-genre', 'sort_order' => 1, 'is_active' => false]);
    $inactiveTag = Tag::create(['name' => 'Hidden Tag', 'slug' => 'hidden-tag', 'sort_order' => 1, 'is_active' => false]);

    $activeGame = Game::factory()->create(['name' => 'Active Game', 'slug' => 'active-game', 'is_active' => true]);
    $activeGame->platforms()->sync([$activePlatform->id, $inactivePlatform->id]);
    $activeGame->genres()->sync([$inactiveGenre->id]);
    $activeGame->tags()->sync([$inactiveTag->id]);

    $inactiveGame = Game::factory()->create(['name' => 'Inactive Game', 'slug' => 'inactive-game', 'is_active' => false]);
    $inactiveGame->platforms()->sync([$activePlatform->id]);

    $response = $this->getJson('/api/games?platform=mobile')->assertOk();
    $response->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.slug', 'active-game')
        ->assertJsonCount(1, 'data.0.platforms')
        ->assertJsonPath('data.0.platforms.0.slug', 'mobile')
        ->assertJsonCount(0, 'data.0.genres')
        ->assertJsonCount(0, 'data.0.tags')
        ->assertJsonCount(1, 'meta.filters.platforms')
        ->assertJsonCount(0, 'meta.filters.genres')
        ->assertJsonCount(0, 'meta.filters.tags');

    // Filter menggunakan metadata nonaktif tidak mengembalikan hasil tetapi tetap menyertakan meta.filters.
    $this->getJson('/api/games?platform=legacy')
        ->assertOk()
        ->assertJsonCount(0, 'data')
        ->assertJsonCount(1, 'meta.filters.platforms');

    // GameResource juga menjaga metadata nonaktif tidak bocor walau eager-loaded tanpa filter.
    $loadedUnfiltered = Game::with(['platforms', 'genres', 'tags'])->findOrFail($activeGame->id);
    $serialized = (new GameResource($loadedUnfiltered))->resolve();
    expect(collect($serialized['platforms'])->pluck('slug')->all())->toBe(['mobile'])
        ->and($serialized['genres']->resolve())->toBe([])
        ->and($serialized['tags']->resolve())->toBe([]);
});

it('melakukan pencarian case-insensitive dan literal untuk wildcard persen, underscore, dan backslash secara deterministik', function () {
    $sameNameLater = Game::factory()->create(['name' => 'Alpha Pack', 'slug' => 'alpha-later', 'is_active' => true]);
    $sameNameEarlier = Game::factory()->create(['name' => 'Alpha Pack', 'slug' => 'alpha-earlier', 'is_active' => true]);
    $percentGame = Game::factory()->create(['name' => 'Bonus 100% Event', 'slug' => 'bonus-percent', 'is_active' => true]);
    $decoyPercent = Game::factory()->create(['name' => 'Bonus 1000 Event', 'slug' => 'bonus-decoy', 'is_active' => true]);
    $underscoreGame = Game::factory()->create(['name' => 'Code a_b Edition', 'slug' => 'code-underscore', 'is_active' => true]);
    $decoyUnderscore = Game::factory()->create(['name' => 'Code axb Edition', 'slug' => 'code-decoy', 'is_active' => true]);
    $backslashGame = Game::factory()->create(['name' => 'Path foo\\bar Special', 'slug' => 'path-backslash', 'is_active' => true]);
    $decoyBackslash = Game::factory()->create(['name' => 'Path foobar Special', 'slug' => 'path-decoy', 'is_active' => true]);

    // Case-insensitive dan urutan deterministik name ASC, id ASC (sameNameLater dibuat lebih dulu sehingga id-nya lebih kecil).
    $alphaResponse = $this->getJson('/api/games?q=ALPHA')->assertOk();
    expect(collect($alphaResponse->json('data'))->pluck('id')->all())->toBe([
        $sameNameLater->id,
        $sameNameEarlier->id,
    ]);

    // Wildcard literal %
    $percentResponse = $this->getJson('/api/games?q='.urlencode('100%'))->assertOk();
    expect(collect($percentResponse->json('data'))->pluck('id')->all())->toBe([$percentGame->id]);
    expect(collect($percentResponse->json('data'))->pluck('id')->all())->not->toContain($decoyPercent->id);

    // Wildcard literal _
    $underscoreResponse = $this->getJson('/api/games?q='.urlencode('a_b'))->assertOk();
    expect(collect($underscoreResponse->json('data'))->pluck('id')->all())->toBe([$underscoreGame->id]);
    expect(collect($underscoreResponse->json('data'))->pluck('id')->all())->not->toContain($decoyUnderscore->id);

    // Karakter literal backslash \
    $backslashResponse = $this->getJson('/api/games?q='.urlencode('foo\\bar'))->assertOk();
    expect(collect($backslashResponse->json('data'))->pluck('id')->all())->toBe([$backslashGame->id]);
    expect(collect($backslashResponse->json('data'))->pluck('id')->all())->not->toContain($decoyBackslash->id);
});

it('memuat metadata dan mendukung filter q, product_type, serta sorting pada detail game dan endpoint products tanpa regresi', function () {
    $platform = Platform::create(['name' => 'Mobile', 'slug' => 'mobile', 'sort_order' => 1, 'is_active' => true]);
    $genre = Genre::create(['name' => 'MOBA', 'slug' => 'moba', 'sort_order' => 1, 'is_active' => true]);
    $tag = Tag::create(['name' => 'Popular', 'slug' => 'popular', 'sort_order' => 1, 'is_active' => true]);

    $game = Game::factory()->create(['slug' => 'mlbb-filter-test', 'is_active' => true]);
    $game->platforms()->sync([$platform->id]);
    $game->genres()->sync([$genre->id]);
    $game->tags()->sync([$tag->id]);

    $p1 = Product::factory()->create([
        'game_id' => $game->id,
        'name' => '86 Diamonds',
        'price' => 20000,
        'base_price' => 17000,
        'product_type' => ProductType::CURRENCY,
        'sort_order' => 1,
        'is_active' => true,
    ]);
    $p2 = Product::factory()->create([
        'game_id' => $game->id,
        'name' => 'Weekly Diamond Pass',
        'price' => 28000,
        'base_price' => 25000,
        'product_type' => ProductType::MEMBERSHIP,
        'sort_order' => 2,
        'is_active' => true,
    ]);
    $p3 = Product::factory()->create([
        'game_id' => $game->id,
        'name' => '172 Diamonds',
        'price' => 38000,
        'base_price' => 33000,
        'product_type' => ProductType::CURRENCY,
        'sort_order' => 3,
        'is_active' => true,
    ]);
    Product::factory()->create([
        'game_id' => $game->id,
        'name' => 'Inactive Pass',
        'price' => 10000,
        'product_type' => ProductType::MEMBERSHIP,
        'sort_order' => 0,
        'is_active' => false,
    ]);

    // Tanpa parameter: semua produk aktif, metadata aktif, dan product_type tanpa base_price/is_active.
    $defaultDetail = $this->getJson('/api/games/mlbb-filter-test')->assertOk();
    $defaultDetail->assertJsonCount(3, 'data.products')
        ->assertJsonPath('data.platforms.0.slug', 'mobile')
        ->assertJsonPath('data.genres.0.slug', 'moba')
        ->assertJsonPath('data.tags.0.slug', 'popular')
        ->assertJsonPath('data.products.0.product_type', 'currency')
        ->assertJsonPath('data.products.1.product_type', 'membership')
        ->assertJsonMissingPath('data.products.0.base_price')
        ->assertJsonMissingPath('data.products.0.is_active');

    // Filter product_type + sort price_desc pada GET /api/games/{slug}.
    $filteredDetail = $this->getJson('/api/games/mlbb-filter-test?product_type=currency&sort=price_desc&q=diamonds')
        ->assertOk();
    expect(collect($filteredDetail->json('data.products'))->pluck('id')->all())->toBe([
        $p3->id,
        $p1->id,
    ]);

    // Filter q, product_type, sort price_asc pada GET /api/products.
    $productsFiltered = $this->getJson("/api/products?game_id={$game->id}&product_type=membership&q=weekly&sort=price_asc")
        ->assertOk();
    $productsFiltered->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $p2->id)
        ->assertJsonPath('data.0.product_type', 'membership')
        ->assertJsonMissingPath('data.0.base_price')
        ->assertJsonMissingPath('data.0.is_active');

    $productsSorted = $this->getJson("/api/products?game_id={$game->id}&sort=price_desc")->assertOk();
    expect(collect($productsSorted->json('data'))->pluck('id')->all())->toBe([
        $p3->id,
        $p2->id,
        $p1->id,
    ]);
});

it('menolak parameter filter invalid dengan status 422', function () {
    $this->getJson('/api/games?platform=INVALID_SLUG!')
        ->assertStatus(422)
        ->assertJsonValidationErrors('platform');

    $this->getJson('/api/games?genre=bad%20slug')
        ->assertStatus(422)
        ->assertJsonValidationErrors('genre');

    $this->getJson('/api/games?per_page=0')
        ->assertStatus(422)
        ->assertJsonValidationErrors('per_page');

    $this->getJson('/api/games?page=abc')
        ->assertStatus(422)
        ->assertJsonValidationErrors('page');

    Game::factory()->create(['slug' => 'valid-game', 'is_active' => true]);

    $this->getJson('/api/games/valid-game?product_type=invalid_enum')
        ->assertStatus(422)
        ->assertJsonValidationErrors('product_type');

    $this->getJson('/api/games/valid-game?sort=random_order')
        ->assertStatus(422)
        ->assertJsonValidationErrors('sort');

    $this->getJson('/api/products?product_type=invalid_enum')
        ->assertStatus(422)
        ->assertJsonValidationErrors('product_type');

    $this->getJson('/api/products?sort=invalid_sort')
        ->assertStatus(422)
        ->assertJsonValidationErrors('sort');
});

it('menjalankan query GET /api/games secara konstan tanpa N+1', function () {
    $this->seed(DatabaseSeeder::class);

    DB::flushQueryLog();
    DB::enableQueryLog();

    $this->getJson('/api/games')->assertOk()->assertJsonCount(20, 'data');

    $queryCount = count(DB::getQueryLog());
    DB::disableQueryLog();

    // 1 games + 3 eager loads (platforms, genres, tags) + 3 filter lists = 7 query tetap.
    expect($queryCount)->toBeLessThanOrEqual(8);
});
