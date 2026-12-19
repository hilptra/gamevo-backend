<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\IndexAdminOrderRequest;
use App\Http\Resources\Admin\AdminOrderResource;
use App\Models\Order;
use App\Services\Admin\AdminOrderService;
use Illuminate\Http\JsonResponse;

class AdminOrderController extends Controller
{
    public function __construct(
        private readonly AdminOrderService $adminOrderService,
    ) {}

    public function index(IndexAdminOrderRequest $request): JsonResponse
    {
        $result = $this->adminOrderService->list($request->validated());

        return AdminOrderResource::collection($result['orders'])
            ->additional([
                'meta' => [
                    'filters' => $result['filters'],
                ],
            ])
            ->response();
    }

    public function show(Order $order): JsonResponse
    {
        return response()->json([
            'data' => new AdminOrderResource(
                $this->adminOrderService->show($order)
            ),
        ]);
    }
}
