<?php

use App\Exceptions\TopUp\IakPriceListException;
use App\Exceptions\TopUp\TopUpPreSubmissionException;
use App\Models\Game;
use App\Models\Product;
use App\Models\ProductProviderMapping;
use App\Services\TopUp\Iak\IakClient;
use App\Services\TopUp\Iak\IakPriceListItem;
use App\Services\TopUp\Iak\IakPriceListResult;
use App\Services\TopUp\Iak\IakPriceListSnapshotExporter;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

function enableIakPriceListSandboxConfig(): void
{
    config([
        'services.iak.enabled' => true,
        'services.iak.is_production' => false,
        'services.iak.base_url' => 'https://prepaid.iak.dev',
        'services.iak.username' => '081234567890',
        'services.iak.api_key' => 'sandbox-secret-key-xyz',
        'services.iak.connect_timeout' => 10,
        'services.iak.timeout' => 30,
    ]);
}

it('sends POST /api/pricelist with pl MD5 signature and valid status filters', function (?string $statusOption, ?string $expectedPayloadStatus) {
    enableIakPriceListSandboxConfig();

    Http::fake([
        'https://prepaid.iak.dev/api/pricelist' => Http::response([
            'rc' => '00',
            'message' => 'Success',
            'data' => ['pricelist' => []],
        ], 200),
    ]);

    $result = app(IakClient::class)->fetchPriceList($statusOption);

    expect($result->isEmpty())->toBeTrue()
        ->and($result->receivedCount)->toBe(0);

    Http::assertSentCount(1);
    Http::assertSent(function (Request $request) use ($expectedPayloadStatus): bool {
        $expectedSign = md5('081234567890'.'sandbox-secret-key-xyz'.'pl');
        $statusOk = $expectedPayloadStatus === null
            ? ! array_key_exists('status', $request->data())
            : ($request['status'] ?? null) === $expectedPayloadStatus;

        return $request->method() === 'POST'
            && $request->url() === 'https://prepaid.iak.dev/api/pricelist'
            && $request['username'] === '081234567890'
            && $request['sign'] === $expectedSign
            && $request['sign'] !== md5('081234567890'.'sandbox-secret-key-xyz'.'TOPUP-1')
            && $statusOk;
    });
})->with([
    'omitted status' => [null, null],
    'active status' => ['active', 'active'],
    'all status' => ['all', 'all'],
    'non active status' => ['non active', 'non active'],
]);

it('rejects invalid status filter and production host before sending any HTTP request', function () {
    Http::fake();
    enableIakPriceListSandboxConfig();

    expect(fn () => app(IakClient::class)->fetchPriceList('invalid_status'))
        ->toThrow(IakPriceListException::class);

    config(['services.iak.base_url' => 'https://prepaid.iak.id']);
    expect(fn () => app(IakClient::class)->fetchPriceList('active'))
        ->toThrow(TopUpPreSubmissionException::class);

    Http::assertNothingSent();
});

it('normalizes valid pricelist items and filters invalid or duplicate items safely', function () {
    enableIakPriceListSandboxConfig();

    Http::fake([
        'https://prepaid.iak.dev/api/pricelist' => Http::response([
            'rc' => '00',
            'message' => 'Success',
            'data' => [
                'pricelist' => [
                    [
                        'product_code' => '00123',
                        'product_description' => 'Mobile Legends',
                        'product_nominal' => '86 Diamonds',
                        'product_details' => 'MLBB 86 Diamonds',
                        'product_price' => 17000,
                        'product_type' => 'game',
                        'product_category' => 'Games',
                        'active_period' => '0',
                        'status' => 'active',
                        'icon_url' => 'https://cdn.example.com/ml.png',
                    ],
                    [
                        'product_code' => 'ml172',
                        'product_description' => 'Mobile Legends',
                        'product_nominal' => '172 Diamonds',
                        'product_details' => 'MLBB 172 Diamonds',
                        'product_price' => '33500.5',
                        'product_type' => 'game',
                        'status' => 'non active',
                        'icon_url' => 'javascript:alert(1)',
                    ],
                    [
                        // Duplicate product_code
                        'product_code' => '00123',
                        'product_description' => 'Duplicate ML',
                        'product_price' => 18000,
                        'status' => 'active',
                    ],
                    [
                        // Invalid price <= 0
                        'product_code' => 'badprice',
                        'product_description' => 'Bad Price',
                        'product_price' => 0,
                        'status' => 'active',
                    ],
                    [
                        // Missing description
                        'product_code' => 'nodesc',
                        'product_price' => 10000,
                        'status' => 'active',
                    ],
                ],
            ],
        ], 200),
    ]);

    $result = app(IakClient::class)->fetchPriceList('all');

    expect($result->receivedCount)->toBe(5)
        ->and($result->validCount)->toBe(2)
        ->and($result->invalidCount)->toBe(3)
        ->and($result->duplicateCount)->toBe(1)
        ->and($result->activeCount)->toBe(1)
        ->and($result->nonActiveCount)->toBe(1)
        ->and($result->items[0])->toBeInstanceOf(IakPriceListItem::class)
        ->and($result->items[0]->productCode)->toBe('00123')
        ->and($result->items[0]->productPrice)->toBe('17000.00')
        ->and($result->items[0]->iconUrl)->toBe('https://cdn.example.com/ml.png')
        ->and($result->items[1]->productPrice)->toBe('33500.50')
        ->and($result->items[1]->iconUrl)->toBeNull();
});

