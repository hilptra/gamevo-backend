<?php

namespace App\Services\Midtrans;

use App\Exceptions\PaymentGatewayException;
use App\Exceptions\PaymentTransactionNotFoundException;
use Midtrans\Config;
use Midtrans\Snap;
use Midtrans\Transaction;

class MidtransSnapClient
{
    public function __construct(
        private ?MidtransSandboxConfig $sandboxConfig = null,
    ) {}

    public function getSnapToken(array $params): string
    {
        $token = $this->withSdkConfig(
            fn (): string => $this->createRawSnapToken($params),
            enableSnapSecurityFlags: true,
            additionalCurlOptions: [
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_TIMEOUT => 30,
            ],
        );

        $normalizedToken = trim($token);
        if ($normalizedToken === '') {
            throw new PaymentGatewayException('Respons Snap Token dari Midtrans kosong atau tidak valid.');
        }

        return $normalizedToken;
    }

    /**
     * Query Midtrans Transaction Status API (GET /v2/{order_id}/status) outside DB transactions.
     *
     * @return array<string, mixed>
     *
     * @throws PaymentTransactionNotFoundException
     * @throws PaymentGatewayException
     */
    public function getTransactionStatus(string $midtransOrderId): array
    {
        $normalizedOrderId = trim($midtransOrderId);
        if ($normalizedOrderId === '') {
            throw new PaymentGatewayException('Midtrans Order ID tidak boleh kosong.');
        }

        $rawResponse = $this->withSdkConfig(
            function () use ($normalizedOrderId): mixed {
                try {
                    return $this->fetchRawTransactionStatus($normalizedOrderId);
                } catch (PaymentGatewayException $e) {
                    throw $e;
                } catch (\Throwable $e) {
                    if ($this->isNotFoundException($e)) {
                        throw new PaymentTransactionNotFoundException(
                            'Transaksi belum ditemukan di Midtrans.',
                            404,
                            $e
                        );
                    }

                    if ($this->isTimeoutOrNetworkException($e)) {
                        throw new PaymentGatewayException(
                            'Timeout atau gangguan jaringan saat menghubungi Midtrans Status API.',
                            0,
                            $e
                        );
                    }

                    throw new PaymentGatewayException(
                        'Gagal mengambil status transaksi dari gateway pembayaran.',
                        0,
                        $e
                    );
                }
            },
            additionalCurlOptions: [
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_TIMEOUT => 15,
            ],
        );

        return $this->normalizeResponseToArray($rawResponse);
    }

    protected function createRawSnapToken(array $params): string
    {
        return Snap::getSnapToken($params);
    }

    protected function fetchRawTransactionStatus(string $midtransOrderId): mixed
    {
        return Transaction::status($midtransOrderId);
    }

    /**
     * Execute a Midtrans SDK call with isolated static Config state and always restore prior values.
     *
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @param  array<int, mixed>  $additionalCurlOptions
     * @return TReturn
     */
    private function withSdkConfig(
        callable $callback,
        bool $enableSnapSecurityFlags = false,
        array $additionalCurlOptions = [],
    ): mixed {
        $serverKey = $this->sandboxConfig()->validatedSandboxServerKey();

        $previousServerKey = Config::$serverKey;
        $previousIsProduction = Config::$isProduction;
        $previousIsSanitized = Config::$isSanitized;
        $previousIs3ds = Config::$is3ds;
        $previousCurlOptions = Config::$curlOptions;

        try {
            Config::$serverKey = $serverKey;
            Config::$isProduction = false;

            if ($enableSnapSecurityFlags) {
                Config::$isSanitized = true;
                Config::$is3ds = true;
            }

            if ($additionalCurlOptions !== []) {
                $existingHeaders = is_array($previousCurlOptions[CURLOPT_HTTPHEADER] ?? null)
                    ? $previousCurlOptions[CURLOPT_HTTPHEADER]
                    : [];

                // Pass arrays separately to array_replace() so integer CURLOPT_* keys are preserved
                // (array unpacking `...` reindexes integer keys starting after CURLOPT_HTTPHEADER = 10023).
                Config::$curlOptions = array_replace(
                    is_array($previousCurlOptions) ? $previousCurlOptions : [],
                    [
                        // Midtrans ApiRequestor requires a truthy CURLOPT_HTTPHEADER array when curlOptions is non-empty,
                        // otherwise its `else` branch wipes out Content-Type and Authorization headers with [].
                        CURLOPT_HTTPHEADER => $existingHeaders !== []
                            ? $existingHeaders
                            : ['Accept: application/json'],
                    ],
                    $additionalCurlOptions,
                );
            }

            return $callback();
        } finally {
            Config::$serverKey = $previousServerKey;
            Config::$isProduction = $previousIsProduction;
            Config::$isSanitized = $previousIsSanitized;
            Config::$is3ds = $previousIs3ds;
            Config::$curlOptions = $previousCurlOptions;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function normalizeResponseToArray(mixed $response): array
    {
        if (is_array($response)) {
            return $response;
        }

        if (is_object($response)) {
            $encoded = json_encode($response, JSON_THROW_ON_ERROR);
            $decoded = json_decode($encoded, true, 512, JSON_THROW_ON_ERROR);

            if (is_array($decoded)) {
                return $decoded;
            }
        }

        throw new PaymentGatewayException('Format respons Midtrans Status API tidak valid.');
    }

    private function isNotFoundException(\Throwable $e): bool
    {
        if ((int) $e->getCode() === 404) {
            return true;
        }

        $message = $e->getMessage();

        return str_contains($message, 'HTTP status code: 404')
            || str_contains($message, '"status_code":"404"')
            || str_contains($message, '"status_code": "404"');
    }

    private function isTimeoutOrNetworkException(\Throwable $e): bool
    {
        if (in_array((int) $e->getCode(), [6, 7, 28, 35, 52, 56], true)) {
            return true;
        }

        $message = strtolower($e->getMessage());

        foreach (['timed out', 'timeout', 'curl error', 'could not resolve', 'failed to connect', 'network'] as $needle) {
            if (str_contains($message, $needle)) {
                return true;
            }
        }

        return false;
    }

    private function sandboxConfig(): MidtransSandboxConfig
    {
        return $this->sandboxConfig ??= new MidtransSandboxConfig;
    }
}
