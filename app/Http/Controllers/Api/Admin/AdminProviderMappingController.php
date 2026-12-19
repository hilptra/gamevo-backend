<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\IndexAdminProviderMappingRequest;
use App\Http\Requests\Admin\StoreAdminProviderMappingRequest;
use App\Http\Requests\Admin\UpdateAdminProviderMappingRequest;
use App\Http\Requests\Admin\UpdateAdminProviderMappingStatusRequest;
use App\Http\Resources\Admin\AdminProviderMappingResource;
use App\Models\ProductProviderMapping;
use App\Services\Admin\AdminProviderMappingService;
use Illuminate\Http\JsonResponse;

class AdminProviderMappingController extends Controller
{
    public function __construct(
        private readonly AdminProviderMappingService $service,
    ) {}

    public function index(IndexAdminProviderMappingRequest $request): JsonResponse
    {
        $mappings = $this->service->list($request->validated());

        return AdminProviderMappingResource::collection($mappings)->response();
    }

    public function store(StoreAdminProviderMappingRequest $request): JsonResponse
    {
        $mapping = $this->service->create(
            $request->user(),
            $request->validated(),
            $request
        );

        return response()->json([
            'message' => 'Mapping provider berhasil dibuat.',
            'data' => new AdminProviderMappingResource($mapping),
        ], 201);
    }

    public function show(ProductProviderMapping $productProviderMapping): JsonResponse
    {
        return response()->json([
            'data' => new AdminProviderMappingResource(
                $this->service->show($productProviderMapping)
            ),
        ]);
    }

    public function update(
        UpdateAdminProviderMappingRequest $request,
        ProductProviderMapping $productProviderMapping,
    ): JsonResponse {
        $updated = $this->service->update(
            $request->user(),
            $productProviderMapping,
            $request->validated(),
            $request
        );

        return response()->json([
            'message' => 'Mapping provider berhasil diperbarui.',
            'data' => new AdminProviderMappingResource($updated),
        ]);
    }

    public function updateStatus(
        UpdateAdminProviderMappingStatusRequest $request,
        ProductProviderMapping $productProviderMapping,
    ): JsonResponse {
        $updated = $this->service->updateStatus(
            $request->user(),
            $productProviderMapping,
            (bool) $request->validated('is_active'),
            $request
        );

        return response()->json([
            'message' => 'Status mapping provider berhasil diperbarui.',
            'data' => new AdminProviderMappingResource($updated),
        ]);
    }
}
