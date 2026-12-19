<?php

namespace App\Services\TopUp\Iak;

use App\Enums\PaymentStatus;
use App\Models\Order;
use App\Models\Payment;
use App\Models\TopUpCallbackLog;
use App\Models\TopUpTransaction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class IakCallbackService
{
    public const PROVIDER = 'iak';

    /**
     * Allowlist of non-sensitive fields permitted in durable callback event inbox.
     *
     * @var array<int, string>
     */
    private const ALLOWED_PAYLOAD_FIELDS = [
        'ref_id',
        'tr_id',
        'product_code',
        'customer_id',
        'status',
        'rc',
        'message',
        'price',
    ];

    public function __construct(
        private readonly IakSandboxConfig $config,
    ) {}

    /**
     * Validate structural presence and types of required IAK callback fields.
     *
     * @param  array<string, mixed>  $decoded
     */
    public function hasRequiredStructure(array $decoded): bool
    {
        if (! isset($decoded['data']) || ! is_array($decoded['data'])) {
            return false;
        }

        if (! isset($decoded['sign']) || ! is_string($decoded['sign']) || trim($decoded['sign']) === '') {
            return false;
        }

        $data = $decoded['data'];

        if (! isset($data['ref_id']) || ! is_string($data['ref_id']) || trim($data['ref_id']) === '' || strlen(trim($data['ref_id'])) > 64) {
            return false;
        }

        $trId = $this->normalizeTransactionId($data['tr_id'] ?? null);
        if ($trId === null) {
            return false;
        }

        if (! isset($data['status']) || is_bool($data['status']) || (! is_int($data['status']) && ! is_string($data['status'])) || trim((string) $data['status']) === '') {
            return false;
        }

        if ($this->normalizeRc($data['rc'] ?? null) === null) {
            return false;
        }

        return true;
    }

    /**
     * Verify callback MD5 signature using server-side Sandbox credentials and constant-time comparison.
     *
     * @param  array<string, mixed>  $decoded
     */
    public function verifySignature(array $decoded, string $username, string $apiKey): bool
    {
        if (! $this->hasRequiredStructure($decoded)) {
            return false;
        }

        $refId = trim((string) $decoded['data']['ref_id']);
        $incomingSign = trim((string) $decoded['sign']);
        $expectedSign = md5($username.$apiKey.$refId);

        return hash_equals($expectedSign, $incomingSign);
    }

    /**
     * Record an invalid/unauthenticated callback event without mutating any business state.
     *
     * @param  array<string, mixed>  $decoded
     */
    public function recordRejectedEvent(array $decoded, ?string $sourceIp, string $outcome): TopUpCallbackLog
    {
        $data = isset($decoded['data']) && is_array($decoded['data']) ? $decoded['data'] : [];
        $sanitized = $this->sanitizePayload($data);
        $refId = isset($sanitized['ref_id']) && is_string($sanitized['ref_id']) ? $sanitized['ref_id'] : null;
        $trId = isset($sanitized['tr_id']) && is_string($sanitized['tr_id']) ? $sanitized['tr_id'] : null;

        return TopUpCallbackLog::create([
            'provider' => self::PROVIDER,
            'ref_id' => $refId,
            'provider_reference_id' => $trId,
            'payload' => $sanitized,
            'payload_fingerprint' => $this->computeFingerprint($sanitized),
            'signature_valid' => false,
            'source_ip' => $sourceIp !== null ? Str::limit($sourceIp, 45, '') : null,
            'processed' => false,
            'outcome' => $outcome,
            'received_at' => now(),
        ]);
    }

    /**
     * Durably ingest a verified IAK Sandbox callback event as a pending inbox record without mutating fulfillment state.
     *
     * @param  array<string, mixed>  $decoded
     * @return array{
     *     http_status: int,
     *     outcome: string,
     *     log_id: int
     * }
     */
    public function ingest(array $decoded, ?string $sourceIp): array
    {
        $this->config->validatedCallbackConfig();

        $sanitized = $this->sanitizePayload($decoded['data']);
        $refId = (string) $sanitized['ref_id'];
        $trId = (string) $sanitized['tr_id'];
        $normalizedIp = $sourceIp !== null ? Str::limit($sourceIp, 45, '') : null;

        $normalizedStatus = $this->normalizeStatus($decoded['data']['status'] ?? null);
        $normalizedRc = $this->normalizeRc($decoded['data']['rc'] ?? null);

        if ($normalizedStatus === null) {
            $fingerprint = $this->computeFingerprint($sanitized);
            $log = $this->createInboxLog($refId, $trId, $sanitized, $fingerprint, $normalizedIp, false, 'unsupported_status');

            return [
                'http_status' => 422,
                'outcome' => 'unsupported_status',
                'log_id' => $log->id,
            ];
        }

        if ($normalizedRc === null || $this->isContradictoryStatusAndRc($normalizedStatus, $normalizedRc)) {
            $sanitized['status'] = $normalizedStatus;
            $fingerprint = $this->computeFingerprint($sanitized);
            $log = $this->createInboxLog($refId, $trId, $sanitized, $fingerprint, $normalizedIp, false, 'contradictory_status');

            return [
                'http_status' => 422,
                'outcome' => 'contradictory_status',
                'log_id' => $log->id,
            ];
        }

        $sanitized['status'] = $normalizedStatus;
        $sanitized['rc'] = $normalizedRc;
        $fingerprint = $this->computeFingerprint($sanitized);

        return DB::transaction(function () use ($sanitized, $refId, $trId, $fingerprint, $normalizedIp): array {
            /** @var TopUpTransaction|null $lookupTx */
            $lookupTx = TopUpTransaction::query()
                ->select(['id', 'order_id'])
                ->where('idempotency_key', $refId)
                ->first();

            if (! $lookupTx) {
                $log = TopUpCallbackLog::create([
                    'provider' => self::PROVIDER,
                    'ref_id' => $refId,
                    'provider_reference_id' => $trId,
                    'payload' => $sanitized,
                    'payload_fingerprint' => $fingerprint,
                    'signature_valid' => true,
                    'source_ip' => $normalizedIp,
                    'processed' => false,
                    'outcome' => 'transaction_not_found',
                    'received_at' => now(),
                ]);

                return [
                    'http_status' => 404,
                    'outcome' => 'transaction_not_found',
                    'log_id' => $log->id,
                ];
            }

            // Maintain canonical lock ordering: Order -> Payment -> TopUpTransaction.
            /** @var Order|null $lockedOrder */
            $lockedOrder = Order::whereKey($lookupTx->order_id)->lockForUpdate()->first();
            $payments = Payment::where('order_id', $lookupTx->order_id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
            /** @var TopUpTransaction|null $lockedTx */
            $lockedTx = TopUpTransaction::whereKey($lookupTx->id)->lockForUpdate()->first();

            $duplicateExists = TopUpCallbackLog::query()
                ->where('provider', self::PROVIDER)
                ->where('ref_id', $refId)
                ->where('payload_fingerprint', $fingerprint)
                ->where('signature_valid', true)
                ->where('processed', true)
                ->exists();

            if ($duplicateExists) {
                $log = TopUpCallbackLog::create([
                    'provider' => self::PROVIDER,
                    'ref_id' => $refId,
                    'provider_reference_id' => $trId,
                    'payload' => $sanitized,
                    'payload_fingerprint' => $fingerprint,
                    'signature_valid' => true,
                    'source_ip' => $normalizedIp,
                    'processed' => true,
                    'outcome' => 'duplicate',
                    'received_at' => now(),
                ]);

                return [
                    'http_status' => 200,
                    'outcome' => 'duplicate',
                    'log_id' => $log->id,
                ];
            }

            if (! $lockedOrder || ! $lockedTx) {
                $log = $this->createInboxLog($refId, $trId, $sanitized, $fingerprint, $normalizedIp, false, 'transaction_not_found');

                return ['http_status' => 404, 'outcome' => 'transaction_not_found', 'log_id' => $log->id];
            }

            $identityOutcome = $this->validateTransactionIdentity($lockedTx, $sanitized, $trId);
            if ($identityOutcome !== null) {
                Log::warning('IAK callback failed transaction identity validation', [
                    'order_id' => $lockedOrder->id,
                    'transaction_id' => $lockedTx->id,
                    'ref_id' => $refId,
                    'outcome' => $identityOutcome,
                ]);

                $log = $this->createInboxLog($refId, $trId, $sanitized, $fingerprint, $normalizedIp, false, $identityOutcome);

                return [
                    'http_status' => 422,
                    'outcome' => $identityOutcome,
                    'log_id' => $log->id,
                ];
            }

            $isRefunded = $payments->contains(fn (Payment $payment): bool => $payment->status === PaymentStatus::REFUNDED);

            // Event ingestion only: never mutate Order, Payment, or TopUpTransaction fulfillment status.
            $outcome = match (true) {
                $isRefunded => 'refunded_manual_review',
                $lockedTx->status === 'in_flight' => 'in_flight_queued',
                default => 'queued_for_reconciliation',
            };

            $log = $this->createInboxLog($refId, $trId, $sanitized, $fingerprint, $normalizedIp, true, $outcome);

            return [
                'http_status' => 200,
                'outcome' => $outcome,
                'log_id' => $log->id,
            ];
        });
    }

    /**
     * @param  array<string, mixed>  $sanitized
     */
    private function validateTransactionIdentity(TopUpTransaction $transaction, array $sanitized, string $trId): ?string
    {
        if (strtolower(trim((string) $transaction->provider)) !== self::PROVIDER) {
            return 'provider_mismatch';
        }

        if (filled($transaction->provider_reference_id) && trim((string) $transaction->provider_reference_id) !== $trId) {
            return 'reference_mismatch';
        }

        $snapshot = is_array($transaction->request_payload) ? $transaction->request_payload : null;
        $snapshotProductCode = is_string($snapshot['product_code'] ?? null) ? trim($snapshot['product_code']) : '';
        $snapshotCustomerId = is_string($snapshot['customer_id'] ?? null) ? trim($snapshot['customer_id']) : '';

        if ($snapshotProductCode === '' || $snapshotCustomerId === '') {
            return 'identity_unverified';
        }

        $callbackProductCode = is_string($sanitized['product_code'] ?? null) ? trim($sanitized['product_code']) : '';
        if ($callbackProductCode === '' || $callbackProductCode !== $snapshotProductCode) {
            return 'product_code_mismatch';
        }

        $callbackCustomerId = is_string($sanitized['customer_id'] ?? null) ? trim($sanitized['customer_id']) : '';
        if ($callbackCustomerId === '' || $callbackCustomerId !== $snapshotCustomerId) {
            return 'customer_id_mismatch';
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function sanitizePayload(array $data): array
    {
        $sanitized = [];

        foreach (self::ALLOWED_PAYLOAD_FIELDS as $field) {
            if (! array_key_exists($field, $data)) {
                continue;
            }

            $value = $data[$field];
            if ($value !== null && ! is_scalar($value)) {
                continue;
            }

            if ($field === 'tr_id') {
                $normalizedTrId = $this->normalizeTransactionId($value);
                if ($normalizedTrId !== null) {
                    $sanitized['tr_id'] = $normalizedTrId;
                }

                continue;
            }

            if ($field === 'message' && $value !== null) {
                $sanitized['message'] = Str::limit(trim((string) $value), 200, '');

                continue;
            }

            if ($field === 'rc' && $value !== null) {
                $normalizedRc = $this->normalizeRc($value);
                if ($normalizedRc !== null) {
                    $sanitized['rc'] = $normalizedRc;
                }

                continue;
            }

            if ($field === 'status' && $value !== null) {
                $sanitized['status'] = $this->normalizeStatus($value) ?? Str::limit(trim((string) $value), 32, '');

                continue;
            }

            if (in_array($field, ['ref_id', 'product_code', 'customer_id'], true) && $value !== null) {
                $sanitized[$field] = Str::limit(trim((string) $value), 100, '');

                continue;
            }

            $sanitized[$field] = $value;
        }

        return $sanitized;
    }

    private function normalizeStatus(mixed $value): ?string
    {
        if (is_bool($value) || (! is_int($value) && ! is_string($value))) {
            return null;
        }

        $trimmed = trim((string) $value);

        return in_array($trimmed, ['1', '2'], true) ? $trimmed : null;
    }

    private function normalizeRc(mixed $value): ?string
    {
        if (is_bool($value) || (! is_int($value) && ! is_string($value))) {
            return null;
        }

        $trimmed = trim((string) $value);
        if ($trimmed === '' || strlen($trimmed) > 32) {
            return null;
        }

        return $trimmed;
    }

    private function isContradictoryStatusAndRc(string $status, string $rc): bool
    {
        if ($status === '1' && $rc !== '00') {
            return true;
        }

        if ($status === '2' && $rc === '00') {
            return true;
        }

        return false;
    }

    private function normalizeTransactionId(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $trimmed = trim((string) $value);
        if ($trimmed === '' || preg_match('/^[A-Za-z0-9_-]{1,64}$/', $trimmed) !== 1) {
            return null;
        }

        return $trimmed;
    }

    /**
     * @param  array<string, mixed>  $sanitized
     */
    private function computeFingerprint(array $sanitized): string
    {
        ksort($sanitized);

        return hash('sha256', (string) json_encode($sanitized, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /**
     * @param  array<string, mixed>  $sanitized
     */
    private function createInboxLog(
        string $refId,
        string $trId,
        array $sanitized,
        string $fingerprint,
        ?string $sourceIp,
        bool $processed,
        string $outcome,
    ): TopUpCallbackLog {
        return TopUpCallbackLog::create([
            'provider' => self::PROVIDER,
            'ref_id' => $refId,
            'provider_reference_id' => $trId,
            'payload' => $sanitized,
            'payload_fingerprint' => $fingerprint,
            'signature_valid' => true,
            'source_ip' => $sourceIp,
            'processed' => $processed,
            'outcome' => $outcome,
            'received_at' => now(),
        ]);
    }
}
