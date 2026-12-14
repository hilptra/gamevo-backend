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

        if (str_starts_with($serverKey, 'Mid-server-')) {
            throw new PaymentGatewayException(
                'Server Key Midtrans Production tidak diizinkan. Gunakan Server Key Midtrans Sandbox.'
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
            return $signatureKey;
        }

        return $this->validatedSandboxServerKey();
    }
}
