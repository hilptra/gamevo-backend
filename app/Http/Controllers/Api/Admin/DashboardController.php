<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\DashboardIndexRequest;
use App\Http\Resources\Admin\AdminDashboardResource;
use App\Services\Admin\AdminDashboardService;
use Illuminate\Http\JsonResponse;

class DashboardController extends Controller
{
    public function __construct(
        private readonly AdminDashboardService $dashboardService,
    ) {}

    public function show(DashboardIndexRequest $request): JsonResponse
    {
        return response()->json([
            'data' => new AdminDashboardResource(
                $this->dashboardService->getMetrics($request->validated())
            ),
        ]);
    }
}
