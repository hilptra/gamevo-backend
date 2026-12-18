<?php

use App\Enums\IakCatalogMatchStatus;
use App\Models\Game;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\ProductProviderMapping;
use App\Models\TopUpTransaction;
use App\Services\TopUp\Iak\IakCatalogMatcher;
use App\Services\TopUp\Iak\IakPriceListItem;
use App\Services\TopUp\Iak\IakPriceListResult;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;

function makeMatchProduct(string $slug, string $gameName, string $productName, bool $requiresServer = false, string $price = '20000.00'): Product
{
    $game = Game::firstOrCreate(
        ['slug' => $slug],
        [
            'name' => $gameName,
            'requires_server_id' => $requiresServer,
            'is_active' => true,
        ]
    );

    return Product::factory()->create([
        'game_id' => $game->id,
        'name' => $productName,
        'price' => $price,
        'base_price' => '17000.00',
        'product_type' => 'currency',
        'is_active' => true,
    ]);
}

function makeIakItem(
    string $code,
    string $desc,
    string $nominal,
    string $details = '',
    string $type = 'game',
    string $status = 'active',
    string $price = '17000.00',
): IakPriceListItem {
    return new IakPriceListItem(
        productCode: $code,
        productDescription: $desc,
        productNominal: $nominal,
        productDetails: $details !== '' ? $details : "{$desc} {$nominal}",
        productPrice: $price,
        productType: $type,
        productCategory: 'Games',
        activePeriod: '0',
        status: $status,
        iconUrl: null,
    );
}

it('returns CATALOG_NOT_AVAILABLE and marks all products NOT_VERIFIED when price list is null', function () {
    $ml = makeMatchProduct('mobile-legends', 'Mobile Legends', '86 Diamonds', true);
    $ff = makeMatchProduct('free-fire', 'Free Fire', '70 Diamonds', false);

    $report = app(IakCatalogMatcher::class)->match(collect([$ml, $ff]), null);

    expect($report->catalogAvailable)->toBeFalse()
        ->and($report->statusCode)->toBe('CATALOG_NOT_AVAILABLE')
        ->and($report->totalProducts)->toBe(2)
        ->and($report->summaryCounts[IakCatalogMatchStatus::NOT_VERIFIED->value])->toBe(2);
});

it('matches verified account games cleanly while rejecting name-only false positives, nominal mismatches, membership-vs-currency, and inactive SKUs', function () {
    $ml = makeMatchProduct('mobile-legends', 'Mobile Legends', '86 Diamonds', true);
    $mlPass = makeMatchProduct('mobile-legends', 'Mobile Legends', 'Weekly Diamond Pass', true, '28000.00');
    $ff = makeMatchProduct('free-fire', 'Free Fire', '70 Diamonds', false, '10000.00');

    $priceList = new IakPriceListResult(
        items: [
            makeIakItem('ml86', 'Mobile Legends', '86 Diamonds'),
            makeIakItem('mlpass', 'Mobile Legends', 'Weekly Diamond Pass', 'Mobile Legends Weekly Diamond Pass'),
            // Inactive SKU for Free Fire + wrong nominal SKU
            makeIakItem('ff70_inactive', 'Free Fire', '70 Diamonds', '', 'game', 'non active'),
            makeIakItem('ff140', 'Free Fire', '140 Diamonds'),
            // Name-only false positive (different game/unit)
            makeIakItem('other86', 'Other Game', '86 Diamonds'),
        ],
        receivedCount: 5,
        validCount: 5,
        invalidCount: 0,
        duplicateCount: 0,
        activeCount: 4,
        nonActiveCount: 1,
    );

    $report = app(IakCatalogMatcher::class)->match(collect([$ml, $mlPass, $ff]), $priceList);

    $byId = collect($report->candidates)->keyBy('internalProductId');

    expect($byId[$ml->id]->matchStatus)->toBe(IakCatalogMatchStatus::VERIFIED_MATCH)
        ->and($byId[$ml->id]->matchedItem?->productCode)->toBe('ml86')
        ->and($byId[$mlPass->id]->matchStatus)->toBe(IakCatalogMatchStatus::POSSIBLE_MATCH)
        ->and($byId[$mlPass->id]->unresolvedIssues)->toContain('internal_product_type_is_currency_for_special_product')
        ->and($byId[$ff->id]->matchStatus)->toBe(IakCatalogMatchStatus::NO_MATCH);
});

