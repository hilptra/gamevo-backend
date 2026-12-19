<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\TopUp\TopUpPreSubmissionException;
use App\Http\Controllers\Controller;
use App\Services\TopUp\Iak\IakCallbackService;
use App\Services\TopUp\Iak\IakSandboxConfig;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class IakCallbackController extends Controller
{
    private const MAX_PAYLOAD_BYTES = 65536;

    public function __construct(
        private readonly IakSandboxConfig $config,
        private readonly IakCallbackService $callbackService,
    ) {}

    public function handle(Request $request): JsonResponse
    {
        try {
            $callbackConfig = $this->config->validatedCallbackConfig();
        } catch (TopUpPreSubmissionException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        }

        $sourceIp = $request->ip();
        if (
            ! is_string($sourceIp)
            || trim($sourceIp) === ''
            || filter_var($sourceIp, FILTER_VALIDATE_IP) === false
            || ! in_array($sourceIp, $callbackConfig['allowed_ips'], true)
        ) {
            Log::warning('IAK Sandbox callback rejected due to unauthorized source IP', [
                'source_ip' => is_string($sourceIp) ? $sourceIp : null,
            ]);

            return response()->json(['message' => 'Unauthorized callback source IP.'], 403);
        }

        $rawContent = (string) $request->getContent();
        if (strlen($rawContent) > self::MAX_PAYLOAD_BYTES) {
            return response()->json(['message' => 'Callback payload too large.'], 413);
        }

        $decoded = json_decode($rawContent, true);
        if (json_last_error() !== JSON_ERROR_NONE || ! is_array($decoded)) {
            return response()->json(['message' => 'Malformed JSON callback payload.'], 422);
        }

        if (! $this->callbackService->hasRequiredStructure($decoded)) {
            $this->callbackService->recordRejectedEvent($decoded, $sourceIp, 'invalid_payload');

            return response()->json(['message' => 'Missing or invalid callback payload fields.'], 422);
        }

        if (! $this->callbackService->verifySignature($decoded, $callbackConfig['username'], $callbackConfig['api_key'])) {
            $log = $this->callbackService->recordRejectedEvent($decoded, $sourceIp, 'invalid_signature');

            Log::warning('IAK Sandbox callback rejected due to invalid signature', [
                'callback_log_id' => $log->id,
                'ref_id' => $log->ref_id,
                'source_ip' => $sourceIp,
            ]);

            return response()->json(['message' => 'Invalid signature.'], 403);
        }

        $result = $this->callbackService->ingest($decoded, $sourceIp);

        return response()->json([
            'message' => match ($result['outcome']) {
                'transaction_not_found' => 'Top-up transaction not found.',
                'unsupported_status', 'contradictory_status' => 'Unsupported or contradictory callback status.',
                'provider_mismatch', 'reference_mismatch', 'product_code_mismatch', 'customer_id_mismatch', 'identity_unverified' => 'Callback transaction identity validation failed.',
                default => 'Callback event recorded.',
            },
            'outcome' => $result['outcome'],
        ], $result['http_status']);
    }
}
