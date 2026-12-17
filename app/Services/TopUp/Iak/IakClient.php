<?php

namespace App\Services\TopUp\Iak;

use App\Exceptions\TopUp\TopUpUncertainOutcomeException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class IakClient
{
    /**
     * Allowlist of non-sensitive diagnostic fields permitted in sanitized payloads.
     *
     * @var array<int, string>
     */
    private const ALLOWED_RESPONSE_FIELDS = [
        'rc',
        'status',
        'message',
        'tr_id',
        'ref_id',
        'product_code',
        'price',
    ];

    public function __construct(
        private readonly IakSandboxConfig $config,
    ) {}

    /**
     * Submit a prepaid top-up request (or repeat-ref_id status check) to IAK Sandbox.
     *
     * @return array{
     *     raw_data: array<string, mixed>,
     *     sanitized_payload: array<string, mixed>,
     *     http_status: int
     * }
     */
    public function submitTopUp(string $refId, string $customerId, string $productCode): array
    {
        $validated = $this->config->validatedConfig();
        $sign = $this->generateSignature($validated['username'], $validated['api_key'], $refId);

        try {
            $response = Http::acceptJson()
                ->asJson()
                ->withoutRedirecting()
                ->connectTimeout($validated['connect_timeout'])
                ->timeout($validated['timeout'])
                ->post($validated['base_url'].'/api/top-up', [
                    'username' => $validated['username'],
                    'ref_id' => $refId,
                    'customer_id' => $customerId,
                    'product_code' => $productCode,
                    'sign' => $sign,
                ]);
        } catch (ConnectionException $e) {
            throw new TopUpUncertainOutcomeException(
                'Koneksi atau timeout saat menghubungi IAK Sandbox.',
                null,
                ['ref_id' => $refId],
                0,
                $e
            );
        }

        if ($response->redirect()) {
            throw new TopUpUncertainOutcomeException(
                'IAK Sandbox mengembalikan HTTP redirect yang tidak diizinkan.',
                null,
                ['ref_id' => $refId, 'http_status' => $response->status()]
            );
        }

        if ($response->serverError()) {
            throw new TopUpUncertainOutcomeException(
                'IAK Sandbox mengembalikan HTTP server error.',
                null,
                ['ref_id' => $refId, 'http_status' => $response->status()]
            );
        }

        $body = trim($response->body());
        if ($body === '') {
            throw new TopUpUncertainOutcomeException(
                'Respons IAK Sandbox kosong.',
                null,
                ['ref_id' => $refId, 'http_status' => $response->status()]
            );
        }

        $decoded = json_decode($body, true);
        if (! is_array($decoded) || $decoded === []) {
            throw new TopUpUncertainOutcomeException(
                'Respons JSON IAK Sandbox tidak valid.',
                null,
                ['ref_id' => $refId, 'http_status' => $response->status()]
            );
        }

        $rawData = isset($decoded['data']) && is_array($decoded['data'])
            ? $decoded['data']
            : $decoded;

        return [
            'raw_data' => $rawData,
            'sanitized_payload' => $this->sanitizeResponsePayload($rawData),
            'http_status' => $response->status(),
        ];
    }

    public function generateSignature(string $username, string $apiKey, string $refId): string
    {
        return md5($username.$apiKey.$refId);
    }

    public function verifySignature(string $refId, string $incomingSign): bool
    {
        $validated = $this->config->validatedConfig();
        $expected = $this->generateSignature($validated['username'], $validated['api_key'], $refId);

        return hash_equals($expected, $incomingSign);
    }

    /**
     * Keep only safe diagnostic fields, never retaining sn, sign, api_key, username, or credentials.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function sanitizeResponsePayload(array $data): array
    {
        $sanitized = [];

        foreach (self::ALLOWED_RESPONSE_FIELDS as $field) {
            if (array_key_exists($field, $data) && (is_scalar($data[$field]) || $data[$field] === null)) {
                if ($field === 'message' && is_string($data[$field])) {
                    $sanitized[$field] = Str::limit(trim($data[$field]), 200, '');
                } else {
                    $sanitized[$field] = $data[$field];
                }
            }
        }

        return $sanitized;
    }
}
