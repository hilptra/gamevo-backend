<?php

namespace App\Http\Controllers\Api\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Auth\Events\Verified;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class EmailVerificationController extends Controller
{
    public function verify(string $id, string $hash): JsonResponse
    {
        $user = User::find((int) $id);

        if (! $user || ! hash_equals(sha1($user->getEmailForVerification()), $hash)) {
            return response()->json([
                'message' => 'Link verifikasi tidak valid.',
            ], 403);
        }

        if ($user->hasVerifiedEmail()) {
            return response()->json([
                'status' => 'already_verified',
                'message' => 'Email sudah terverifikasi.',
            ], 200);
        }

        $user->markEmailAsVerified();
        event(new Verified($user));

        return response()->json([
            'status' => 'verified',
            'message' => 'Verifikasi Email Berhasil.',
        ], 200);
    }

    public function resend(Request $request): JsonResponse
    {
        $user = $request->user();

        if ($user->hasVerifiedEmail()) {
            return response()->json([
                'status' => 'already_verified',
                'message' => 'Email sudah terverifikasi.',
            ], 200);
        }

        $user->sendEmailVerificationNotification();

        return response()->json([
            'status' => 'verification_link_sent',
            'message' => 'Link verifikasi berhasil dikirim ulang.',
        ], 200);
    }
}
