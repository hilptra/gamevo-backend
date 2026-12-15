<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\IndexAdminTopUpRequest;
use App\Http\Resources\Admin\AdminTopUpResource;
use App\Models\TopUpTransaction;
use App\Services\Admin\AdminTopUpService;
use Illuminate\Http\JsonResponse;

class AdminTopUpController extends Controller
{
    public function __construct(
        private readonly AdminTopUpService $adminTopUpService,
    ) {}

    public function index(IndexAdminTopUpRequest $request): JsonResponse
    {
        $result = $this->adminTopUpService->list($request->validated());

        return AdminTopUpResource::collection($result['top_ups'])
            ->additional([
                'meta' => [
                    'filters' => $result['filters'],
                ],
            ])
            ->response();
    }

    public function show(TopUpTransaction $topUpTransaction): JsonResponse
    {
        return response()->json([
            'data' => new AdminTopUpResource(
                $this->adminTopUpService->show($topUpTransaction)
            ),
        ]);
    }
}
