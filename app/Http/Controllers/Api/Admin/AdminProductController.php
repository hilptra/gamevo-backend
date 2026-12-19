<?php

namespace App\Http\Controllers\Api\Admin;

use App\Exceptions\ProductHasOrdersException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\IndexAdminProductRequest;
use App\Http\Requests\Admin\StoreAdminProductRequest;
use App\Http\Requests\Admin\UpdateAdminProductRequest;
use App\Http\Requests\Admin\UpdateAdminProductStatusRequest;
use App\Http\Resources\Admin\AdminProductResource;
use App\Models\Product;
use App\Services\Admin\AdminProductService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminProductController extends Controller
{
    public function __construct(
        private readonly AdminProductService $adminProductService,
    ) {}

    public function index(IndexAdminProductRequest $request): JsonResponse
    {
        $result = $this->adminProductService->list($request->validated());

        return AdminProductResource::collection($result['products'])
            ->additional([
                'meta' => [
                    'filters' => $result['filters'],
                ],
            ])
            ->response();
    }

    public function store(StoreAdminProductRequest $request): JsonResponse
    {
        $product = $this->adminProductService->create(
            $request->user(),
            $request->validated(),
            $request
        );

        return response()->json([
            'message' => 'Produk berhasil dibuat.',
            'data' => new AdminProductResource($product),
        ], 201);
    }

    public function show(Product $product): JsonResponse
    {
        return response()->json([
            'data' => new AdminProductResource(
                $this->adminProductService->show($product)
            ),
        ]);
    }

    public function update(UpdateAdminProductRequest $request, Product $product): JsonResponse
    {
        try {
            $updated = $this->adminProductService->update(
                $request->user(),
                $product,
                $request->validated(),
                $request
            );
        } catch (ProductHasOrdersException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 409);
        }

        return response()->json([
            'message' => 'Produk berhasil diperbarui.',
            'data' => new AdminProductResource($updated),
        ]);
    }

    public function updateStatus(UpdateAdminProductStatusRequest $request, Product $product): JsonResponse
    {
        $updated = $this->adminProductService->updateStatus(
            $request->user(),
            $product,
            (bool) $request->validated('is_active'),
            $request
        );

        return response()->json([
            'message' => 'Status produk berhasil diperbarui.',
            'data' => new AdminProductResource($updated),
        ]);
    }

    public function destroy(Request $request, Product $product): JsonResponse
    {
        try {
            $this->adminProductService->delete(
                $request->user(),
                $product,
                $request
            );
        } catch (ProductHasOrdersException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 409);
        }

        return response()->json([
            'message' => 'Produk berhasil dihapus.',
        ]);
    }
}
