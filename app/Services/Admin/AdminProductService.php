<?php

namespace App\Services\Admin;

use App\Enums\ProductType;
use App\Exceptions\ProductHasOrdersException;
use App\Models\Game;
use App\Models\Product;
use App\Models\User;
use App\Services\Catalog\CatalogQueryService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

class AdminProductService
{
    private const MAX_PER_PAGE = 50;

    private const DEFAULT_PER_PAGE = 15;

    public function __construct(
        private readonly AdminAuditLogger $auditLogger,
        private readonly CatalogQueryService $catalogQueryService,
    ) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return array{products: LengthAwarePaginator<int, Product>, filters: array<string, mixed>}
     */
    public function list(array $filters): array
    {
        $query = Product::query()
            ->with(['game:id,name,slug,is_active'])
            ->withCount('orders');

        if (is_string($filters['q'] ?? null)) {
            $this->applyProductOrGameSearch($query, $filters['q']);
        }

        if (isset($filters['game_id'])) {
            $query->where('game_id', (int) $filters['game_id']);
        }

        if (is_string($filters['product_type'] ?? null) && $filters['product_type'] !== '') {
            $query->where('product_type', $filters['product_type']);
        }

        if (array_key_exists('is_active', $filters) && $filters['is_active'] !== null && $filters['is_active'] !== '') {
            $query->where('is_active', filter_var($filters['is_active'], FILTER_VALIDATE_BOOLEAN));
        }

        match ($filters['sort'] ?? 'default') {
            'price_asc' => $query->orderBy('price')->orderBy('sort_order')->orderBy('id'),
            'price_desc' => $query->orderByDesc('price')->orderBy('sort_order')->orderBy('id'),
            default => $query->orderBy('sort_order')->orderBy('id'),
        };

        $perPage = min(
            max((int) ($filters['per_page'] ?? self::DEFAULT_PER_PAGE), 1),
            self::MAX_PER_PAGE
        );

        return [
            'products' => $query->paginate($perPage),
            'filters' => $this->getFilterOptions(),
        ];
    }

