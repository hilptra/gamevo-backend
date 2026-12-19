<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\IndexAdminUserRequest;
use App\Http\Resources\Admin\AdminUserResource;
use App\Models\User;
use App\Services\Admin\AdminUserService;
use Illuminate\Http\JsonResponse;

class AdminUserController extends Controller
{
    public function __construct(
        private readonly AdminUserService $adminUserService,
    ) {}

    public function index(IndexAdminUserRequest $request): JsonResponse
    {
        $result = $this->adminUserService->list($request->validated());

        return AdminUserResource::collection($result['users'])
            ->additional([
                'meta' => [
                    'filters' => $result['filters'],
                ],
            ])
            ->response();
    }

    public function show(User $user): JsonResponse
    {
        return response()->json([
            'data' => new AdminUserResource(
                $this->adminUserService->show($user)
            ),
        ]);
    }
}
