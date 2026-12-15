<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\IndexAdminPaymentRequest;
use App\Http\Resources\Admin\AdminPaymentResource;
use App\Models\Payment;
use App\Services\Admin\AdminPaymentService;
use Illuminate\Http\JsonResponse;

class AdminPaymentController extends Controller
{
    public function __construct(
        private readonly AdminPaymentService $adminPaymentService,
    ) {}

    public function index(IndexAdminPaymentRequest $request): JsonResponse
    {
        $result = $this->adminPaymentService->list($request->validated());

        return AdminPaymentResource::collection($result['payments'])
            ->additional([
                'meta' => [
                    'filters' => $result['filters'],
                ],
            ])
            ->response();
    }

    public function show(Payment $payment): JsonResponse
    {
        return response()->json([
            'data' => new AdminPaymentResource(
                $this->adminPaymentService->show($payment)
            ),
        ]);
    }
}
