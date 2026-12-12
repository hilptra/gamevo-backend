<?php

namespace App\Services\Midtrans;

use App\Exceptions\PaymentGatewayException;
use App\Exceptions\PaymentTransactionNotFoundException;
use Midtrans\Config;
use Midtrans\Snap;
use Midtrans\Transaction;

class MidtransSnapClient
{
    public function getSnapToken(array $params): string
    {
        $this->applySdkConfig();

        return Snap::getSnapToken($params);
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

        $serverKey = (string) config('services.midtrans.server_key');
        if (trim($serverKey) === '') {
            throw new PaymentGatewayException('Konfigurasi Midtrans Server Key belum tersedia.');
        }

        $previousServerKey = Config::$serverKey;
        $previousIsProduction = Config::$isProduction;
        $previousCurlOptions = Config::$curlOptions;

        try {
            Config::$serverKey = $serverKey;
            Config::$isProduction = (bool) config('services.midtrans.is_production', false);
            Config::$curlOptions = array_replace(
                is_array($previousCurlOptions) ? $previousCurlOptions : [],
                [
                    // Midtrans ApiRequestor accesses $curlOptions[CURLOPT_HTTPHEADER] without isset() when curlOptions is non-empty.
                    CURLOPT_HTTPHEADER => is_array($previousCurlOptions[CURLOPT_HTTPHEADER] ?? null)
                        ? $previousCurlOptions[CURLOPT_HTTPHEADER]
                        : [],
                    CURLOPT_CONNECTTIMEOUT => 10,
                    CURLOPT_TIMEOUT => 15,
                ]
            );

            $rawResponse = $this->fetchRawTransactionStatus($normalizedOrderId);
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
        } finally {
            Config::$serverKey = $previousServerKey;
            Config::$isProduction = $previousIsProduction;
            Config::$curlOptions = $previousCurlOptions;
        }

        return $this->normalizeResponseToArray($rawResponse);
    }

    protected function fetchRawTransactionStatus(string $midtransOrderId): mixed
    {
        return Transaction::status($midtransOrderId);
    }

    private function applySdkConfig(): void
    {
        Config::$serverKey = (string) config('services.midtrans.server_key');
        Config::$isProduction = (bool) config('services.midtrans.is_production', false);
        Config::$isSanitized = true;
        Config::$is3ds = true;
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
}