it('never marks Steam Wallet, Wild Rift, or unverified account format games as VERIFIED_MATCH', function () {
    $steam = makeMatchProduct('steam-wallet', 'Steam Wallet', 'Steam Wallet Rp12.000', false, '14500.00');
    $wildRift = makeMatchProduct('wild-rift', 'League of Legends: Wild Rift', '425 Wild Cores', false, '52000.00');
    $roblox = makeMatchProduct('roblox', 'Roblox', '80 Robux', false, '15000.00');

    $priceList = new IakPriceListResult(
        items: [
            makeIakItem('sw12', 'Steam Wallet', 'Rp 12.000', 'Steam Wallet Rp 12.000', 'voucher'),
            makeIakItem('wr425', 'LoL Wild Rift', '425 Wild Cores'),
            makeIakItem('rbx80', 'Roblox', '80 Robux'),
        ],
        receivedCount: 3,
        validCount: 3,
        invalidCount: 0,
        duplicateCount: 0,
        activeCount: 3,
        nonActiveCount: 0,
    );

    $report = app(IakCatalogMatcher::class)->match(collect([$steam, $wildRift, $roblox]), $priceList);
    $byId = collect($report->candidates)->keyBy('internalProductId');

    expect($byId[$steam->id]->matchStatus)->toBe(IakCatalogMatchStatus::POSSIBLE_MATCH)
        ->and($byId[$steam->id]->unresolvedIssues)->toContain('voucher_delivery_not_implemented')
        ->and($byId[$wildRift->id]->matchStatus)->toBe(IakCatalogMatchStatus::POSSIBLE_MATCH)
        ->and($byId[$wildRift->id]->unresolvedIssues)->toContain('account_format_mismatch_requires_riot_tag')
        ->and($byId[$roblox->id]->matchStatus)->toBe(IakCatalogMatchStatus::POSSIBLE_MATCH)
        ->and($byId[$roblox->id]->unresolvedIssues)->toContain('account_format_unverified');
});

it('marks exact duplicates, case-insensitive collisions, invalidItems duplicates, multi-SKU matches, one-SKU-to-many-products, and duplicate internal denominations as AMBIGUOUS', function () {
    $mlCase = makeMatchProduct('mobile-legends', 'Mobile Legends', '86 Diamonds', true);
    $mlMulti = makeMatchProduct('mobile-legends', 'Mobile Legends', '172 Diamonds', true, '38000.00');
    $mlDupInt1 = makeMatchProduct('mobile-legends', 'Mobile Legends', '257 Diamonds', true, '58000.00');
    $mlDupInt2 = makeMatchProduct('mobile-legends', 'Mobile Legends', '257 Diamonds (Promo)', true, '58000.00');
    $codm = makeMatchProduct('call-of-duty-mobile', 'Call of Duty Mobile', '62 CP', false, '10000.00');

    $priceList = new IakPriceListResult(
        items: [
            // Case-insensitive collision ML86 vs ml86
            makeIakItem('ML86', 'Mobile Legends', '86 Diamonds'),
            makeIakItem('ml86', 'Mobile Legends', '172 Diamonds'),
            // Multiple SKUs matching 172 Diamonds
            makeIakItem('ml172_a', 'Mobile Legends', '172 Diamonds'),
            makeIakItem('ml172_b', 'Mobile Legends', '172 Diamonds'),
            // One SKU matching two internal 257 Diamonds products
            makeIakItem('ml257', 'Mobile Legends', '257 Diamonds'),
            // Duplicate recorded in invalidItems for codm62
            makeIakItem('codm62', 'Call of Duty Mobile', '62 CP'),
        ],
        receivedCount: 7,
        validCount: 6,
        invalidCount: 1,
        duplicateCount: 1,
        activeCount: 6,
        nonActiveCount: 0,
        invalidItems: [
            ['index' => 6, 'product_code' => 'CODM62', 'reason' => 'Duplicate product_code'],
        ],
    );

    $report = app(IakCatalogMatcher::class)->match(collect([$mlCase, $mlMulti, $mlDupInt1, $mlDupInt2, $codm]), $priceList);
    $byId = collect($report->candidates)->keyBy('internalProductId');

    expect($byId[$mlCase->id]->matchStatus)->toBe(IakCatalogMatchStatus::AMBIGUOUS)
        ->and($byId[$mlMulti->id]->matchStatus)->toBe(IakCatalogMatchStatus::AMBIGUOUS)
        ->and($byId[$mlDupInt1->id]->matchStatus)->toBe(IakCatalogMatchStatus::AMBIGUOUS)
        ->and($byId[$mlDupInt2->id]->matchStatus)->toBe(IakCatalogMatchStatus::AMBIGUOUS)
        ->and($byId[$codm->id]->matchStatus)->toBe(IakCatalogMatchStatus::AMBIGUOUS)
        ->and($report->collisionCount)->toBeGreaterThanOrEqual(2);
});

