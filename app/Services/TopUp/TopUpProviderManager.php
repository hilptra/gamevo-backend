<?php

namespace App\Services\TopUp;

use App\Exceptions\InvalidTopUpProviderException;
use Illuminate\Contracts\Foundation\Application;

class TopUpProviderManager
{
    public const DRIVER_MOCK = 'mock';

    public function __construct(
        private readonly Application $app,
    ) {}

    public function driverName(): string
    {
        $configured = config('services.topup.provider');

        if (! is_string($configured)) {
            throw new InvalidTopUpProviderException(
                'Konfigurasi driver top-up (services.topup.provider) tidak valid.'
            );
        }

        $normalized = strtolower(trim($configured));

        if ($normalized === '') {
            throw new InvalidTopUpProviderException(
                'Konfigurasi driver top-up (services.topup.provider) tidak boleh kosong.'
            );
        }

        return $normalized;
    }

    public function resolve(?string $driver = null): TopUpProviderInterface
    {
        $driverName = $driver !== null
            ? strtolower(trim($driver))
            : $this->driverName();

        if ($driverName === '') {
            throw new InvalidTopUpProviderException(
                'Driver top-up tidak boleh kosong.'
            );
        }

        return match ($driverName) {
            self::DRIVER_MOCK => $this->resolveMockProvider(),
            default => throw new InvalidTopUpProviderException(
                "Driver top-up [{$driverName}] tidak dikenali atau belum tersedia."
            ),
        };
    }

    public function resolveProviderName(TopUpProviderInterface $provider): string
    {
        if ($provider instanceof ProvidesTopUpIdentity) {
            return $provider->providerName();
        }

        return $this->driverName();
    }

    public function isProductionEnvironment(): bool
    {
        return $this->app->environment('production')
            || strtolower(trim((string) config('app.env', ''))) === 'production';
    }

    private function resolveMockProvider(): MockTopUpProvider
    {
        if ($this->isProductionEnvironment()) {
            throw new InvalidTopUpProviderException(
                'MockTopUpProvider dilarang digunakan pada environment production. Konfigurasikan TOPUP_PROVIDER dengan driver produksi yang valid.'
            );
        }

        return $this->app->make(MockTopUpProvider::class);
    }
}
