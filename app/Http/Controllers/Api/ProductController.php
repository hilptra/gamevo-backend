<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\IndexProductRequest;
use App\Http\Resources\ProductResource;
use App\Models\Product;
use Illuminate\Http\JsonResponse;

class ProductController extends Controller
{
    private const MAX_PER_PAGE = 50;

    private const DEFAULT_PER_PAGE = 15;

    public function index(IndexProductRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $perPage = min(
            max((int) ($validated['per_page'] ?? self::DEFAULT_PER_PAGE), 1),
            self::MAX_PER_PAGE
        );

        $products = Product::query()
            ->where('is_active', true)
            ->whereHas('game', fn ($query) => $query->where('is_active', true))
            ->when(isset($validated['game_id']), function ($query) use ($validated) {
                $query->where('game_id', (int) $validated['game_id']);
            })
            ->orderBy('sort_order')
            ->orderBy('id')
            ->paginate($perPage);

        return ProductResource::collection($products)->response();
    }
}
