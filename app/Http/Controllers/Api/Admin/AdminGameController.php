<?php

namespace App\Http\Controllers\Api\Admin;

use App\Exceptions\GameHasProductsException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\IndexAdminGameRequest;
use App\Http\Requests\Admin\StoreAdminGameRequest;
use App\Http\Requests\Admin\UpdateAdminGameRequest;
use App\Http\Requests\Admin\UpdateAdminGameStatusRequest;
use App\Http\Resources\Admin\AdminGameResource;
use App\Models\Game;
use App\Services\Admin\AdminGameService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminGameController extends Controller
{
    public function __construct(
        private readonly AdminGameService $adminGameService,
    ) {}

    public function index(IndexAdminGameRequest $request): JsonResponse
    {
        $result = $this->adminGameService->list($request->validated());

        return AdminGameResource::collection($result['games'])
            ->additional([
                'meta' => [
                    'filters' => $result['filters'],
                ],
            ])
            ->response();
    }

    public function store(StoreAdminGameRequest $request): JsonResponse
    {
        $game = $this->adminGameService->create(
            $request->user(),
            $request->validated(),
            $request
        );

        return response()->json([
            'message' => 'Game berhasil dibuat.',
            'data' => new AdminGameResource($game),
        ], 201);
    }

    public function show(Game $game): JsonResponse
    {
        return response()->json([
            'data' => new AdminGameResource(
                $this->adminGameService->show($game)
            ),
        ]);
    }

    public function update(UpdateAdminGameRequest $request, Game $game): JsonResponse
    {
        $updated = $this->adminGameService->update(
            $request->user(),
            $game,
            $request->validated(),
            $request
        );

        return response()->json([
            'message' => 'Game berhasil diperbarui.',
            'data' => new AdminGameResource($updated),
        ]);
    }

    public function updateStatus(UpdateAdminGameStatusRequest $request, Game $game): JsonResponse
    {
        $updated = $this->adminGameService->updateStatus(
            $request->user(),
            $game,
            (bool) $request->validated('is_active'),
            $request
        );

        return response()->json([
            'message' => 'Status game berhasil diperbarui.',
            'data' => new AdminGameResource($updated),
        ]);
    }

    public function destroy(Request $request, Game $game): JsonResponse
    {
        try {
            $this->adminGameService->delete(
                $request->user(),
                $game,
                $request
            );
        } catch (GameHasProductsException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 409);
        }

        return response()->json([
            'message' => 'Game berhasil dihapus.',
        ]);
    }
}