it('runs iak:catalog-match --dry-run safely in terminal and JSON modes with strict local file validation and zero HTTP/DB writes', function () {
    Http::fake();
    $ml = makeMatchProduct('mobile-legends', 'Mobile Legends', '86 Diamonds', true);

    $initialMappingCount = ProductProviderMapping::count();
    $initialProductCount = Product::count();
    $initialGameCount = Game::count();

    $expectedTotal = Product::count();

    // 1. Without --catalog -> CATALOG_NOT_AVAILABLE
    $exitCode = Artisan::call('iak:catalog-match', ['--dry-run' => true, '--json' => true]);
    $unavailableJson = json_decode(Artisan::output(), true);
    expect($exitCode)->toBe(0)
        ->and($unavailableJson['status_code'] ?? null)->toBe('CATALOG_NOT_AVAILABLE')
        ->and($unavailableJson['summary']['NOT_VERIFIED'] ?? null)->toBe($expectedTotal);

    // 2. Prepare safe local catalog directory
    $dir = storage_path('app/iak-catalogs');
    File::ensureDirectoryExists($dir);

    try {
        // Path traversal rejected
        $this->artisan('iak:catalog-match', ['--dry-run' => true, '--catalog' => '../.env'])
            ->assertFailed();

        // Malformed JSON rejected
        File::put($dir.'/malformed.json', '{bad-json');
        $this->artisan('iak:catalog-match', ['--dry-run' => true, '--catalog' => 'malformed.json'])
            ->assertFailed();

        // Invalid schema rejected
        File::put($dir.'/badschema.json', json_encode(['hello' => 'world']));
        $this->artisan('iak:catalog-match', ['--dry-run' => true, '--catalog' => 'badschema.json'])
            ->assertFailed();

        // Oversized (> 5 MB) rejected
        File::put($dir.'/huge.json', str_repeat('a', 5242885));
        $this->artisan('iak:catalog-match', ['--dry-run' => true, '--catalog' => 'huge.json'])
            ->assertFailed();

        // Valid catalog fixture -> terminal & JSON output
        File::put($dir.'/valid.json', json_encode([
            'data' => [
                'pricelist' => [
                    [
                        'product_code' => 'ml86',
                        'product_description' => 'Mobile Legends',
                        'product_nominal' => '86 Diamonds',
                        'product_details' => 'Mobile Legends 86 Diamonds',
                        'product_price' => 17000,
                        'product_type' => 'game',
                        'status' => 'active',
                    ],
                ],
            ],
        ]));

        $tableExit = Artisan::call('iak:catalog-match', ['--dry-run' => true, '--catalog' => 'valid.json']);
        $tableOutput = Artisan::output();
        expect($tableExit)->toBe(0)
            ->and($tableOutput)->toContain('VERIFIED_MATCH')
            ->and($tableOutput)->toContain('ml86');

        $jsonExit = Artisan::call('iak:catalog-match', ['--dry-run' => true, '--catalog' => 'valid.json', '--json' => true]);
        $validJson = json_decode(Artisan::output(), true);
        expect($jsonExit)->toBe(0)
            ->and($validJson['status_code'] ?? null)->toBe('CATALOG_AVAILABLE')
            ->and($validJson['summary']['VERIFIED_MATCH'] ?? null)->toBe(1);
    } finally {
        File::delete([
            $dir.'/malformed.json',
            $dir.'/badschema.json',
            $dir.'/huge.json',
            $dir.'/valid.json',
        ]);
    }

    Http::assertNothingSent();
    expect(ProductProviderMapping::count())->toBe($initialMappingCount)
        ->and(Product::count())->toBe($initialProductCount)
        ->and(Game::count())->toBe($initialGameCount);
});

