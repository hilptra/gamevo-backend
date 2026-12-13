<?php

use App\Models\Game;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\ProductSeeder;
use Illuminate\Database\Eloquent\ModelNotFoundException;

it('melakukan seeding game dan produk demo sesuai struktur katalog 20 game', function () {
    $this->seed(DatabaseSeeder::class);

    expect(Game::count())->toBe(20)
        ->and(Product::count())->toBe(130);

    $ml = Game::where('slug', 'mobile-legends')->firstOrFail();
    $ff = Game::where('slug', 'free-fire')->firstOrFail();
    $steam = Game::where('slug', 'steam-wallet')->firstOrFail();

    expect($ml->name)->toBe('Mobile Legends')
        ->and($ml->thumbnail)->toBe('/images/games/mobile-legends.webp')
        ->and($ml->requires_server_id)->toBeTrue()
        ->and($ml->is_active)->toBeTrue();

    expect($ff->name)->toBe('Free Fire')
        ->and($ff->thumbnail)->toBe('/images/games/free-fire.webp')
        ->and($ff->requires_server_id)->toBeFalse()
        ->and($ff->is_active)->toBeTrue();

    expect($steam->name)->toBe('Steam Wallet')
        ->and($steam->thumbnail)->toBe('/images/games/steam-wallet.webp')
        ->and($steam->requires_server_id)->toBeFalse()
        ->and($steam->is_active)->toBeTrue();

    $mlProducts = $ml->products()->orderBy('sort_order')->get();
    $ffProducts = $ff->products()->orderBy('sort_order')->get();

    expect($mlProducts)->toHaveCount(8)
        ->and($mlProducts->take(2)->pluck('name')->all())->toBe(['86 Diamonds', '172 Diamonds'])
        ->and($mlProducts->pluck('sort_order')->all())->toBe(range(1, 8))
        ->and($ffProducts)->toHaveCount(7)
        ->and($ffProducts->take(2)->pluck('name')->all())->toBe(['70 Diamonds', '140 Diamonds'])
        ->and($ffProducts->pluck('sort_order')->all())->toBe(range(1, 7));

    foreach (Game::with('products')->get() as $game) {
        $productCount = $game->products->count();
        expect($game->slug)->toMatch('/^[a-z0-9]+(?:-[a-z0-9]+)*$/')
            ->and($game->thumbnail)->toBe("/images/games/{$game->slug}.webp")
            ->and($productCount)->toBeGreaterThanOrEqual(5)
            ->and($productCount)->toBeLessThanOrEqual(8)
            ->and($game->products->pluck('name')->unique())->toHaveCount($productCount)
            ->and($game->products->sortBy('sort_order')->pluck('sort_order')->values()->all())
            ->toBe(range(1, $productCount));
    }

    foreach (Product::all() as $product) {
        expect(mb_strlen($product->name))->toBeLessThanOrEqual(45)
            ->and((float) $product->price)->toBeGreaterThan(0.0)
            ->and((float) $product->base_price)->toBeGreaterThan(0.0)
            ->and((float) $product->price)->toBeGreaterThan((float) $product->base_price)
            ->and($product->is_active)->toBeTrue();
    }

    $this->getJson('/api/games')
        ->assertOk()
        ->assertJsonCount(20, 'data');

    $this->getJson('/api/games/mobile-legends')
        ->assertOk()
        ->assertJsonPath('data.slug', 'mobile-legends')
        ->assertJsonCount(8, 'data.products')
        ->assertJsonPath('data.products.0.name', '86 Diamonds')
        ->assertJsonPath('data.products.1.name', '172 Diamonds');

    $this->getJson('/api/games/free-fire')
        ->assertOk()
        ->assertJsonPath('data.slug', 'free-fire')
        ->assertJsonCount(7, 'data.products')
        ->assertJsonPath('data.products.0.name', '70 Diamonds')
        ->assertJsonPath('data.products.1.name', '140 Diamonds');
});

it('idempotent ketika dijalankan berulang kali dan mempertahankan id produk yang direferensikan order', function () {
    $this->seed(DatabaseSeeder::class);

    $mlBefore = Game::where('slug', 'mobile-legends')->firstOrFail();
    $mlProductBefore = Product::where('game_id', $mlBefore->id)
        ->where('name', '86 Diamonds')
        ->firstOrFail();
    $ffBefore = Game::where('slug', 'free-fire')->firstOrFail();
    $ffSecondBefore = Product::where('game_id', $ffBefore->id)
        ->where('name', '140 Diamonds')
        ->firstOrFail();

    // Simulasikan produk sudah direferensikan oleh order agar tidak boleh terhapus/berubah ID.
    $user = User::factory()->create();
    Order::create([
        'order_number' => 'ORD-SEEDER-TEST-001',
        'user_id' => $user->id,
        'product_id' => $mlProductBefore->id,
        'game_account_id' => '123456789',
        'game_server_id' => '1234',
        'product_name_snapshot' => $mlProductBefore->name,
        'price_snapshot' => $mlProductBefore->price,
        'status' => 'pending',
    ]);

    // Data existing lain tidak boleh dihapus atau dinonaktifkan oleh seeder.
    $customGame = Game::factory()->create([
        'name' => 'Custom Game',
        'slug' => 'custom-game',
        'is_active' => true,
    ]);
    $customProduct = Product::factory()->create([
        'game_id' => $customGame->id,
        'name' => 'Custom Item',
        'is_active' => true,
    ]);

    $this->seed(DatabaseSeeder::class);

    expect(Game::count())->toBe(21)
        ->and(Product::count())->toBe(131);

    $mlAfter = Game::where('slug', 'mobile-legends')->firstOrFail();
    $mlProductAfter = Product::where('game_id', $mlAfter->id)
        ->where('name', '86 Diamonds')
        ->firstOrFail();
    $ffSecondAfter = Product::where('game_id', $ffBefore->id)
        ->where('name', '140 Diamonds')
        ->firstOrFail();

    expect($mlAfter->id)->toBe($mlBefore->id)
        ->and($mlProductAfter->id)->toBe($mlProductBefore->id)
        ->and($ffSecondAfter->id)->toBe($ffSecondBefore->id)
        ->and(Game::find($customGame->id)?->is_active)->toBeTrue()
        ->and(Product::find($customProduct->id)?->is_active)->toBeTrue();
});

it('melempar ModelNotFoundException jika ProductSeeder dijalankan sebelum game tersedia', function () {
    expect(fn () => $this->seed(ProductSeeder::class))
        ->toThrow(ModelNotFoundException::class);
});
