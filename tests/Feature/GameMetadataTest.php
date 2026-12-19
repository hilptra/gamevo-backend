<?php

use App\Enums\ProductType;
use App\Models\Game;
use App\Models\Genre;
use App\Models\Platform;
use App\Models\Product;
use App\Models\Tag;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\GameMetadataSeeder;
use Database\Seeders\GenreSeeder;
use Database\Seeders\PlatformSeeder;
use Database\Seeders\TagSeeder;
use Illuminate\Support\Facades\DB;

it('mendukung relasi many-to-many dua arah antara Game dan Platform, Genre, serta Tag', function () {
    $game = Game::factory()->create(['slug' => 'custom-game']);
    $otherGame = Game::factory()->create(['slug' => 'other-game']);

    $platform = Platform::create(['name' => 'Mobile', 'slug' => 'mobile', 'sort_order' => 1, 'is_active' => true]);
    $genre = Genre::create(['name' => 'MOBA', 'slug' => 'moba', 'sort_order' => 1, 'is_active' => true]);
    $tag = Tag::create(['name' => 'Popular', 'slug' => 'popular', 'sort_order' => 1, 'is_active' => true]);

    $game->platforms()->sync([$platform->id]);
    $game->genres()->sync([$genre->id]);
    $game->tags()->sync([$tag->id]);
    $otherGame->platforms()->sync([$platform->id]);

    $game->refresh();

    expect($game->platforms->pluck('slug')->all())->toBe(['mobile'])
        ->and($game->genres->pluck('slug')->all())->toBe(['moba'])
        ->and($game->tags->pluck('slug')->all())->toBe(['popular'])
        ->and($platform->games()->orderBy('slug')->pluck('slug')->all())->toBe(['custom-game', 'other-game'])
        ->and($genre->games()->pluck('slug')->all())->toBe(['custom-game'])
        ->and($tag->games()->pluck('slug')->all())->toBe(['custom-game']);
});

it('melakukan cast product_type pada model Product ke enum ProductType', function () {
    $game = Game::factory()->create();

    $defaultProduct = Product::factory()->create(['game_id' => $game->id]);
    $defaultProduct->refresh();
    expect($defaultProduct->product_type)->toBe(ProductType::CURRENCY);

    foreach (ProductType::cases() as $index => $productType) {
        $product = Product::create([
            'game_id' => $game->id,
            'name' => "Paket {$productType->value}",
            'price' => 25000 + ($index * 1000),
            'base_price' => 20000 + ($index * 1000),
            'product_type' => $productType,
            'is_active' => true,
            'sort_order' => $index + 2,
        ]);

        $product->refresh();

        expect($product->product_type)->toBe($productType)
            ->and(DB::table('products')->where('id', $product->id)->value('product_type'))
            ->toBe($productType->value);
    }
});

it('mengisi seluruh master metadata dan klasifikasi baseline 20 game melalui DatabaseSeeder', function () {
    $this->seed(DatabaseSeeder::class);

    expect(Platform::count())->toBe(3)
        ->and(Genre::count())->toBe(15)
        ->and(Tag::count())->toBe(9)
        ->and(Game::count())->toBe(20)
        ->and(Product::count())->toBe(130);

    $expectedClassifications = [
        'mobile-legends' => ['platforms' => ['mobile'], 'genres' => ['moba'], 'tags' => ['esports', 'popular']],
        'free-fire' => ['platforms' => ['mobile'], 'genres' => ['battle-royale', 'shooter'], 'tags' => ['esports', 'popular']],
        'pubg-mobile' => ['platforms' => ['mobile'], 'genres' => ['battle-royale', 'shooter'], 'tags' => ['esports', 'popular']],
        'call-of-duty-mobile' => ['platforms' => ['mobile'], 'genres' => ['battle-royale', 'shooter'], 'tags' => ['esports', 'popular']],
        'honor-of-kings' => ['platforms' => ['mobile'], 'genres' => ['moba'], 'tags' => ['esports', 'popular']],
        'arena-of-valor' => ['platforms' => ['mobile'], 'genres' => ['moba'], 'tags' => ['esports']],
        'wild-rift' => ['platforms' => ['mobile'], 'genres' => ['moba'], 'tags' => ['esports']],
        'genshin-impact' => ['platforms' => ['console', 'mobile', 'pc'], 'genres' => ['action-rpg', 'open-world'], 'tags' => ['co-op', 'cross-platform', 'gacha', 'popular']],
        'honkai-star-rail' => ['platforms' => ['console', 'mobile', 'pc'], 'genres' => ['rpg', 'turn-based'], 'tags' => ['cross-platform', 'gacha', 'popular']],
        'zenless-zone-zero' => ['platforms' => ['console', 'mobile', 'pc'], 'genres' => ['action-rpg'], 'tags' => ['cross-platform', 'gacha', 'popular']],
        'wuthering-waves' => ['platforms' => ['console', 'mobile', 'pc'], 'genres' => ['action-rpg', 'open-world'], 'tags' => ['cross-platform', 'gacha', 'popular']],
        'ragnarok-m' => ['platforms' => ['mobile'], 'genres' => ['mmorpg', 'rpg'], 'tags' => ['co-op']],
        'roblox' => ['platforms' => ['console', 'mobile', 'pc'], 'genres' => ['sandbox', 'simulation'], 'tags' => ['cross-platform', 'popular']],
        'valorant' => ['platforms' => ['console', 'pc'], 'genres' => ['shooter', 'tactical-fps'], 'tags' => ['esports', 'popular']],
        'steam-wallet' => ['platforms' => ['pc'], 'genres' => [], 'tags' => ['digital-wallet']],
        'minecraft' => ['platforms' => ['console', 'mobile', 'pc'], 'genres' => ['sandbox', 'survival'], 'tags' => ['bedrock-edition', 'cross-platform', 'popular']],
        'clash-of-clans' => ['platforms' => ['mobile', 'pc'], 'genres' => ['strategy'], 'tags' => ['popular']],
        'clash-royale' => ['platforms' => ['mobile', 'pc'], 'genres' => ['card-battle', 'strategy'], 'tags' => ['esports', 'popular', 'pvp']],
        'brawl-stars' => ['platforms' => ['mobile'], 'genres' => ['action', 'shooter'], 'tags' => ['esports', 'popular', 'pvp']],
        'sausage-man' => ['platforms' => ['mobile'], 'genres' => ['battle-royale', 'shooter'], 'tags' => ['casual']],
    ];

    $games = Game::with(['platforms', 'genres', 'tags'])->get()->keyBy('slug');

    foreach ($expectedClassifications as $slug => $expected) {
        $game = $games->get($slug);
        expect($game)->not->toBeNull();

        $actualPlatforms = $game->platforms->pluck('slug')->sort()->values()->all();
        $actualGenres = $game->genres->pluck('slug')->sort()->values()->all();
        $actualTags = $game->tags->pluck('slug')->sort()->values()->all();

        expect($actualPlatforms)->toBe($expected['platforms'])
            ->and($actualGenres)->toBe($expected['genres'])
            ->and($actualTags)->toBe($expected['tags']);
    }
});

