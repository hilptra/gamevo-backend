<?php

namespace App\Services\TopUp;

final class TopUpStatusInquiryResult
{
    public const STATUS_SUCCESS = 'success';

    public const STATUS_FAILED = 'failed';

    public const STATUS_PENDING = 'pending';

    public const STATUS_UNKNOWN = 'unknown';

    /**
     * @var array<int, string>
     */
    private const VALID_STATUSES = [
        self::STATUS_SUCCESS,
        self::STATUS_FAILED,
        self::STATUS_PENDING,
        self::STATUS_UNKNOWN,
    ];

    public readonly string $status;

    /**
     * @param  array<string, mixed>|null  $responsePayload
     */
    public function __construct(
        string $status,
        public readonly ?string $providerReferenceId = null,
        public readonly bool $definitive = false,
        public readonly ?array $responsePayload = null,
        public readonly ?string $reason = null,
    ) {
        $normalized = strtolower(trim($status));

        $this->status = in_array($normalized, self::VALID_STATUSES, true)
            ? $normalized
            : self::STATUS_UNKNOWN;
    }

    /**
     * Build a validated inquiry result from a raw array, never treating empty/invalid responses as success.
     *
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        if ($data === []) {
            return new self(
                status: self::STATUS_UNKNOWN,
                definitive: false,
                reason: 'Respons status inquiry kosong.',
            );
        }

        $rawStatus = isset($data['status']) && is_string($data['status'])
            ? $data['status']
            : self::STATUS_UNKNOWN;

        $reference = isset($data['provider_reference_id']) && is_string($data['provider_reference_id'])
            && trim($data['provider_reference_id']) !== ''
            ? trim($data['provider_reference_id'])
            : null;

        $payload = isset($data['response_payload']) && is_array($data['response_payload'])
            ? $data['response_payload']
            : null;

        $reason = isset($data['reason']) && is_string($data['reason']) && trim($data['reason']) !== ''
            ? trim($data['reason'])
            : null;

        return new self(
            status: $rawStatus,
            providerReferenceId: $reference,
            definitive: (bool) ($data['definitive'] ?? false),
            responsePayload: $payload,
            reason: $reason,
        );
    }

    public function isSuccess(): bool
    {
        return $this->status === self::STATUS_SUCCESS;
    }

    public function isDefinitiveFailure(): bool
    {
        return $this->status === self::STATUS_FAILED && $this->definitive;
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    public function isUnknown(): bool
    {
        return $this->status === self::STATUS_UNKNOWN
            || ($this->status === self::STATUS_FAILED && ! $this->definitive);
    }
}
