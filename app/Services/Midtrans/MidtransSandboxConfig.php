<?php

namespace App\Services\Midtrans;

use App\Exceptions\PaymentGatewayException;

class MidtransSandboxConfig
{
    public function isProductionFlagEnabled(): bool
    {
        $raw = config('services.midtrans.is_production', false);

        if (is_bool($raw)) {
            return $raw;
        }

        return filter_var($raw, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Validate that Midtrans is strictly configured for Sandbox mode and return the Server Key.
     * Supports both legacy Sandbox keys (SB-Mid-server-...) and newer Sandbox dashboard keys.
     *
     * @throws PaymentGatewayException
     */
    public function validatedSandboxServerKey(): string
    {
        if ($this->isProductionFlagEnabled()) {
            throw new PaymentGatewayException(
                'Konfigurasi Midtrans Production tidak diizinkan. Aplikasi ini hanya mendukung mode Midtrans Sandbox.'
            );
        }

        $serverKey = trim((string) config('services.midtrans.server_key', ''));
        if ($serverKey === '') {
            throw new PaymentGatewayException('Konfigurasi Midtrans Server Key belum tersedia.');
        }

        if ($this->isClientKeyFormat($serverKey) || preg_match('/\s/', $serverKey) === 1) {
            throw new PaymentGatewayException(
                'Konfigurasi Midtrans Server Key tidak valid. Jangan gunakan Client Key atau nilai yang tidak sesuai.'
            );
        }

        return $serverKey;
    }

    /**
     * Resolve the webhook signature secret in Sandbox mode.
     * Uses opaque MIDTRANS_SIGNATURE_KEY when configured, or falls back to validated Sandbox Server Key.
     *
     * @throws PaymentGatewayException
     */
    public function validatedSandboxSignatureSecret(): string
    {
        if ($this->isProductionFlagEnabled()) {
            throw new PaymentGatewayException(
                'Konfigurasi Midtrans Production tidak diizinkan. Aplikasi ini hanya mendukung mode Midtrans Sandbox.'
            );
        }

        $signatureKey = trim((string) config('services.midtrans.signature_key', ''));
        if ($signatureKey !== '') {
            if ($this->isClientKeyFormat($signatureKey) || preg_match('/\s/', $signatureKey) === 1) {
                throw new PaymentGatewayException(
                    'Konfigurasi Midtrans Signature Secret Key tidak valid.'
                );
            }

            return $signatureKey;
        }

        return $this->validatedSandboxServerKey();
    }

    private function isClientKeyFormat(string $key): bool
    {
        return str_starts_with($key, 'Mid-client-')
            || str_starts_with($key, 'SB-Mid-client-');
    }
}