it('downgrades Genshin Impact to POSSIBLE_MATCH, rejects ML requires_server_id mismatch, and keeps CODM verified', function () {
    $genshin = makeMatchProduct('genshin-impact', 'Genshin Impact', '60 Genesis Crystals', true, '16000.00');
    $mlMismatch = makeMatchProduct('mobile-legends', 'Mobile Legends', '86 Diamonds', false, '20000.00');
    $codm = makeMatchProduct('call-of-duty-mobile', 'Call of Duty Mobile', '62 CP', false, '10000.00');

    $priceList = new IakPriceListResult(
        items: [
            makeIakItem('gi60', 'Genshin Impact', '60 Genesis Crystals'),
            makeIakItem('ml86', 'Mobile Legends', '86 Diamonds'),
            makeIakItem('codm62', 'Call of Duty Mobile', '62 CP'),
        ],
        receivedCount: 3,
        validCount: 3,
        invalidCount: 0,
        duplicateCount: 0,
        activeCount: 3,
        nonActiveCount: 0,
    );

    $report = app(IakCatalogMatcher::class)->match(collect([$genshin, $mlMismatch, $codm]), $priceList);
    $byId = collect($report->candidates)->keyBy('internalProductId');

    expect($byId[$genshin->id]->matchStatus)->toBe(IakCatalogMatchStatus::POSSIBLE_MATCH)
        ->and($byId[$genshin->id]->unresolvedIssues)->toContain('account_format_unverified')
        ->and($byId[$mlMismatch->id]->matchStatus)->toBe(IakCatalogMatchStatus::POSSIBLE_MATCH)
        ->and($byId[$mlMismatch->id]->unresolvedIssues)->toContain('account_format_requires_server_id_mismatch')
        ->and($byId[$codm->id]->matchStatus)->toBe(IakCatalogMatchStatus::VERIFIED_MATCH);
});

it('classifies voucher PIN token boundaries accurately without false-positive on spin or shopping', function () {
    $matcher = app(IakCatalogMatcher::class);

    $voucherPin = makeIakItem('vpin', 'Game Voucher', 'Voucher PIN 10000', 'Voucher PIN Code');
    $pinCode = makeIakItem('pcode', 'Game Voucher', 'PIN Code 50000', 'Digital PIN Code');
    $spinCurrency = makeIakItem('ml86_spin', 'Mobile Legends', '86 Diamonds', 'Mobile Legends 86 Diamonds Bonus Spin');
    $shoppingCurrency = makeIakItem('ml172_shop', 'Mobile Legends', '172 Diamonds', 'Mobile Legends 172 Diamonds Easy Shopping');

    expect($matcher->classifyProviderSemanticType($voucherPin))->toBe('voucher')
        ->and($matcher->classifyProviderSemanticType($pinCode))->toBe('voucher')
        ->and($matcher->classifyProviderSemanticType($spinCurrency))->toBe('currency')
        ->and($matcher->classifyProviderSemanticType($shoppingCurrency))->toBe('currency');

    $ml = makeMatchProduct('mobile-legends', 'Mobile Legends', '86 Diamonds', true, '20000.00');
    $priceList = new IakPriceListResult(
        items: [$spinCurrency],
        receivedCount: 1,
        validCount: 1,
        invalidCount: 0,
        duplicateCount: 0,
        activeCount: 1,
        nonActiveCount: 0,
    );

    $report = $matcher->match(collect([$ml]), $priceList);
    expect($report->candidates[0]->matchStatus)->toBe(IakCatalogMatchStatus::VERIFIED_MATCH);
});

