<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\IndexGameRequest;
use App\Http\Requests\ShowGameRequest;
use App\Http\Resources\GameResource;
use App\Models\Game;
use App\Services\Catalog\CatalogQueryService;
use Illuminate\Http\JsonResponse;

class GameController extends Controller
{
    private const MAX_PER_PAGE = 50;

    private const DEFAULT_PER_PAGE = 15;

    public function __construct(
        private readonly CatalogQueryService $catalogQueryService
    ) {}

    public function index(IndexGameRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $taxonomyConstraint = $this->catalogQueryService->activeTaxonomyConstraint();

        $query = Game::query()
            ->where('is_active', true)
            ->with([
                'platforms' => $taxonomyConstraint,
                'genres' => $taxonomyConstraint,
                'tags' => $taxonomyConstraint,
            ]);

        $this->catalogQueryService->applyGameFilters($query, $validated);
        $query->orderBy('name')->orderBy('id');

        $filters = $this->catalogQueryService->getActiveFilterOptions();
        $hasPagination = isset($validated['page']) || isset($validated['per_page']);

        if (! $hasPagination) {
            return response()->json([
                'data' => GameResource::collection($query->get()),
                'meta' => [
                    'filters' => $filters,
                ],
            ]);
        }

        $perPage = min(
            max((int) ($validated['per_page'] ?? self::DEFAULT_PER_PAGE), 1),
            self::MAX_PER_PAGE
        );

        return GameResource::collection($query->paginate($perPage))
            ->additional([
                'meta' => [
                    'filters' => $filters,
                ],
            ])
            ->response();
    }

    public function show(ShowGameRequest $request, string $slug): JsonResponse
    {
        $validated = $request->validated();
        $taxonomyConstraint = $this->catalogQueryService->activeTaxonomyConstraint();

        $game = Game::where('slug', $slug)
            ->where('is_active', true)
            ->with([
                'platforms' => $taxonomyConstraint,
                'genres' => $taxonomyConstraint,
                'tags' => $taxonomyConstraint,
                'products' => function ($query) use ($validated): void {
                    $query->where('is_active', true);
                    $this->catalogQueryService->applyProductFilters($query, $validated);
                },
            ])
            ->firstOrFail();

        return response()->json([
            'data' => new GameResource($game),
        ]);
    }
}