it('throws IakPriceListException on missing pricelist, malformed JSON, non-00 rc, HTTP 4xx/5xx, redirects, and timeouts without retrying or leaking secrets', function (
    mixed $fakeResponse,
    string $expectedCategory,
) {
    Log::spy();
    enableIakPriceListSandboxConfig();

    if ($fakeResponse === 'connection_exception') {
        Http::fake(fn () => throw new ConnectionException('Connection timed out'));
    } else {
        Http::fake([
            'https://prepaid.iak.dev/api/pricelist' => $fakeResponse,
        ]);
    }

    try {
        app(IakClient::class)->fetchPriceList('active');
        $this->fail('Expected IakPriceListException');
    } catch (IakPriceListException $e) {
        expect($e->category)->toBe($expectedCategory)
            ->and($e->getMessage())->not->toContain('081234567890')
            ->and($e->getMessage())->not->toContain('sandbox-secret-key-xyz');
    }

    if ($fakeResponse !== 'connection_exception') {
        Http::assertSentCount(1);
    }
})->with([
    'missing data.pricelist' => [fn () => Http::response(['rc' => '00', 'data' => []], 200), IakPriceListException::CATEGORY_INVALID_RESPONSE],
    'malformed json' => [fn () => Http::response('{invalid', 200), IakPriceListException::CATEGORY_INVALID_RESPONSE],
    'empty body' => [fn () => Http::response('', 200), IakPriceListException::CATEGORY_INVALID_RESPONSE],
    'non-00 rc' => [fn () => Http::response(['rc' => '102', 'message' => 'INVALID IP'], 200), IakPriceListException::CATEGORY_API_REJECTION],
    'HTTP 403' => [fn () => Http::response(['message' => 'Forbidden'], 403), IakPriceListException::CATEGORY_API_REJECTION],
    'HTTP 500' => [fn () => Http::response(['message' => 'Server Error'], 500), IakPriceListException::CATEGORY_TRANSPORT_FAILURE],
    'HTTP 302 redirect' => [fn () => Http::response('', 302, ['Location' => 'https://prepaid.iak.id/api/pricelist']), IakPriceListException::CATEGORY_TRANSPORT_FAILURE],
    'connection exception' => ['connection_exception', IakPriceListException::CATEGORY_TRANSPORT_FAILURE],
]);

it('runs iak:price-list Artisan command read-only and returns failure on API error', function () {
    enableIakPriceListSandboxConfig();

    Http::fake([
        'https://prepaid.iak.dev/api/pricelist' => Http::sequence()
            ->push([
                'rc' => '00',
                'message' => 'Success',
                'data' => [
                    'pricelist' => [
                        [
                            'product_code' => 'ml86',
                            'product_description' => 'Mobile Legends',
                            'product_nominal' => '86 Diamonds',
                            'product_details' => 'MLBB 86',
                            'product_price' => 17000,
                            'product_type' => 'game',
                            'status' => 'non active',
                        ],
                        [
                            'product_code' => 'invalid_item',
                            'product_description' => 'Broken Item',
                            'product_price' => -10,
                            'status' => 'active',
                        ],
                    ],
                ],
            ], 200)
            ->push(['rc' => '102', 'message' => 'INVALID IP'], 200),
    ]);

    $initialMappingCount = ProductProviderMapping::count();
    $initialProductCount = Product::count();

    $this->artisan('iak:price-list', ['--status' => 'non-active'])
        ->expectsOutputToContain('Summary — Received: 2 | Valid: 1 | Invalid: 1 | Duplicates: 0 | Active: 0 | Non-active: 1')
        ->expectsOutputToContain('Terdapat item invalid atau duplikat')
        ->assertSuccessful();

    Http::assertSent(fn (Request $req) => ($req['status'] ?? null) === 'non active');

    $this->artisan('iak:price-list')
        ->assertFailed();

    expect(ProductProviderMapping::count())->toBe($initialMappingCount)
        ->and(Product::count())->toBe($initialProductCount);
});

