<?php

namespace App\Services\TopUp\Iak;

use App\Exceptions\TopUp\TopUpPreSubmissionException;

class IakSandboxConfig
{
    public const SANDBOX_HOST = 'prepaid.iak.dev';

    public const DEFAULT_SANDBOX_BASE_URL = 'https://prepaid.iak.dev';

    /**
     * Validate and return Sandbox-only IAK configuration without exposing credentials in errors.
     *
     * @return array{
     *     base_url: string,
     *     username: string,
     *     api_key: string,
     *     connect_timeout: int,
     *     timeout: int
     * }
     */
    public function validatedConfig(): array
    {
        if (! $this->toBool(config('services.iak.enabled', false))) {
            throw new TopUpPreSubmissionException(
                'Adapter IAK Sandbox belum diaktifkan pada konfigurasi.'
            );
        }

        if (
            $this->toBool(config('services.iak.is_production', false))
            || app()->environment('production')
            || strtolower(trim((string) config('app.env', ''))) === 'production'
        ) {
            throw new TopUpPreSubmissionException(
                'Mode IAK Production tidak diizinkan. Adapter ini hanya mendukung IAK Sandbox.'
            );
        }

        $rawBaseUrl = trim((string) config('services.iak.base_url', self::DEFAULT_SANDBOX_BASE_URL));
        $parsed = parse_url($rawBaseUrl);
        $path = is_array($parsed) ? ($parsed['path'] ?? '') : '';

        if (
            $rawBaseUrl === ''
            || ! is_array($parsed)
            || ($parsed['scheme'] ?? '') !== 'https'
            || isset($parsed['user'])
            || isset($parsed['pass'])
            || isset($parsed['port'])
            || isset($parsed['query'])
            || isset($parsed['fragment'])
            || ($path !== '' && $path !== '/')
            || strtolower((string) ($parsed['host'] ?? '')) !== self::SANDBOX_HOST
        ) {
            throw new TopUpPreSubmissionException(
                'Base URL IAK tidak valid. Hanya HTTPS host Sandbox prepaid.iak.dev tanpa port/path/query yang diizinkan.'
            );
        }

        $username = trim((string) config('services.iak.username', ''));
        $apiKey = trim((string) config('services.iak.api_key', ''));

        if ($username === '' || $apiKey === '') {
            throw new TopUpPreSubmissionException(
                'Kredensial IAK Sandbox belum dikonfigurasi dengan lengkap.'
            );
        }

        $connectTimeout = max(1, min((int) config('services.iak.connect_timeout', 10), 30));
        $timeout = max(1, min((int) config('services.iak.timeout', 30), 50));

        return [
            'base_url' => 'https://'.self::SANDBOX_HOST,
            'username' => $username,
            'api_key' => $apiKey,
            'connect_timeout' => $connectTimeout,
            'timeout' => $timeout,
        ];
    }

    /**
     * Validate and return Sandbox-only callback configuration (disabled by default, strict IP allowlist).
     *
     * @return array{
     *     username: string,
     *     api_key: string,
     *     allowed_ips: array<int, string>
     * }
     */
    public function validatedCallbackConfig(): array
    {
        if (! $this->toBool(config('services.iak.callback.enabled', false))) {
            throw new TopUpPreSubmissionException(
                'Callback IAK Sandbox belum diaktifkan pada konfigurasi.'
            );
        }

        if (
            $this->toBool(config('services.iak.is_production', false))
            || app()->environment('production')
            || strtolower(trim((string) config('app.env', ''))) === 'production'
        ) {
            throw new TopUpPreSubmissionException(
                'Mode callback IAK Production tidak diizinkan. Endpoint ini hanya mendukung IAK Sandbox.'
            );
        }

        $username = trim((string) config('services.iak.username', ''));
        $apiKey = trim((string) config('services.iak.api_key', ''));

        if ($username === '' || $apiKey === '') {
            throw new TopUpPreSubmissionException(
                'Kredensial callback IAK Sandbox belum dikonfigurasi.'
            );
        }

        $rawAllowedIps = config('services.iak.callback.allowed_ips', []);
        if (! is_array($rawAllowedIps) || $rawAllowedIps === []) {
            throw new TopUpPreSubmissionException(
                'Allowlist IP callback IAK Sandbox wajib dikonfigurasi.'
            );
        }

        $allowedIps = [];
        foreach ($rawAllowedIps as $ip) {
            if (! is_string($ip)) {
                throw new TopUpPreSubmissionException(
                    'Konfigurasi allowlist IP callback IAK Sandbox tidak valid.'
                );
            }

            $trimmed = trim($ip);
            if ($trimmed === '' || filter_var($trimmed, FILTER_VALIDATE_IP) === false) {
                throw new TopUpPreSubmissionException(
                    'Konfigurasi allowlist IP callback IAK Sandbox tidak valid.'
                );
            }

            $allowedIps[] = $trimmed;
        }

        return [
            'username' => $username,
            'api_key' => $apiKey,
            'allowed_ips' => array_values(array_unique($allowedIps)),
        ];
    }

    private function toBool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }
}
