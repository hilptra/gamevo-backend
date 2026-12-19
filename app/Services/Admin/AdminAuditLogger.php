<?php

namespace App\Services\Admin;

use App\Models\AdminAuditLog;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class AdminAuditLogger
{
    /**
     * Substrings of metadata keys that must never be stored in plain text.
     *
     * @var array<int, string>
     */
    private const SENSITIVE_KEY_NEEDLES = [
        'password',
        'token',
        'secret',
        'signature',
        'server_key',
        'client_key',
        'authorization',
        'cookie',
        'credential',
        'api_key',
    ];

    /**
     * Record an administrative action with sanitized metadata.
     *
     * @param  array<string, mixed>  $metadata
     */
    public function log(
        User $admin,
        string $action,
        ?string $targetType = null,
        ?int $targetId = null,
        ?string $description = null,
        array $metadata = [],
        ?Request $request = null,
    ): AdminAuditLog {
        $sanitizedMetadata = $this->sanitizeArray($metadata);
        $userAgent = $request?->userAgent();

        return AdminAuditLog::create([
            'admin_user_id' => $admin->id,
            'action' => Str::limit(trim($action), 100, ''),
            'target_type' => $targetType !== null ? Str::limit(trim($targetType), 100, '') : null,
            'target_id' => $targetId,
            'description' => $description !== null ? Str::limit(trim($description), 255, '') : null,
            'metadata' => $sanitizedMetadata !== [] ? $sanitizedMetadata : null,
            'ip_address' => $request?->ip(),
            'user_agent' => $userAgent !== null ? Str::limit($userAgent, 512, '') : null,
            'created_at' => now(),
        ]);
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

            if (is_object($value)) {
                $sanitized[$key] = method_exists($value, '__toString')
                    ? (string) $value
                    : $value::class;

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