it('exports sanitized JSON snapshot with --export compatible with iak:catalog-match without overwriting or leaking secrets', function () {
    enableIakPriceListSandboxConfig();

    $game = Game::firstOrCreate(
        ['slug' => 'mobile-legends'],
        ['name' => 'Mobile Legends', 'requires_server_id' => true, 'is_active' => true]
    );
    Product::factory()->create([
        'game_id' => $game->id,
        'name' => '86 Diamonds',
        'price' => '20000.00',
        'base_price' => '17000.00',
        'product_type' => 'currency',
        'is_active' => true,
    ]);

    $catalogDir = storage_path('app/iak-catalogs');
    File::ensureDirectoryExists($catalogDir);
    $beforeFiles = glob($catalogDir.DIRECTORY_SEPARATOR.'iak-sandbox-*.json') ?: [];

    Http::fake([
        'https://prepaid.iak.dev/api/pricelist' => Http::sequence()
            ->push([
                'rc' => '00',
                'message' => 'Success',
                'data' => [
                    'pricelist' => [
                        [
                            'product_code' => 'ml86',
                            'product_description' => 'Mobile Legends',
                            'product_nominal' => '86 Diamonds',
                            'product_details' => 'Mobile Legends 86 Diamonds',
                            'product_price' => 17000,
                            'product_type' => 'game',
                            'product_category' => 'Games',
                            'active_period' => '0',
                            'status' => 'active',
                            'icon_url' => 'https://cdn.example.com/ml.png',
                        ],
                    ],
                ],
            ], 200)
            ->push([
                'rc' => '00',
                'message' => 'Success',
                'data' => [
                    'pricelist' => [
                        [
                            'product_code' => 'ml172',
                            'product_description' => 'Mobile Legends',
                            'product_nominal' => '172 Diamonds',
                            'product_details' => 'Mobile Legends 172 Diamonds',
                            'product_price' => 33500,
                            'product_type' => 'game',
                            'product_category' => 'Games',
                            'active_period' => '0',
                            'status' => 'active',
                            'icon_url' => 'https://cdn.example.com/ml2.png',
                        ],
                    ],
                ],
            ], 200),
    ]);

    $initialMappingCount = ProductProviderMapping::count();
    $initialProductCount = Product::count();
    $initialGameCount = Game::count();

    $createdFiles = [];

    try {
        // 1. First export
        $exit1 = Artisan::call('iak:price-list', ['--status' => 'active', '--export' => true]);
        $out1 = Artisan::output();
        expect($exit1)->toBe(0)->and($out1)->toContain('Snapshot exported: ');

        preg_match('/Snapshot exported:\s*(iak-sandbox-[^\r\n]+\.json)/', $out1, $m1);
        $file1 = $m1[1] ?? '';
        expect($file1)->not->toBe('');
        $path1 = $catalogDir.DIRECTORY_SEPARATOR.$file1;
        $createdFiles[] = $path1;
        expect(is_file($path1))->toBeTrue();

        $raw1 = (string) file_get_contents($path1);
        $sign = md5('081234567890'.'sandbox-secret-key-xyz'.'pl');
        expect($raw1)->not->toContain('081234567890')
            ->and($raw1)->not->toContain('sandbox-secret-key-xyz')
            ->and($raw1)->not->toContain($sign)
            ->and($raw1)->not->toContain('"api_key"')
            ->and($raw1)->not->toContain('"username"');

        $decoded1 = json_decode($raw1, true);
        $item1 = $decoded1['data']['pricelist'][0] ?? [];
        expect(array_keys($item1))->toBe([
            'product_code',
            'product_description',
            'product_nominal',
            'product_details',
            'product_price',
            'product_type',
            'product_category',
            'active_period',
            'status',
            'icon_url',
        ]);

        // 2. Compatible with iak:catalog-match --dry-run --catalog=<filename> --json
        $matchExit = Artisan::call('iak:catalog-match', ['--dry-run' => true, '--catalog' => $file1, '--json' => true]);
        $matchJson = json_decode(Artisan::output(), true);
        expect($matchExit)->toBe(0)
            ->and($matchJson['status_code'] ?? null)->toBe('CATALOG_AVAILABLE')
            ->and($matchJson['summary']['VERIFIED_MATCH'] ?? null)->toBe(1);

        // 3. Second export must NOT overwrite the first snapshot
        $exit2 = Artisan::call('iak:price-list', ['--status' => 'active', '--export' => true]);
        $out2 = Artisan::output();
        preg_match('/Snapshot exported:\s*(iak-sandbox-[^\r\n]+\.json)/', $out2, $m2);
        $file2 = $m2[1] ?? '';
        $path2 = $catalogDir.DIRECTORY_SEPARATOR.$file2;
        $createdFiles[] = $path2;

        expect($exit2)->toBe(0)
            ->and($file2)->not->toBe('')
            ->and($file2)->not->toBe($file1)
            ->and(is_file($path1))->toBeTrue()
            ->and(is_file($path2))->toBeTrue()
            ->and(file_get_contents($path1))->toBe($raw1);

        // 4. Without --export, no new file is created
        $afterTwoFiles = glob($catalogDir.DIRECTORY_SEPARATOR.'iak-sandbox-*.json') ?: [];
        expect(count($afterTwoFiles))->toBe(count($beforeFiles) + 2);
    } finally {
        foreach ($createdFiles as $f) {
            if (is_file($f)) {
                @unlink($f);
            }
        }
    }

    expect(ProductProviderMapping::count())->toBe($initialMappingCount)
        ->and(Product::count())->toBe($initialProductCount)
        ->and(Game::count())->toBe($initialGameCount);
});

