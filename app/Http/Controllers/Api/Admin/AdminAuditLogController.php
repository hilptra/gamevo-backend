<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\IndexAdminAuditLogRequest;
use App\Http\Resources\Admin\AdminAuditLogResource;
use App\Services\Admin\AdminAuditLogService;
use Illuminate\Http\JsonResponse;

class AdminAuditLogController extends Controller
{
    public function __construct(
        private readonly AdminAuditLogService $adminAuditLogService,
    ) {}

    public function index(IndexAdminAuditLogRequest $request): JsonResponse
    {
        $result = $this->adminAuditLogService->list($request->validated());

        return AdminAuditLogResource::collection($result['audit_logs'])
            ->additional([
                'meta' => [
                    'filters' => $result['filters'],
                ],
            ])
            ->response();
    }
}