it('enforces bounded file size, JSON depth, absolute/directory/empty/UTF-8/symlink guards, price-list normalization parity, and JSON determinism', function () {
    Http::fake();
    $ml = makeMatchProduct('mobile-legends', 'Mobile Legends', '86 Diamonds', true, '20000.00');

    $dir = storage_path('app/iak-catalogs');
    File::ensureDirectoryExists($dir);
    $subDir = $dir.'/subdir';
    File::ensureDirectoryExists($subDir);
    $symlinkPath = $dir.'/escape-link.json';
    $createdSymlink = false;

    try {
        // Absolute paths rejected
        $this->artisan('iak:catalog-match', ['--dry-run' => true, '--catalog' => '/etc/passwd'])->assertFailed();
        $this->artisan('iak:catalog-match', ['--dry-run' => true, '--catalog' => 'C:\\Windows\\win.ini'])->assertFailed();

        // Directory input rejected
        $this->artisan('iak:catalog-match', ['--dry-run' => true, '--catalog' => 'subdir'])->assertFailed();

        // Empty file rejected
        File::put($dir.'/empty.json', '');
        $this->artisan('iak:catalog-match', ['--dry-run' => true, '--catalog' => 'empty.json'])->assertFailed();

        // Invalid UTF-8 rejected
        File::put($dir.'/badutf8.json', "{\"pricelist\":[\"\xB1\x31\"]}");
        $this->artisan('iak:catalog-match', ['--dry-run' => true, '--catalog' => 'badutf8.json'])->assertFailed();

        // JSON depth > 32 rejected
        $nested = ['pricelist' => []];
        $cursor = &$nested['pricelist'];
        for ($i = 0; $i < 40; $i++) {
            $cursor['nested'] = [];
            $cursor = &$cursor['nested'];
        }
        unset($cursor);
        File::put($dir.'/deep.json', (string) json_encode($nested));
        $this->artisan('iak:catalog-match', ['--dry-run' => true, '--catalog' => 'deep.json'])->assertFailed();

        // Exact 5 MB valid JSON accepted
        $baseJson = (string) json_encode(['data' => ['pricelist' => []]]);
        $paddingNeeded = 5242880 - strlen($baseJson);
        $exact5Mb = substr($baseJson, 0, -1).str_repeat(' ', $paddingNeeded).'}';
        expect(strlen($exact5Mb))->toBe(5242880);
        File::put($dir.'/exact5mb.json', $exact5Mb);
        $this->artisan('iak:catalog-match', ['--dry-run' => true, '--catalog' => 'exact5mb.json'])->assertSuccessful();

        // 5 MB + 1 byte rejected
        File::put($dir.'/over5mb.json', $exact5Mb.' ');
        $this->artisan('iak:catalog-match', ['--dry-run' => true, '--catalog' => 'over5mb.json'])->assertFailed();

        // Symlink escape rejected (portable check)
        $outsideTarget = base_path('composer.json');
        if (function_exists('symlink') && @symlink($outsideTarget, $symlinkPath)) {
            $createdSymlink = true;
            $this->artisan('iak:catalog-match', ['--dry-run' => true, '--catalog' => 'escape-link.json'])->assertFailed();
        }

        // Price list normalization parity: invalid product_code > 100, scientific notation, <= 0, non-numeric, and valid decimal + optional empty strings
        File::put($dir.'/parity.json', (string) json_encode([
            'data' => [
                'pricelist' => [
                    [
                        'product_code' => str_repeat('x', 101),
                        'product_description' => 'Mobile Legends',
                        'product_nominal' => '86 Diamonds',
                        'product_details' => 'Mobile Legends 86 Diamonds',
                        'product_price' => '17000',
                        'product_type' => 'game',
                        'status' => 'active',
                    ],
                    [
                        'product_code' => 'ml86_sci',
                        'product_description' => 'Mobile Legends',
                        'product_nominal' => '86 Diamonds',
                        'product_details' => 'Mobile Legends 86 Diamonds',
                        'product_price' => '1e4',
                        'product_type' => 'game',
                        'status' => 'active',
                    ],
                    [
                        'product_code' => 'ml86_zero',
                        'product_description' => 'Mobile Legends',
                        'product_nominal' => '86 Diamonds',
                        'product_details' => 'Mobile Legends 86 Diamonds',
                        'product_price' => '0',
                        'product_type' => 'game',
                        'status' => 'active',
                    ],
                    [
                        'product_code' => 'ml86_neg',
                        'product_description' => 'Mobile Legends',
                        'product_nominal' => '86 Diamonds',
                        'product_details' => 'Mobile Legends 86 Diamonds',
                        'product_price' => '-100',
                        'product_type' => 'game',
                        'status' => 'active',
                    ],
                    [
                        'product_code' => 'ml86_nan',
                        'product_description' => 'Mobile Legends',
                        'product_nominal' => '86 Diamonds',
                        'product_details' => 'Mobile Legends 86 Diamonds',
                        'product_price' => 'abc',
                        'product_type' => 'game',
                        'status' => 'active',
                    ],
                ],
            ],
        ]));

        $parityExit = Artisan::call('iak:catalog-match', ['--dry-run' => true, '--catalog' => 'parity.json', '--json' => true]);
        $parityJson = json_decode(Artisan::output(), true);
        expect($parityExit)->toBe(0)
            ->and($parityJson['summary']['VERIFIED_MATCH'] ?? null)->toBe(0)
            ->and($parityJson['summary']['invalid_catalog_entries'] ?? null)->toBe(5);

        // Valid decimal + optional empty strings -> null + deterministic JSON output
        File::put($dir.'/determinism.json', (string) json_encode([
            'data' => [
                'pricelist' => [
                    [
                        'product_code' => 'ml86',
                        'product_description' => 'Mobile Legends',
                        'product_nominal' => '86 Diamonds',
                        'product_details' => 'Mobile Legends 86 Diamonds',
                        'product_price' => '17000.5',
                        'product_type' => 'game',
                        'product_category' => '   ',
                        'active_period' => '',
                        'status' => 'active',
                    ],
                ],
            ],
        ]));

        Artisan::call('iak:catalog-match', ['--dry-run' => true, '--catalog' => 'determinism.json', '--json' => true]);
        $firstJsonOutput = Artisan::output();
        Artisan::call('iak:catalog-match', ['--dry-run' => true, '--catalog' => 'determinism.json', '--json' => true]);
        $secondJsonOutput = Artisan::output();

        $decodedDet = json_decode($firstJsonOutput, true);
        expect($firstJsonOutput)->toBe($secondJsonOutput)
            ->and($decodedDet['candidates'][0]['iak_price'] ?? null)->toBe('17000.50')
            ->and(array_key_exists('iak_category', $decodedDet['candidates'][0] ?? []))->toBeTrue()
            ->and($decodedDet['candidates'][0]['iak_category'])->toBeNull();
    } finally {
        if ($createdSymlink && file_exists($symlinkPath)) {
            @unlink($symlinkPath);
        }
        File::delete([
            $dir.'/empty.json',
            $dir.'/badutf8.json',
            $dir.'/deep.json',
            $dir.'/exact5mb.json',
            $dir.'/over5mb.json',
            $dir.'/parity.json',
            $dir.'/determinism.json',
        ]);
        File::deleteDirectory($subDir);
    }

    Http::assertNothingSent();
});

