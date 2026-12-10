<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PaymentWebhookLog;
use App\Services\PaymentWebhookService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PaymentWebhookController extends Controller
{
    public function __construct(
        private readonly PaymentWebhookService $webhookService
    ) {}

    public function handle(Request $request): JsonResponse
    {
        $payload = $request->all();

        $log = PaymentWebhookLog::create([
            'source' => 'midtrans',
            'payload' => $payload,
            'signature_valid' => false,
            'processed' => false,
        ]);

        if (! $this->webhookService->hasRequiredFields($payload)) {
            return response()->json(['message' => 'Missing or invalid webhook payload fields.'], 422);
        }

        if (! $this->webhookService->isValidSignature($payload)) {
            return response()->json(['message' => 'Invalid signature.'], 403);
        }

        $log->update(['signature_valid' => true]);

        $outcome = $this->webhookService->process($payload, $log);

        return match ($outcome) {
            'payment_not_found' => response()->json(['message' => 'Payment not found.'], 404),
            'amount_mismatch' => response()->json(['message' => 'Gross amount mismatch.'], 422),
            'invalid_status' => response()->json(['message' => 'Unsupported transaction status.'], 422),
            default => response()->json(['message' => 'Webhook processed.']),
        };
    }
}