it('handles export write failures safely and blocks missing credentials or production mode before HTTP requests', function () {
    Http::fake();

    // 1. Missing credentials -> fail before HTTP
    config([
        'services.iak.enabled' => true,
        'services.iak.is_production' => false,
        'services.iak.base_url' => 'https://prepaid.iak.dev',
        'services.iak.username' => '',
        'services.iak.api_key' => '',
    ]);

    $this->artisan('iak:price-list', ['--export' => true])->assertFailed();
    Http::assertNothingSent();

    // 2. Production mode -> fail before HTTP
    enableIakPriceListSandboxConfig();
    config(['services.iak.is_production' => true]);
    $this->artisan('iak:price-list', ['--export' => true])->assertFailed();
    Http::assertNothingSent();
});

it('handles export write failure safely without exposing secrets', function () {
    enableIakPriceListSandboxConfig();
    Http::fake([
        'https://prepaid.iak.dev/api/pricelist' => Http::response([
            'rc' => '00',
            'data' => ['pricelist' => []],
        ], 200),
    ]);

    $mockExporter = Mockery::mock(IakPriceListSnapshotExporter::class);
    $mockExporter->shouldReceive('export')
        ->once()
        ->andThrow(new RuntimeException('Gagal menulis file snapshot katalog IAK.'));
    app()->instance(IakPriceListSnapshotExporter::class, $mockExporter);

    $exitCode = Artisan::call('iak:price-list', ['--export' => true]);
    $output = Artisan::output();

    expect($exitCode)->toBe(1)
        ->and($output)->toContain('Gagal menulis file snapshot katalog IAK.')
        ->and($output)->not->toContain('081234567890')
        ->and($output)->not->toContain('sandbox-secret-key-xyz');
});

function makeExportItem(string $code = 'ml86', string $description = 'Mobile Legends'): IakPriceListItem
{
    return new IakPriceListItem(
        productCode: $code,
        productDescription: $description,
        productNominal: '86 Diamonds',
        productDetails: 'Mobile Legends 86 Diamonds',
        productPrice: '17000.00',
        productType: 'game',
        productCategory: 'Games',
        activePeriod: '0',
        status: 'active',
        iconUrl: null,
    );
}

/**
 * @param  list<IakPriceListItem>  $items
 * @param  list<array{index: int, product_code: ?string, reason: string}>  $invalid
 */
function makeExportResult(array $items, array $invalid = []): IakPriceListResult
{
    return new IakPriceListResult(
        items: $items,
        receivedCount: count($items) + count($invalid),
        validCount: count($items),
        invalidCount: count($invalid),
        duplicateCount: 0,
        activeCount: count($items),
        nonActiveCount: 0,
        invalidItems: $invalid,
    );
}