it('keeps duplicate SKU collisions through export -> snapshot -> matcher round-trip (AMBIGUOUS, never VERIFIED)', function () {
    config([
        'services.iak.enabled' => true,
        'services.iak.is_production' => false,
        'services.iak.base_url' => 'https://prepaid.iak.dev',
        'services.iak.username' => 'rt-user',
        'services.iak.api_key' => 'rt-secret-key',
    ]);

    $ml = makeMatchProduct('mobile-legends', 'Mobile Legends', '86 Diamonds', true);
    $initial = [
        Product::count(), Game::count(), ProductProviderMapping::count(),
        Order::count(), Payment::count(), TopUpTransaction::count(),
    ];

    Http::fake([
        'https://prepaid.iak.dev/api/pricelist' => Http::response([
            'rc' => '00',
            'data' => ['pricelist' => [
                ['product_code' => 'ml86', 'product_description' => 'Mobile Legends', 'product_nominal' => '86 Diamonds', 'product_details' => 'Mobile Legends 86 Diamonds', 'product_price' => 17000, 'product_type' => 'game', 'status' => 'active'],
                // Duplicate persis -> dibuang normalizer, hanya tercatat di invalid_items
                ['product_code' => 'ml86', 'product_description' => 'Mobile Legends', 'product_nominal' => '172 Diamonds', 'product_details' => 'Mobile Legends 172 Diamonds', 'product_price' => 33000, 'product_type' => 'game', 'status' => 'active'],
            ]],
        ], 200),
    ]);

    $file = null;
    $dir = storage_path('app/iak-catalogs');

    try {
        $exit = Artisan::call('iak:price-list', ['--status' => 'active', '--export' => true]);
        $out = Artisan::output();
        expect($exit)->toBe(0);
        preg_match('/Snapshot exported:\s*(iak-sandbox-[^\r\n]+\.json)/', $out, $m);
        $file = $m[1] ?? null;
        expect($file)->not->toBeNull();

        $snapshot = json_decode((string) file_get_contents($dir.'/'.$file), true);
        expect($snapshot['invalid_items'])->toHaveCount(1)
            ->and($snapshot['data']['pricelist'])->toHaveCount(1);

        Artisan::call('iak:catalog-match', ['--dry-run' => true, '--catalog' => $file, '--json' => true]);
        $report = json_decode(Artisan::output(), true);
        $candidate = collect($report['candidates'])->firstWhere('internal_product_id', $ml->id);

        expect($report['status_code'])->toBe('CATALOG_AVAILABLE')
            ->and($report['summary']['VERIFIED_MATCH'])->toBe(0)
            ->and($report['summary']['AMBIGUOUS'])->toBe(1)
            ->and($report['summary']['invalid_catalog_entries'])->toBe(1)
            ->and($report['summary']['sku_collisions'])->toBe(1)
            ->and($candidate['match_status'])->toBe('AMBIGUOUS')
            ->and($candidate['unresolved_issues'])->toContain('sku_code_collision')
            // entri invalid (nominal 172) tidak pernah menjadi kandidat SKU
            ->and($candidate['iak_nominal'])->toBe('86 Diamonds');
    } finally {
        if ($file !== null) {
            File::delete($dir.'/'.$file);
        }
    }

    expect([
        Product::count(), Game::count(), ProductProviderMapping::count(),
        Order::count(), Payment::count(), TopUpTransaction::count(),
    ])->toBe($initial);
    Http::assertSentCount(1);
});

