<?php

namespace App\Http\Resources\Admin;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AdminAuditLogResource extends JsonResource
{
    /**
     * Top-level metadata keys permitted in API responses.
     *
     * @var list<string>
     */
    private const ALLOWED_METADATA_KEYS = [
        'changed_fields',
        'before',
        'after',
        'taxonomy',
    ];

    /**
     * Key substrings that must always be redacted if found inside allowed metadata.
     *
     * @var list<string>
     */
    private const SENSITIVE_KEY_NEEDLES = [
        'password',
        'token',
        'secret',
        'signature',
        'server_key',
        'client_key',
        'api_key',
        'access_key',
        'private_key',
        'passphrase',
        'idempotency',
        'snap_token',
        'payload',
        'raw_',
        'credential',
        'authorization',
        'cookie',
        'session',
        'header',
    ];

    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'action' => $this->action,
            'description' => $this->description,
            'target_type' => $this->target_type,
            'target_id' => $this->target_id,
            'admin_user' => $this->whenLoaded('adminUser', function (): ?array {
                if ($this->adminUser === null) {
                    return null;
                }

                return [
                    'id' => $this->adminUser->id,
                    'name' => $this->adminUser->name,
                    'email' => $this->adminUser->email,
                ];
            }),
            'ip_address' => $this->ip_address,
            'metadata' => $this->sanitizeMetadata($this->metadata),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function sanitizeMetadata(mixed $metadata): ?array
    {
        if (! is_array($metadata) || $metadata === []) {
            return null;
        }

        $filtered = [];

        foreach (self::ALLOWED_METADATA_KEYS as $allowedKey) {
            if (! array_key_exists($allowedKey, $metadata)) {
                continue;
            }

            $value = $metadata[$allowedKey];
            $filtered[$allowedKey] = is_array($value)
                ? $this->sanitizeArray($value)
                : $value;
        }

        return $filtered !== [] ? $filtered : null;
    }

    /**
     * @param  array<mixed, mixed>  $data
     * @return array<mixed, mixed>
     */
    private function sanitizeArray(array $data): array
    {
        $sanitized = [];

        foreach ($data as $key => $value) {
            if (is_string($key) && $this->isSensitiveKey($key)) {
                $sanitized[$key] = '[REDACTED]';

                continue;
            }

            if (is_array($value)) {
                $sanitized[$key] = $this->sanitizeArray($value);

                continue;
            }

            $sanitized[$key] = $value;
        }

        return $sanitized;
    }

    private function isSensitiveKey(string $key): bool
    {
        $normalized = strtolower(trim($key));

        foreach (self::SENSITIVE_KEY_NEEDLES as $needle) {
            if (str_contains($normalized, $needle)) {
                return true;
            }
        }

        return false;
    }
}