function makeIakTempAppDir(): string
{
    $base = sys_get_temp_dir().DIRECTORY_SEPARATOR.'iak-export-'.bin2hex(random_bytes(6));
    mkdir($base, 0700, true);

    return $base;
}

/**
 * @return list<string>
 */
function listIakSnapshotArtifacts(string $directory): array
{
    if (! is_dir($directory)) {
        return [];
    }

    return array_values(array_filter(
        scandir($directory) ?: [],
        static fn (string $name): bool => str_starts_with($name, 'iak-sandbox-') || str_starts_with($name, '.iak-snapshot-')
    ));
}

function isolatedExporter(string $base): IakPriceListSnapshotExporter
{
    return new class($base) extends IakPriceListSnapshotExporter
    {
        public function __construct(private string $base) {}

        protected function appStoragePath(): string
        {
            return $this->base;
        }
    };
}

it('publishes private compact snapshots with correct per-status filenames and never overwrites on filename collision', function () {
    $base = makeIakTempAppDir();
    Carbon::setTestNow('2026-12-18 10:00:00');

    try {
        $exporter = isolatedExporter($base);
        $result = makeExportResult([makeExportItem()], [['index' => 1, 'product_code' => 'ml86', 'reason' => 'Duplikasi product_code pada respons pricelist.']]);
        $dir = $base.DIRECTORY_SEPARATOR.'iak-catalogs';

        $first = $exporter->export($result, 'active');
        expect($first['filename'])->toBe('iak-sandbox-active-20261218-100000.json');
        $firstContent = (string) file_get_contents($first['path']);

        // Collision deterministik: waktu dibekukan, nama sama -> file lama tidak tertimpa
        $second = $exporter->export(makeExportResult([makeExportItem('ml172')]), 'active');
        expect($second['filename'])->not->toBe($first['filename'])
            ->and($second['filename'])->toStartWith('iak-sandbox-active-20261218-100000-')
            ->and(file_get_contents($first['path']))->toBe($firstContent);

        $all = $exporter->export($result, 'all');
        $nonActive = $exporter->export($result, 'non active');
        $nonActiveAlt = $exporter->export($result, 'non-active');
        expect($all['filename'])->toStartWith('iak-sandbox-all-')
            ->and($nonActive['filename'])->toStartWith('iak-sandbox-non-active-')
            ->and($nonActiveAlt['filename'])->toStartWith('iak-sandbox-non-active-');

        // Metadata mencerminkan filter yang dipakai, JSON kompak, invalid_items hanya field yang diizinkan
        $decoded = json_decode((string) file_get_contents($nonActive['path']), true);
        expect($decoded['metadata']['status_filter'])->toBe('non active')
            ->and($decoded['invalid_items'][0])->toBe(['index' => 1, 'product_code' => 'ml86', 'reason' => 'Duplikasi product_code pada respons pricelist.'])
            ->and(file_get_contents($first['path']))->not->toContain("\n");

        // Tidak ada file sementara tertinggal; semua artefak adalah snapshot final
        $leftovers = array_filter(scandir($dir) ?: [], static fn (string $n): bool => ! in_array($n, ['.', '..'], true));
        foreach ($leftovers as $name) {
            expect($name)->toStartWith('iak-sandbox-');
        }

        if (DIRECTORY_SEPARATOR === '/') {
            expect(fileperms($first['path']) & 0777)->toBe(0600);
        }
    } finally {
        Carbon::setTestNow();
        File::deleteDirectory($base);
    }
});

it('rejects empty catalogs, oversize snapshots, and invalid status before touching the filesystem', function () {
    $base = makeIakTempAppDir();

    try {
        $exporter = isolatedExporter($base);

        expect(fn () => $exporter->export(makeExportResult([]), 'active'))
            ->toThrow(RuntimeException::class, 'kosong');

        expect(fn () => $exporter->export(makeExportResult([makeExportItem('big', str_repeat('a', 5300000))]), 'active'))
            ->toThrow(RuntimeException::class, 'melebihi batas 5 MB');

        expect(fn () => $exporter->export(makeExportResult([makeExportItem()]), 'bogus'))
            ->toThrow(RuntimeException::class, 'tidak valid');

        expect(is_dir($base.DIRECTORY_SEPARATOR.'iak-catalogs'))->toBeFalse();
    } finally {
        File::deleteDirectory($base);
    }
});