it('validates invalid_items strictly, keeps valid items valid, and fails closed on malformed snapshot structure', function () {
    Http::fake();
    makeMatchProduct('mobile-legends', 'Mobile Legends', '86 Diamonds', true);

    $dir = storage_path('app/iak-catalogs');
    File::ensureDirectoryExists($dir);
    $validItem = ['product_code' => 'ml86', 'product_description' => 'Mobile Legends', 'product_nominal' => '86 Diamonds', 'product_details' => 'Mobile Legends 86 Diamonds', 'product_price' => '17000.00', 'product_type' => 'game', 'status' => 'active'];
    $files = [];

    $write = function (string $name, array $payload) use ($dir, &$files): string {
        File::put($dir.'/'.$name, (string) json_encode($payload));
        $files[] = $dir.'/'.$name;

        return $name;
    };

    try {
        $malformed = [
            'not-array' => 'oops',
            'entry-not-array' => ['oops'],
            'negative-index' => [['index' => -1, 'product_code' => 'a', 'reason' => 'x']],
            'string-index' => [['index' => '1', 'product_code' => 'a', 'reason' => 'x']],
            'long-code' => [['index' => 1, 'product_code' => str_repeat('c', 101), 'reason' => 'x']],
            'int-code' => [['index' => 1, 'product_code' => 123, 'reason' => 'x']],
            'missing-reason' => [['index' => 1, 'product_code' => 'a']],
            'long-reason' => [['index' => 1, 'product_code' => 'a', 'reason' => str_repeat('r', 201)]],
            'array-reason' => [['index' => 1, 'product_code' => 'a', 'reason' => ['raw' => 'payload']]],
        ];

        foreach ($malformed as $label => $invalidItems) {
            $name = $write("bad-{$label}.json", ['data' => ['pricelist' => [$validItem]], 'invalid_items' => $invalidItems]);
            $exit = Artisan::call('iak:catalog-match', ['--dry-run' => true, '--catalog' => $name, '--json' => true]);
            expect($exit)->toBe(1, "malformed invalid_items '{$label}' harus ditolak");
        }

        // Snapshot valid: metadata + invalid_items (kunci asing diabaikan) tidak membuat item valid menjadi invalid
        $name = $write('good-invalid.json', [
            'metadata' => ['source' => 'iak_sandbox', 'status_filter' => 'active'],
            'data' => ['pricelist' => [$validItem]],
            'invalid_items' => [['index' => 1, 'product_code' => 'zz9', 'reason' => 'Harga tidak valid', 'raw' => 'SECRET-RAW']],
        ]);
        $exit = Artisan::call('iak:catalog-match', ['--dry-run' => true, '--catalog' => $name, '--json' => true]);
        $output = Artisan::output();
        $report = json_decode($output, true);

        expect($exit)->toBe(0)
            ->and($output)->not->toContain('SECRET-RAW')
            ->and($report['summary']['VERIFIED_MATCH'])->toBe(1)
            ->and($report['summary']['invalid_catalog_entries'])->toBe(1)
            ->and($report['summary']['sku_collisions'])->toBe(0);
    } finally {
        File::delete($files);
    }

    Http::assertNothingSent();
});

