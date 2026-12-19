<?php

namespace App\Services\Admin;

use App\Exceptions\GameHasProductsException;
use App\Models\Game;
use App\Models\Genre;
use App\Models\Platform;
use App\Models\Tag;
use App\Models\User;
use App\Services\Catalog\CatalogQueryService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AdminGameService
{
    private const MAX_PER_PAGE = 50;

    private const DEFAULT_PER_PAGE = 15;

    private const TAXONOMY_RELATIONS = [
        'platform' => 'platforms',
        'genre' => 'genres',
        'tag' => 'tags',
    ];

    public function __construct(
        private readonly AdminAuditLogger $auditLogger,
        private readonly CatalogQueryService $catalogQueryService,
    ) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return array{games: LengthAwarePaginator<int, Game>, filters: array<string, mixed>}
     */
    public function list(array $filters): array
    {
        $query = Game::query()
            ->with([
                'platforms' => static fn ($q) => $q->orderBy('sort_order')->orderBy('id'),
                'genres' => static fn ($q) => $q->orderBy('sort_order')->orderBy('id'),
                'tags' => static fn ($q) => $q->orderBy('sort_order')->orderBy('id'),
            ])
            ->withCount('products');

        if (is_string($filters['q'] ?? null)) {
            $this->applyNameOrSlugSearch($query, $filters['q']);
        }

        if (array_key_exists('is_active', $filters) && $filters['is_active'] !== null && $filters['is_active'] !== '') {
            $query->where('is_active', filter_var($filters['is_active'], FILTER_VALIDATE_BOOLEAN));
        }

        foreach (self::TAXONOMY_RELATIONS as $param => $relation) {
            $slug = $filters[$param] ?? null;
            if (! is_string($slug) || $slug === '') {
                continue;
            }

            $query->whereHas($relation, function (Builder $relationQuery) use ($slug): void {
                $relationQuery->where('slug', $slug);
            });
        }

        $query->orderBy('name')->orderBy('id');

        $perPage = min(
            max((int) ($filters['per_page'] ?? self::DEFAULT_PER_PAGE), 1),
            self::MAX_PER_PAGE
        );

        return [
            'games' => $query->paginate($perPage),
            'filters' => $this->getActiveTaxonomyOptions(),
        ];
    }

    public function show(Game $game): Game
    {
        return $this->loadAdminRelations($game);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(User $admin, array $data, ?Request $request = null): Game
    {
        return DB::transaction(function () use ($admin, $data, $request): Game {
            $name = trim((string) $data['name']);
            $slug = isset($data['slug']) && is_string($data['slug']) && trim($data['slug']) !== ''
                ? trim($data['slug'])
                : $this->generateUniqueSlug($name);

            $game = Game::create([
                'name' => $name,
                'slug' => $slug,
                'thumbnail' => $this->normalizeThumbnail($data['thumbnail'] ?? null),
                'requires_server_id' => (bool) ($data['requires_server_id'] ?? false),
                'is_active' => (bool) ($data['is_active'] ?? true),
            ]);

            $taxonomyMetadata = $this->syncTaxonomies($game, $data);

            $loaded = $this->loadAdminRelations($game);

            $this->auditLogger->log(
                $admin,
                'game.created',
                'game',
                $loaded->id,
                "Membuat game {$loaded->name}.",
                array_filter([
                    'after' => $this->snapshotAttributes($loaded),
                    'taxonomy' => $taxonomyMetadata !== [] ? $taxonomyMetadata : null,
                ], static fn ($value) => $value !== null),
                $request
            );

            $this->catalogQueryService->invalidateActiveFilterOptionsCache();

            return $loaded;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(User $admin, Game $game, array $data, ?Request $request = null): Game
    {
        return DB::transaction(function () use ($admin, $game, $data, $request): Game {
            /** @var Game $lockedGame */
            $lockedGame = Game::query()
                ->whereKey($game->id)
                ->lockForUpdate()
                ->firstOrFail();

            $beforeAttributes = $this->snapshotAttributes($lockedGame);
            $updates = [];

            if (array_key_exists('name', $data)) {
                $updates['name'] = trim((string) $data['name']);
            }

            if (array_key_exists('slug', $data)) {
                $updates['slug'] = trim((string) $data['slug']);
            }

            if (array_key_exists('thumbnail', $data)) {
                $updates['thumbnail'] = $this->normalizeThumbnail($data['thumbnail']);
            }

            if (array_key_exists('requires_server_id', $data)) {
                $updates['requires_server_id'] = (bool) $data['requires_server_id'];
            }

            if (array_key_exists('is_active', $data)) {
                $updates['is_active'] = (bool) $data['is_active'];
            }

            if ($updates !== []) {
                $lockedGame->fill($updates);
                $lockedGame->save();
            }

            $taxonomyBefore = [];
            foreach (['platform_ids' => 'platforms', 'genre_ids' => 'genres', 'tag_ids' => 'tags'] as $key => $relation) {
                if (array_key_exists($key, $data)) {
                    $taxonomyBefore[$key] = $lockedGame->{$relation}()->pluck("{$relation}.id")->map(fn ($id) => (int) $id)->values()->all();
                }
            }

            $taxonomyAfter = $this->syncTaxonomies($lockedGame, $data);

            $loaded = $this->loadAdminRelations($lockedGame);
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

            foreach ($taxonomyAfter as $key => $afterIds) {
                $beforeIds = $taxonomyBefore[$key] ?? [];
                if ($beforeIds !== $afterIds) {
                    $changedFields[] = $key;
                    $beforeChanged[$key] = $beforeIds;
                    $afterChanged[$key] = $afterIds;
                }
            }

            $this->auditLogger->log(
                $admin,
                'game.updated',
                'game',
                $loaded->id,
                "Memperbarui game {$loaded->name}.",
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

    public function updateStatus(User $admin, Game $game, bool $isActive, ?Request $request = null): Game
    {
        return DB::transaction(function () use ($admin, $game, $isActive, $request): Game {
            /** @var Game $lockedGame */
            $lockedGame = Game::query()
                ->whereKey($game->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedGame->is_active === $isActive) {
                return $this->loadAdminRelations($lockedGame);
            }

            $previousStatus = $lockedGame->is_active;
            $lockedGame->is_active = $isActive;
            $lockedGame->save();

            $loaded = $this->loadAdminRelations($lockedGame);

            $this->auditLogger->log(
                $admin,
                'game.status_updated',
                'game',
                $loaded->id,
                $isActive
                    ? "Mengaktifkan game {$loaded->name}."
                    : "Menonaktifkan game {$loaded->name}.",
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

    public function delete(User $admin, Game $game, ?Request $request = null): void
    {
        DB::transaction(function () use ($admin, $game, $request): void {
            /** @var Game $lockedGame */
            $lockedGame = Game::query()
                ->whereKey($game->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedGame->products()->exists()) {
                throw new GameHasProductsException(
                    'Game tidak dapat dihapus karena masih memiliki produk. Nonaktifkan game sebagai gantinya.'
                );
            }

            $snapshot = $this->snapshotAttributes($lockedGame);
            $targetId = $lockedGame->id;
            $gameName = $lockedGame->name;

            $lockedGame->delete();

            $this->auditLogger->log(
                $admin,
                'game.deleted',
                'game',
                $targetId,
                "Menghapus game {$gameName}.",
                [
                    'before' => $snapshot,
                ],
                $request
            );

            $this->catalogQueryService->invalidateActiveFilterOptionsCache();
        });
    }

    /**
     * @param  Builder<Game>  $query
     */
    private function applyNameOrSlugSearch(Builder $query, string $rawSearch): void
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
        $nameColumn = $query->qualifyColumn('name');
        $slugColumn = $query->qualifyColumn('slug');

        $query->where(function (Builder $subQuery) use ($nameColumn, $slugColumn, $pattern): void {
            $subQuery->whereRaw("LOWER({$nameColumn}) LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereRaw("LOWER({$slugColumn}) LIKE ? ESCAPE '!'", [$pattern]);
        });
    }

    private function generateUniqueSlug(string $name): string
    {
        $baseSlug = rtrim(substr(Str::slug($name), 0, 240), '-');
        if ($baseSlug === '') {
            $baseSlug = 'game';
        }

        $candidate = $baseSlug;
        $suffix = 2;

        while (Game::query()->where('slug', $candidate)->exists()) {
            $candidate = "{$baseSlug}-{$suffix}";
            $suffix++;
        }

        return $candidate;
    }

    private function normalizeThumbnail(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, list<int>>
     */
    private function syncTaxonomies(Game $game, array $data): array
    {
        $synced = [];

        $map = [
            'platform_ids' => 'platforms',
            'genre_ids' => 'genres',
            'tag_ids' => 'tags',
        ];

        foreach ($map as $key => $relation) {
            if (! array_key_exists($key, $data)) {
                continue;
            }

            $ids = is_array($data[$key])
                ? array_values(array_unique(array_map('intval', $data[$key])))
                : [];

            $game->{$relation}()->sync($ids);
            $synced[$key] = $ids;
        }

        return $synced;
    }

    private function loadAdminRelations(Game $game): Game
    {
        return $game
            ->load([
                'platforms' => static fn ($q) => $q->orderBy('sort_order')->orderBy('id'),
                'genres' => static fn ($q) => $q->orderBy('sort_order')->orderBy('id'),
                'tags' => static fn ($q) => $q->orderBy('sort_order')->orderBy('id'),
            ])
            ->loadCount('products');
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshotAttributes(Game $game): array
    {
        return [
            'name' => $game->name,
            'slug' => $game->slug,
            'thumbnail' => $game->thumbnail,
            'requires_server_id' => (bool) $game->requires_server_id,
            'is_active' => (bool) $game->is_active,
        ];
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    private function getActiveTaxonomyOptions(): array
    {
        $mapper = static fn ($item): array => [
            'id' => $item->id,
            'name' => $item->name,
            'slug' => $item->slug,
        ];

        return [
            'platforms' => Platform::query()
                ->where('is_active', true)
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get()
                ->map($mapper)
                ->values()
                ->all(),
            'genres' => Genre::query()
                ->where('is_active', true)
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get()
                ->map($mapper)
                ->values()
                ->all(),
            'tags' => Tag::query()
                ->where('is_active', true)
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get()
                ->map($mapper)
                ->values()
                ->all(),
        ];
    }
}
