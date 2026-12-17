<?php

namespace App\Services\TopUp\Iak;

use App\Exceptions\TopUp\IakPriceListException;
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

    /**
     * @var array<int, string>
     */
    private const ALLOWED_PRICE_LIST_STATUSES = [
        'all',
        'active',
        'non active',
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

    /**
     * Fetch and validate the read-only IAK Sandbox prepaid price list.
     */
    public function fetchPriceList(?string $status = null): IakPriceListResult
    {
        if ($status !== null) {
            $normalizedStatus = strtolower(trim($status));
            if (! in_array($normalizedStatus, self::ALLOWED_PRICE_LIST_STATUSES, true)) {
                throw new IakPriceListException(
                    'Parameter status Price List IAK tidak valid. Hanya all, active, atau non active yang diizinkan.',
                    IakPriceListException::CATEGORY_CONFIGURATION_ERROR
                );
            }
            $status = $normalizedStatus;
        }

        $validated = $this->config->validatedConfig();
        $sign = $this->generatePriceListSignature($validated['username'], $validated['api_key']);

        $payload = [
            'username' => $validated['username'],
            'sign' => $sign,
        ];

        if ($status !== null) {
            $payload['status'] = $status;
        }

        try {
            $response = Http::acceptJson()
                ->asJson()
                ->withoutRedirecting()
                ->connectTimeout($validated['connect_timeout'])
                ->timeout($validated['timeout'])
                ->post($validated['base_url'].'/api/pricelist', $payload);
        } catch (ConnectionException $e) {
            throw new IakPriceListException(
                'Koneksi atau timeout saat mengambil Price List IAK Sandbox.',
                IakPriceListException::CATEGORY_TRANSPORT_FAILURE,
                null,
                null,
                0,
                $e
            );
        }

        if ($response->redirect()) {
            throw new IakPriceListException(
                'IAK Sandbox Price List mengembalikan HTTP redirect yang tidak diizinkan.',
                IakPriceListException::CATEGORY_TRANSPORT_FAILURE,
                null,
                ['http_status' => $response->status()]
            );
        }

        if ($response->serverError()) {
            throw new IakPriceListException(
                'IAK Sandbox Price List mengembalikan HTTP server error.',
                IakPriceListException::CATEGORY_TRANSPORT_FAILURE,
                null,
                ['http_status' => $response->status()]
            );
        }

        if ($response->clientError()) {
            throw new IakPriceListException(
                'Permintaan Price List ditolak oleh IAK Sandbox.',
                IakPriceListException::CATEGORY_API_REJECTION,
                null,
                ['http_status' => $response->status()]
            );
        }

        $body = trim($response->body());
        if ($body === '') {
            throw new IakPriceListException(
                'Respons Price List IAK Sandbox kosong.',
                IakPriceListException::CATEGORY_INVALID_RESPONSE
            );
        }

        $decoded = json_decode($body, true);
        if (json_last_error() !== JSON_ERROR_NONE || ! is_array($decoded)) {
            throw new IakPriceListException(
                'Respons JSON Price List IAK Sandbox tidak valid.',
                IakPriceListException::CATEGORY_INVALID_RESPONSE
            );
        }

        $rc = isset($decoded['rc']) && is_scalar($decoded['rc']) ? trim((string) $decoded['rc']) : '';
        if ($rc !== '00') {
            throw new IakPriceListException(
                'IAK Sandbox Price List mengembalikan status gagal.',
                IakPriceListException::CATEGORY_API_REJECTION,
                $rc !== '' ? $rc : null
            );
        }

        if (! isset($decoded['data']) || ! is_array($decoded['data']) || ! array_key_exists('pricelist', $decoded['data']) || ! is_array($decoded['data']['pricelist'])) {
            throw new IakPriceListException(
                'Struktur data.pricelist tidak ditemukan pada respons IAK Sandbox.',
                IakPriceListException::CATEGORY_INVALID_RESPONSE
            );
        }

        return $this->normalizePriceList($decoded['data']['pricelist']);
    }

    public function generatePriceListSignature(string $username, string $apiKey): string
    {
        return md5($username.$apiKey.'pl');
    }

    /**
     * @param  array<int|string, mixed>  $rawItems
     */
    private function normalizePriceList(array $rawItems): IakPriceListResult
    {
        $items = [];
        $invalidItems = [];
        $seenCodes = [];
        $receivedCount = count($rawItems);
        $duplicateCount = 0;
        $activeCount = 0;
        $nonActiveCount = 0;

        foreach (array_values($rawItems) as $index => $rawItem) {
            if (! is_array($rawItem)) {
                $invalidItems[] = [
                    'index' => $index,
                    'product_code' => null,
                    'reason' => 'Item pricelist bukan objek/array yang valid.',
                ];

                continue;
            }

            $rawCode = $rawItem['product_code'] ?? null;
            $productCode = is_string($rawCode) || is_int($rawCode) ? trim((string) $rawCode) : '';
            if ($productCode === '' || strlen($productCode) > 100) {
                $invalidItems[] = [
                    'index' => $index,
                    'product_code' => $productCode !== '' ? Str::limit($productCode, 100, '') : null,
                    'reason' => 'product_code kosong atau melebihi batas panjang.',
                ];

                continue;
            }

            if (isset($seenCodes[$productCode])) {
                $duplicateCount++;
                $invalidItems[] = [
                    'index' => $index,
                    'product_code' => $productCode,
                    'reason' => 'Duplikasi product_code pada respons pricelist.',
                ];

                continue;
            }

            $description = isset($rawItem['product_description']) && is_string($rawItem['product_description'])
                ? trim($rawItem['product_description'])
                : '';
            if ($description === '') {
                $invalidItems[] = [
                    'index' => $index,
                    'product_code' => $productCode,
                    'reason' => 'product_description wajib tersedia.',
                ];

                continue;
            }

            $normalizedPrice = $this->normalizePositiveDecimal($rawItem['product_price'] ?? null);
            if ($normalizedPrice === null) {
                $invalidItems[] = [
                    'index' => $index,
                    'product_code' => $productCode,
                    'reason' => 'product_price tidak valid atau bernilai <= 0.',
                ];

                continue;
            }

            $itemStatus = isset($rawItem['status']) && is_string($rawItem['status'])
                ? strtolower(trim($rawItem['status']))
                : '';
            if (! in_array($itemStatus, ['active', 'non active'], true)) {
                $invalidItems[] = [
                    'index' => $index,
                    'product_code' => $productCode,
                    'reason' => 'status item tidak valid (harus active atau non active).',
                ];

                continue;
            }

            $seenCodes[$productCode] = true;

            if ($itemStatus === 'active') {
                $activeCount++;
            } else {
                $nonActiveCount++;
            }

            $items[] = new IakPriceListItem(
                productCode: $productCode,
                productDescription: Str::limit($description, 255, ''),
                productNominal: isset($rawItem['product_nominal']) && is_scalar($rawItem['product_nominal'])
                    ? Str::limit(trim((string) $rawItem['product_nominal']), 255, '')
                    : '',
                productDetails: isset($rawItem['product_details']) && is_scalar($rawItem['product_details'])
                    ? Str::limit(trim((string) $rawItem['product_details']), 255, '')
                    : '',
                productPrice: $normalizedPrice,
                productType: isset($rawItem['product_type']) && is_scalar($rawItem['product_type'])
                    ? Str::limit(strtolower(trim((string) $rawItem['product_type'])), 64, '')
                    : '',
                productCategory: isset($rawItem['product_category']) && is_scalar($rawItem['product_category']) && trim((string) $rawItem['product_category']) !== ''
                    ? Str::limit(trim((string) $rawItem['product_category']), 100, '')
                    : null,
                activePeriod: isset($rawItem['active_period']) && is_scalar($rawItem['active_period']) && trim((string) $rawItem['active_period']) !== ''
                    ? Str::limit(trim((string) $rawItem['active_period']), 32, '')
                    : null,
                status: $itemStatus,
                iconUrl: $this->normalizeIconUrl($rawItem['icon_url'] ?? null),
            );
        }

        return new IakPriceListResult(
            items: $items,
            receivedCount: $receivedCount,
            validCount: count($items),
            invalidCount: count($invalidItems),
            duplicateCount: $duplicateCount,
            activeCount: $activeCount,
            nonActiveCount: $nonActiveCount,
            invalidItems: $invalidItems,
        );
    }

    private function normalizePositiveDecimal(mixed $value): ?string
    {
        if (is_bool($value) || (! is_int($value) && ! is_float($value) && ! is_string($value))) {
            return null;
        }

        $raw = trim((string) $value);
        if ($raw === '' || preg_match('/^\d+(?:\.\d{1,4})?$/', $raw) !== 1) {
            return null;
        }

        if ((float) $raw <= 0) {
            return null;
        }

        if (! str_contains($raw, '.')) {
            return $raw.'.00';
        }

        [$intPart, $decPart] = explode('.', $raw, 2);
        $decPadded = substr(str_pad($decPart, 2, '0'), 0, 2);

        return $intPart.'.'.$decPadded;
    }

    private function normalizeIconUrl(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);
        if ($trimmed === '' || filter_var($trimmed, FILTER_VALIDATE_URL) === false) {
            return null;
        }

        $scheme = strtolower((string) parse_url($trimmed, PHP_URL_SCHEME));

        return in_array($scheme, ['http', 'https'], true) ? Str::limit($trimmed, 512, '') : null;
    }
}
