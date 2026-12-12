<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PaymentWebhookLog;
use App\Services\PaymentWebhookService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PaymentWebhookController extends Controller
{
    /**
     * Maximum allowed webhook request body size (64 KB) to prevent unbounded log storage.
     */
    private const MAX_PAYLOAD_BYTES = 65536;

    public function __construct(
        private readonly PaymentWebhookService $webhookService
    ) {}

    public function handle(Request $request): JsonResponse
    {
        if (strlen((string) $request->getContent()) > self::MAX_PAYLOAD_BYTES) {
            return response()->json(['message' => 'Webhook payload too large.'], 413);
        }

        $payload = $request->all();

        if (! $this->webhookService->hasRequiredFields($payload)) {
            $diagnosticPayload = array_intersect_key(
                $payload,
                array_flip(['order_id', 'status_code', 'gross_amount', 'transaction_status', 'payment_type'])
            );
            $diagnosticPayload['_error'] = 'missing_or_invalid_required_fields';
            $diagnosticPayload['_keys'] = array_slice(array_keys($payload), 0, 20);

            PaymentWebhookLog::create([
                'source' => 'midtrans',
                'payload' => $diagnosticPayload,
                'signature_valid' => false,
                'processed' => false,
            ]);

            return response()->json(['message' => 'Missing or invalid webhook payload fields.'], 422);
        }

        $log = PaymentWebhookLog::create([
            'source' => 'midtrans',
            'payload' => $payload,
            'signature_valid' => false,
            'processed' => false,
        ]);

        if (! $this->webhookService->isValidSignature($payload)) {
            return response()->json(['message' => 'Invalid signature.'], 403);
        }

        $log->update(['signature_valid' => true]);

        $outcome = $this->webhookService->process($payload, $log);

        return match ($outcome) {
            'payment_not_found' => response()->json(['message' => 'Payment not found.'], 404),
            'order_id_mismatch' => response()->json(['message' => 'Order identity mismatch.'], 422),
            'reference_mismatch' => response()->json(['message' => 'Transaction reference mismatch.'], 422),
            'amount_mismatch' => response()->json(['message' => 'Gross amount mismatch.'], 422),
            'invalid_status' => response()->json(['message' => 'Unsupported transaction status.'], 422),
            'invalid_currency' => response()->json(['message' => 'Invalid transaction currency.'], 422),
            default => response()->json(['message' => 'Webhook processed.']),
        };
    }
}