    public function show(Product $product): Product
    {
        return $this->loadAdminRelations($product);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(User $admin, array $data, ?Request $request = null): Product
    {
        return DB::transaction(function () use ($admin, $data, $request): Product {
            Game::query()
                ->whereKey((int) $data['game_id'])
                ->lockForUpdate()
                ->firstOrFail();

            $product = Product::create([
                'game_id' => (int) $data['game_id'],
                'name' => trim((string) $data['name']),
                'price' => $data['price'],
                'base_price' => $data['base_price'] ?? null,
                'product_type' => $data['product_type'] ?? ProductType::CURRENCY->value,
                'sort_order' => (int) ($data['sort_order'] ?? 0),
                'is_active' => (bool) ($data['is_active'] ?? true),
            ]);

            $loaded = $this->loadAdminRelations($product);

            $this->auditLogger->log(
                $admin,
                'product.created',
                'product',
                $loaded->id,
                "Membuat produk {$loaded->name}.",
                [
                    'after' => $this->snapshotAttributes($loaded),
                ],
                $request
            );

            $this->catalogQueryService->invalidateActiveFilterOptionsCache();

            return $loaded;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(User $admin, Product $product, array $data, ?Request $request = null): Product
    {
        return DB::transaction(function () use ($admin, $product, $data, $request): Product {
            /** @var Product $lockedProduct */
            $lockedProduct = Product::query()
                ->whereKey($product->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (array_key_exists('game_id', $data) && (int) $data['game_id'] !== (int) $lockedProduct->game_id) {
                if ($lockedProduct->orders()->exists()) {
                    throw new ProductHasOrdersException(
                        'Game produk tidak dapat diubah karena produk sudah memiliki riwayat pesanan.'
                    );
                }

                // Lock target Game after Product (consistent Product -> Game lock order).
                Game::query()
                    ->whereKey((int) $data['game_id'])
                    ->lockForUpdate()
                    ->firstOrFail();
            }

            $beforeAttributes = $this->snapshotAttributes($lockedProduct);
            $updates = [];

            if (array_key_exists('game_id', $data)) {
                $updates['game_id'] = (int) $data['game_id'];
            }

            if (array_key_exists('name', $data)) {
                $updates['name'] = trim((string) $data['name']);
            }

            if (array_key_exists('price', $data)) {
                $updates['price'] = $data['price'];
            }

            if (array_key_exists('base_price', $data)) {
                $updates['base_price'] = $data['base_price'];
            }

            if (array_key_exists('product_type', $data)) {
                $updates['product_type'] = $data['product_type'];
            }

            if (array_key_exists('sort_order', $data)) {
                $updates['sort_order'] = (int) $data['sort_order'];
            }

            if (array_key_exists('is_active', $data)) {
                $updates['is_active'] = (bool) $data['is_active'];
            }

            if ($updates !== []) {
                $lockedProduct->fill($updates);
                $lockedProduct->save();
            }

            $loaded = $this->loadAdminRelations($lockedProduct);
            $afterAttributes = $this->snapshotAttributes($loaded);

            $changedFields = [];
            $beforeChanged = [];
            $afterChanged = [];

            foreach ($afterAttributes as $field => $afterValue) {
                $beforeValue = $beforeAttributes[$field] ?? null;
                if ($beforeValue !== $afterValue) {
                    $changedFields[] = $field;
                    $beforeChanged[$field] = $beforeValue;
                    $afterChanged[$field] = $afterValue;
                }
            }

            $this->auditLogger->log(
                $admin,
                'product.updated',
                'product',
                $loaded->id,
                "Memperbarui produk {$loaded->name}.",
                [
                    'changed_fields' => $changedFields,
                    'before' => $beforeChanged,
                    'after' => $afterChanged,
                ],
                $request
            );

            if ($changedFields !== []) {
                $this->catalogQueryService->invalidateActiveFilterOptionsCache();
            }

            return $loaded;
        });
    }

    public function updateStatus(User $admin, Product $product, bool $isActive, ?Request $request = null): Product
    {
        return DB::transaction(function () use ($admin, $product, $isActive, $request): Product {
            /** @var Product $lockedProduct */
            $lockedProduct = Product::query()
                ->whereKey($product->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedProduct->is_active === $isActive) {
                return $this->loadAdminRelations($lockedProduct);
            }

            $previousStatus = $lockedProduct->is_active;
            $lockedProduct->is_active = $isActive;
            $lockedProduct->save();

            $loaded = $this->loadAdminRelations($lockedProduct);

            $this->auditLogger->log(
                $admin,
                'product.status_updated',
                'product',
                $loaded->id,
                $isActive
                    ? "Mengaktifkan produk {$loaded->name}."
                    : "Menonaktifkan produk {$loaded->name}.",
                [
                    'changed_fields' => ['is_active'],
                    'before' => ['is_active' => $previousStatus],
                    'after' => ['is_active' => $isActive],
                ],
                $request
            );

            $this->catalogQueryService->invalidateActiveFilterOptionsCache();

            return $loaded;
        });
    }

    public function delete(User $admin, Product $product, ?Request $request = null): void
    {
        DB::transaction(function () use ($admin, $product, $request): void {
            /** @var Product $lockedProduct */
            $lockedProduct = Product::query()
                ->whereKey($product->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedProduct->orders()->exists()) {
                throw new ProductHasOrdersException(
                    'Produk tidak dapat dihapus karena sudah memiliki pesanan. Nonaktifkan produk sebagai gantinya.'
                );
            }

            $snapshot = $this->snapshotAttributes($lockedProduct);
            $targetId = $lockedProduct->id;
            $productName = $lockedProduct->name;

            $lockedProduct->delete();

            $this->auditLogger->log(
                $admin,
                'product.deleted',
                'product',
                $targetId,
                "Menghapus produk {$productName}.",
                [
                    'before' => $snapshot,
                ],
                $request
            );

            $this->catalogQueryService->invalidateActiveFilterOptionsCache();
        });
    }

    /**
     * @param  Builder<Product>  $query
     */
    private function applyProductOrGameSearch(Builder $query, string $rawSearch): void
    {
        $trimmed = trim($rawSearch);
        if ($trimmed === '') {
            return;
        }

        $escaped = str_replace(
            ['!', '%', '_'],
            ['!!', '!%', '!_'],
            mb_strtolower($trimmed, 'UTF-8')
        );

        $pattern = "%{$escaped}%";
        $productNameColumn = $query->qualifyColumn('name');

        $query->where(function (Builder $subQuery) use ($productNameColumn, $pattern): void {
            $subQuery->whereRaw("LOWER({$productNameColumn}) LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereHas('game', function (Builder $gameQuery) use ($pattern): void {
                    $gameNameColumn = $gameQuery->qualifyColumn('name');
                    $gameSlugColumn = $gameQuery->qualifyColumn('slug');

                    $gameQuery->whereRaw("LOWER({$gameNameColumn}) LIKE ? ESCAPE '!'", [$pattern])
                        ->orWhereRaw("LOWER({$gameSlugColumn}) LIKE ? ESCAPE '!'", [$pattern]);
                });
        });
    }

    private function loadAdminRelations(Product $product): Product
    {
        return $product
            ->load(['game:id,name,slug,is_active'])
            ->loadCount('orders');
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshotAttributes(Product $product): array
    {
        $productType = $product->product_type instanceof ProductType
            ? $product->product_type->value
            : (string) ($product->product_type ?? ProductType::CURRENCY->value);

        return [
            'game_id' => (int) $product->game_id,
            'name' => $product->name,
            'price' => $product->price !== null ? (string) $product->price : null,
            'base_price' => $product->base_price !== null ? (string) $product->base_price : null,
            'product_type' => $productType,
            'sort_order' => (int) $product->sort_order,
            'is_active' => (bool) $product->is_active,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function getFilterOptions(): array
    {
        return [
            'games' => Game::query()
                ->orderBy('name')
                ->orderBy('id')
                ->get(['id', 'name', 'slug', 'is_active'])
                ->map(static fn (Game $game): array => [
                    'id' => $game->id,
                    'name' => $game->name,
                    'slug' => $game->slug,
                    'is_active' => (bool) $game->is_active,
                ])
                ->values()
                ->all(),
            'product_types' => array_map(
                static fn (ProductType $type): array => [
                    'value' => $type->value,
                    'label' => $type->label(),
                ],
                ProductType::cases()
            ),
        ];
    }
}