it('treats empty snapshot catalogs as CATALOG_NOT_AVAILABLE with every product NOT_VERIFIED', function () {
    Http::fake();
    $ml = makeMatchProduct('mobile-legends', 'Mobile Legends', '86 Diamonds', true);
    $ff = makeMatchProduct('free-fire', 'Free Fire', '70 Diamonds', false, '10000.00');

    // Matcher langsung
    $empty = new IakPriceListResult(items: [], receivedCount: 0, validCount: 0, invalidCount: 0, duplicateCount: 0, activeCount: 0, nonActiveCount: 0);
    $direct = app(IakCatalogMatcher::class)->match(collect([$ml, $ff]), $empty);

    expect($direct->catalogAvailable)->toBeFalse()
        ->and($direct->statusCode)->toBe('CATALOG_NOT_AVAILABLE')
        ->and($direct->summaryCounts[IakCatalogMatchStatus::NOT_VERIFIED->value])->toBe(2)
        ->and($direct->summaryCounts[IakCatalogMatchStatus::NO_MATCH->value])->toBe(0)
        ->and($direct->candidates[0]->unresolvedIssues)->toContain('catalog_empty');

    // Via command: pricelist kosong, dan pricelist kosong yang hanya berisi invalid_items
    $dir = storage_path('app/iak-catalogs');
    File::ensureDirectoryExists($dir);

    try {
        File::put($dir.'/empty-snapshot.json', (string) json_encode(['data' => ['pricelist' => []], 'invalid_items' => []]));
        File::put($dir.'/only-invalid.json', (string) json_encode([
            'data' => ['pricelist' => []],
            'invalid_items' => [['index' => 0, 'product_code' => 'x1', 'reason' => 'Harga tidak valid']],
        ]));

        $expectedTotal = Product::count();

        foreach (['empty-snapshot.json' => 0, 'only-invalid.json' => 1] as $name => $invalidCount) {
            $exit = Artisan::call('iak:catalog-match', ['--dry-run' => true, '--catalog' => $name, '--json' => true]);
            $report = json_decode(Artisan::output(), true);

            expect($exit)->toBe(0)
                ->and($report['catalog_available'])->toBeFalse()
                ->and($report['status_code'])->toBe('CATALOG_NOT_AVAILABLE')
                ->and($report['summary']['NOT_VERIFIED'])->toBe($expectedTotal)
                ->and($report['summary']['NO_MATCH'])->toBe(0)
                ->and($report['summary']['VERIFIED_MATCH'])->toBe(0)
                ->and($report['summary']['invalid_catalog_entries'])->toBe($invalidCount);
        }
    } finally {
        File::delete([$dir.'/empty-snapshot.json', $dir.'/only-invalid.json']);
    }

    Http::assertNothingSent();
});
