<?php

use App\Enums\ProductType;
use App\Models\Game;
use App\Models\Product;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

function expectQueryExceptionWithSavepoint(callable $callback): void
{
    expect(fn () => DB::transaction($callback))->toThrow(QueryException::class);
}

it('menyediakan enum ProductType beserta nilai dan label yang disetujui', function () {
    expect(ProductType::values())->toBe([
        'currency',
        'membership',
        'wallet_balance',
    ]);

    expect(ProductType::CURRENCY->label())->toBe('In-Game Currency');
    expect(ProductType::MEMBERSHIP->label())->toBe('Membership & Pass');
    expect(ProductType::WALLET_BALANCE->label())->toBe('Wallet Balance');
    expect(ProductType::tryFrom('invalid_type'))->toBeNull();
});

it('membuat tabel master metadata dengan kolom, default, unique slug, dan index yang sesuai', function (string $table) {
    expect(Schema::hasTable($table))->toBeTrue();
    expect(Schema::getColumnListing($table))->toEqualCanonicalizing([
        'id',
        'name',
        'slug',
        'sort_order',
        'is_active',
        'created_at',
        'updated_at',
    ]);

    $indexNames = collect(Schema::getIndexes($table))->pluck('name')->all();
    expect($indexNames)->toContain("{$table}_active_sort_index");

    $now = now();
    $insertedId = DB::table($table)->insertGetId([
        'name' => 'Test Entry',
        'slug' => "test-entry-{$table}",
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    $row = DB::table($table)->where('id', $insertedId)->first();
    expect($row)->not->toBeNull();
    expect((int) $row->sort_order)->toBe(0);
    expect((bool) $row->is_active)->toBeTrue();

    expectQueryExceptionWithSavepoint(fn () => DB::table($table)->insert([
        'name' => 'Duplicate Slug',
        'slug' => "test-entry-{$table}",
        'created_at' => $now,
        'updated_at' => $now,
    ]));
})->with([
    'platforms' => ['platforms'],
    'genres' => ['genres'],
    'tags' => ['tags'],
]);

it('membuat tabel pivot metadata dengan composite key, reverse index, foreign key, dan cascade delete', function (
    string $pivotTable,
    string $masterTable,
    string $foreignKey
) {
    expect(Schema::hasTable($pivotTable))->toBeTrue();
    expect(Schema::getColumnListing($pivotTable))->toEqualCanonicalizing([
        'game_id',
        $foreignKey,
    ]);

    $indexNames = collect(Schema::getIndexes($pivotTable))->pluck('name')->all();
    expect($indexNames)->toContain("{$pivotTable}_{$foreignKey}_game_index");

    $game = Game::factory()->create();
    $now = now();
    $masterId = DB::table($masterTable)->insertGetId([
        'name' => 'Item Satu',
        'slug' => "item-satu-{$masterTable}",
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    DB::table($pivotTable)->insert([
        'game_id' => $game->id,
        $foreignKey => $masterId,
    ]);

    // Duplikasi pasangan (game_id, master_id) harus ditolak.
    expectQueryExceptionWithSavepoint(fn () => DB::table($pivotTable)->insert([
        'game_id' => $game->id,
        $foreignKey => $masterId,
    ]));

    // Foreign key invalid harus ditolak.
    expectQueryExceptionWithSavepoint(fn () => DB::table($pivotTable)->insert([
        'game_id' => 999999,
        $foreignKey => $masterId,
    ]));

    expectQueryExceptionWithSavepoint(fn () => DB::table($pivotTable)->insert([
        'game_id' => $game->id,
        $foreignKey => 999999,
    ]));

    // Cascade delete saat game dihapus.
    DB::table('games')->where('id', $game->id)->delete();
    expect(DB::table($pivotTable)->where($foreignKey, $masterId)->count())->toBe(0);

    // Cascade delete saat master metadata dihapus.
    $secondGame = Game::factory()->create();
    DB::table($pivotTable)->insert([
        'game_id' => $secondGame->id,
        $foreignKey => $masterId,
    ]);
    DB::table($masterTable)->where('id', $masterId)->delete();
    expect(DB::table($pivotTable)->where('game_id', $secondGame->id)->count())->toBe(0);
})->with([
    'game_platform' => ['game_platform', 'platforms', 'platform_id'],
    'game_genre' => ['game_genre', 'genres', 'genre_id'],
    'game_tag' => ['game_tag', 'tags', 'tag_id'],
]);

it('menambahkan kolom product_type berdefault currency beserta index pada products', function () {
    expect(Schema::hasColumn('products', 'product_type'))->toBeTrue();

    $indexNames = collect(Schema::getIndexes('products'))->pluck('name')->all();
    expect($indexNames)->toContain('products_product_type_index');
    expect($indexNames)->toContain('products_game_active_type_sort_index');

    $game = Game::factory()->create();
    $product = Product::factory()->create(['game_id' => $game->id]);

    expect(DB::table('products')->where('id', $product->id)->value('product_type'))
        ->toBe(ProductType::CURRENCY->value);

    foreach (ProductType::values() as $index => $validType) {
        $now = now();
        $id = DB::table('products')->insertGetId([
            'game_id' => $game->id,
            'name' => "Paket {$validType} {$index}",
            'price' => 15000,
            'base_price' => 13000,
            'is_active' => true,
            'sort_order' => $index + 1,
            'product_type' => $validType,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        expect(DB::table('products')->where('id', $id)->value('product_type'))->toBe($validType);
    }
});

it('menolak product_type di luar enum sesuai kapabilitas constraint driver database', function () {
    $game = Game::factory()->create();
    $now = now();
    $driver = DB::getDriverName();

    if ($driver === 'pgsql') {
        $hasCheckConstraint = DB::table('pg_constraint')
            ->where('conname', 'products_product_type_check')
            ->exists();

        expect($hasCheckConstraint)->toBeTrue();

        expectQueryExceptionWithSavepoint(fn () => DB::table('products')->insert([
            'game_id' => $game->id,
            'name' => 'Paket Tidak Valid',
            'price' => 10000,
            'base_price' => 9000,
            'is_active' => true,
            'sort_order' => 1,
            'product_type' => 'invalid_type',
            'created_at' => $now,
            'updated_at' => $now,
        ]));

        return;
    }

    // Pada SQLite test environment, ALTER TABLE ADD CONSTRAINT CHECK tidak didukung
    // secara native (konsisten dengan pola payments.status di migrasi sebelumnya),
    // sehingga kompatibilitas kolom dan validasi level enum tetap terverifikasi.
    expect($driver)->toBe('sqlite');
    expect(Schema::hasColumn('products', 'product_type'))->toBeTrue();
    expect(ProductType::tryFrom('invalid_type'))->toBeNull();
});
