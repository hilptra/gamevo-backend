<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\ChangePasswordRequest;
use App\Http\Requests\Auth\UpdateProfileRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;
use Throwable;

class ProfileController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        return response()->json([
            'data' => [
                'user' => new UserResource($request->user()),
            ],
        ], 200);
    }

    public function update(UpdateProfileRequest $request): JsonResponse
    {
        $user = $request->user();
        $validated = $request->validated();

        $emailChanged = array_key_exists('email', $validated)
            && User::normalizeEmail($validated['email']) !== User::normalizeEmail((string) $user->email);

        try {
            DB::transaction(function () use ($user, $validated, $emailChanged): void {
                $user->fill($validated);

                if ($emailChanged) {
                    $user->forceFill(['email_verified_at' => null]);
                }

                $user->save();
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([
                'email' => [__('validation.unique', ['attribute' => 'email'])],
            ]);
        }

        $freshUser = $user->fresh();

        if ($emailChanged && $freshUser && ! $freshUser->hasVerifiedEmail()) {
            try {
                $freshUser->sendEmailVerificationNotification();
            } catch (Throwable $exception) {
                Log::warning('Failed to enqueue email verification notification after profile email change.', [
                    'user_id' => $freshUser->id,
                    'exception_class' => $exception::class,
                ]);
            }
        }

        return response()->json([
            'data' => [
                'user' => new UserResource($freshUser),
            ],
            'message' => 'Profil berhasil diperbarui',
        ]);
    }

    public function changePassword(ChangePasswordRequest $request): JsonResponse
    {
        $user = $request->user();

        $user->forceFill([
            'password' => Hash::make($request->password),
        ])->save();

        $currentToken = $user->currentAccessToken();

        if ($currentToken instanceof PersonalAccessToken) {
            $user->tokens()->where('id', '!=', $currentToken->id)->delete();
        } else {
            $user->tokens()->delete();
        }

        return response()->json([
            'data' => new UserResource($user->fresh()),
            'message' => 'Password berhasil diubah',
        ]);
    }
}