it('bersifat idempotent ketika metadata seeder dijalankan berulang serta tidak mengubah produk dan game di luar mapping', function () {
    $this->seed(DatabaseSeeder::class);

    $customGame = Game::factory()->create([
        'name' => 'Custom Unmapped Game',
        'slug' => 'custom-unmapped-game',
        'is_active' => true,
    ]);

    $platformIdsBefore = Platform::orderBy('slug')->pluck('id', 'slug')->all();
    $genreIdsBefore = Genre::orderBy('slug')->pluck('id', 'slug')->all();
    $tagIdsBefore = Tag::orderBy('slug')->pluck('id', 'slug')->all();
    $pivotCountsBefore = [
        'game_platform' => DB::table('game_platform')->count(),
        'game_genre' => DB::table('game_genre')->count(),
        'game_tag' => DB::table('game_tag')->count(),
    ];
    $productsSnapshotBefore = Product::orderBy('id')
        ->get(['id', 'game_id', 'name', 'price', 'base_price', 'product_type', 'sort_order'])
        ->map(fn (Product $product): array => [
            'id' => $product->id,
            'game_id' => $product->game_id,
            'name' => $product->name,
            'price' => (string) $product->price,
            'base_price' => (string) $product->base_price,
            'product_type' => $product->product_type?->value,
            'sort_order' => $product->sort_order,
        ])
        ->all();

    $this->seed([
        PlatformSeeder::class,
        GenreSeeder::class,
        TagSeeder::class,
        GameMetadataSeeder::class,
    ]);

    expect(Platform::orderBy('slug')->pluck('id', 'slug')->all())->toBe($platformIdsBefore)
        ->and(Genre::orderBy('slug')->pluck('id', 'slug')->all())->toBe($genreIdsBefore)
        ->and(Tag::orderBy('slug')->pluck('id', 'slug')->all())->toBe($tagIdsBefore)
        ->and([
            'game_platform' => DB::table('game_platform')->count(),
            'game_genre' => DB::table('game_genre')->count(),
            'game_tag' => DB::table('game_tag')->count(),
        ])->toBe($pivotCountsBefore);

    // Game di luar mapping tidak terhapus dan tidak berubah.
    $customGame->refresh();
    expect($customGame->name)->toBe('Custom Unmapped Game')
        ->and(Game::count())->toBe(21);

    // Produk, harga, product_type, dan jumlah produk tetap identik.
    $productsSnapshotAfter = Product::orderBy('id')
        ->get(['id', 'game_id', 'name', 'price', 'base_price', 'product_type', 'sort_order'])
        ->map(fn (Product $product): array => [
            'id' => $product->id,
            'game_id' => $product->game_id,
            'name' => $product->name,
            'price' => (string) $product->price,
            'base_price' => (string) $product->base_price,
            'product_type' => $product->product_type?->value,
            'sort_order' => $product->sort_order,
        ])
        ->all();

    expect($productsSnapshotAfter)->toBe($productsSnapshotBefore);
});

it('tidak membuat game baru jika sebagian slug game tidak ada di database saat GameMetadataSeeder dijalankan', function () {
    Game::factory()->create(['slug' => 'mobile-legends']);

    $this->seed([
        PlatformSeeder::class,
        GenreSeeder::class,
        TagSeeder::class,
        GameMetadataSeeder::class,
    ]);

    expect(Game::count())->toBe(1);

    $ml = Game::with(['platforms', 'genres', 'tags'])->where('slug', 'mobile-legends')->firstOrFail();
    expect($ml->platforms->pluck('slug')->all())->toBe(['mobile'])
        ->and($ml->genres->pluck('slug')->all())->toBe(['moba'])
        ->and($ml->tags->pluck('slug')->sort()->values()->all())->toBe(['esports', 'popular']);
});