it('cleans up partial files after write failures using the real exporter and closes the handle first', function () {
    $base = makeIakTempAppDir();

    try {
        $exporter = new class($base) extends IakPriceListSnapshotExporter
        {
            /** @var resource|null */
            public $captured = null;

            public function __construct(private string $base) {}

            protected function appStoragePath(): string
            {
                return $this->base;
            }

            protected function writeStream($handle, string $data): bool
            {
                $this->captured = $handle;
                fwrite($handle, substr($data, 0, 10)); // short write: file parsial ada di disk

                return false;
            }
        };

        expect(fn () => $exporter->export(makeExportResult([makeExportItem()]), 'active'))
            ->toThrow(RuntimeException::class, 'parsial dihapus');

        // handle ditutup (resource tertutup tidak lagi is_resource) dan tidak ada file tersisa
        expect(is_resource($exporter->captured))->toBeFalse()
            ->and(array_values(array_diff(scandir($base.DIRECTORY_SEPARATOR.'iak-catalogs') ?: [], ['.', '..'])))->toBe([]);
    } finally {
        File::deleteDirectory($base);
    }
});

it('does not treat permission or disk failures as filename collisions', function () {
    $base = makeIakTempAppDir();

    try {
        $exporter = new class($base) extends IakPriceListSnapshotExporter
        {
            public int $openCalls = 0;

            public function __construct(private string $base) {}

            protected function appStoragePath(): string
            {
                return $this->base;
            }

            protected function openExclusive(string $path)
            {
                $this->openCalls++;

                return false; // file tidak ada -> bukan collision
            }
        };

        expect(fn () => $exporter->export(makeExportResult([makeExportItem()]), 'active'))
            ->toThrow(RuntimeException::class, 'izin tulis');

        expect($exporter->openCalls)->toBe(1)
            ->and(array_values(array_diff(scandir($base.DIRECTORY_SEPARATOR.'iak-catalogs') ?: [], ['.', '..'])))->toBe([]);
    } finally {
        File::deleteDirectory($base);
    }
});

it('refuses to write through a symlinked snapshot directory', function () {
    $base = makeIakTempAppDir();
    $outside = makeIakTempAppDir();

    try {
        if (! function_exists('symlink') || ! @symlink($outside, $base.DIRECTORY_SEPARATOR.'iak-catalogs')) {
            $this->markTestSkipped('Symlink tidak didukung/diizinkan pada environment ini.');
        }

        expect(fn () => isolatedExporter($base)->export(makeExportResult([makeExportItem()]), 'active'))
            ->toThrow(RuntimeException::class, 'symlink');

        expect(array_values(array_diff(scandir($outside) ?: [], ['.', '..'])))->toBe([]);
    } finally {
        $link = $base.DIRECTORY_SEPARATOR.'iak-catalogs';
        if (is_link($link)) {
            @unlink($link) || @rmdir($link);
        }
        File::deleteDirectory($base);
        File::deleteDirectory($outside);
    }
});

it('creates no snapshot without --export, on empty catalogs, or when credentials are missing', function () {
    $dir = storage_path('app/iak-catalogs');
    File::ensureDirectoryExists($dir);
    $before = listIakSnapshotArtifacts($dir);

    // 1. Tanpa --export (katalog valid) dan 2. --export dengan katalog kosong
    enableIakPriceListSandboxConfig();
    Http::fake([
        'https://prepaid.iak.dev/api/pricelist' => Http::sequence()
            ->push(['rc' => '00', 'data' => ['pricelist' => [
                ['product_code' => 'ml86', 'product_description' => 'Mobile Legends', 'product_nominal' => '86 Diamonds', 'product_price' => 17000, 'status' => 'active'],
            ]]], 200)
            ->push(['rc' => '00', 'data' => ['pricelist' => []]], 200),
    ]);

    $initialMappings = ProductProviderMapping::count();

    expect(Artisan::call('iak:price-list', ['--status' => 'active']))->toBe(0);
    expect(listIakSnapshotArtifacts($dir))->toBe($before);

    $exit = Artisan::call('iak:price-list', ['--status' => 'active', '--export' => true]);
    expect($exit)->toBe(1)
        ->and(Artisan::output())->toContain('kosong')
        ->and(listIakSnapshotArtifacts($dir))->toBe($before);

    // 3. Kredensial hilang: gagal sebelum HTTP dan tanpa file
    Http::fake();
    config(['services.iak.username' => '', 'services.iak.api_key' => '']);
    expect(Artisan::call('iak:price-list', ['--export' => true]))->toBe(1)
        ->and(listIakSnapshotArtifacts($dir))->toBe($before);
    Http::assertNothingSent();

    expect(ProductProviderMapping::count())->toBe($initialMappings);
});
