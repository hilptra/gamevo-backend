<?php

namespace App\Services\TopUp;

use App\Exceptions\InvalidTopUpProviderException;
use App\Models\Order;
use Illuminate\Support\Facades\Log;

class MockTopUpProvider implements ProvidesTopUpIdentity, SupportsTopUpStatusInquiry, TopUpProviderInterface
{
    public const MODE_ALWAYS_SUCCESS = 'always_success';

    public const MODE_ALWAYS_PENDING = 'always_pending';

    public const MODE_ALWAYS_FAILED = 'always_failed';

    public const MODE_RANDOM = 'random';

    /**
     * @var array<int, string>
     */
    private const SUPPORTED_MODES = [
        self::MODE_ALWAYS_SUCCESS,
        self::MODE_ALWAYS_PENDING,
        self::MODE_ALWAYS_FAILED,
        self::MODE_RANDOM,
    ];

    public function __construct(
        private readonly ?string $mode = null,
    ) {}

    public function providerName(): string
    {
        return TopUpProviderManager::DRIVER_MOCK;
    }

    public function process(Order $order, ?string $idempotencyKey = null): array
    {
        $this->ensureNotProduction();

        // Simulasi delay seolah-olah manggil API provider asli
        sleep(1);

        $mode = $this->resolveMode();
        $result = $this->resolveOutcome($mode);
        $resolvedIdempotencyKey = $idempotencyKey !== null && trim($idempotencyKey) !== ''
            ? trim($idempotencyKey)
            : "TOPUP-{$order->order_number}";

        return [
            'status' => $result,
            'provider_reference_id' => 'MOCK-'.strtoupper(uniqid()),
            'response_payload' => [
                'provider' => $this->providerName(),
                'mode' => $mode,
                'is_simulated' => true,
                'environment' => 'demo',
                'idempotency_key' => $resolvedIdempotencyKey,
                'processed_at' => now()->toIso8601String(),
                'message' => match ($result) {
                    'success' => 'Simulasi top-up berhasil. Tidak ada pengiriman produk melalui provider eksternal.',
                    'pending' => 'Simulasi top-up masih tertunda (pending). Tidak ada pengiriman produk melalui provider eksternal.',
                    'failed' => 'Simulasi top-up gagal sesuai mode demo. Tidak ada pengiriman produk melalui provider eksternal.',
                },
            ],
        ];
    }

    public function inquireStatus(
        string $idempotencyKey,
        ?string $providerReferenceId = null,
        ?Order $order = null,
    ): TopUpStatusInquiryResult {
        $this->ensureNotProduction();

        $mode = $this->resolveMode();
        $resolvedKey = trim($idempotencyKey) !== ''
            ? trim($idempotencyKey)
            : ($order ? "TOPUP-{$order->order_number}" : '');

        $status = match ($mode) {
            self::MODE_ALWAYS_SUCCESS => TopUpStatusInquiryResult::STATUS_SUCCESS,
            self::MODE_ALWAYS_FAILED => TopUpStatusInquiryResult::STATUS_FAILED,
            self::MODE_ALWAYS_PENDING => TopUpStatusInquiryResult::STATUS_PENDING,
            default => TopUpStatusInquiryResult::STATUS_UNKNOWN,
        };

        $definitive = in_array($status, [
            TopUpStatusInquiryResult::STATUS_SUCCESS,
            TopUpStatusInquiryResult::STATUS_FAILED,
        ], true);

        return new TopUpStatusInquiryResult(
            status: $status,
            providerReferenceId: $providerReferenceId,
            definitive: $definitive,
            responsePayload: [
                'provider' => $this->providerName(),
                'mode' => $mode,
                'is_simulated' => true,
                'environment' => 'demo',
                'inquiry' => true,
                'idempotency_key' => $resolvedKey,
                'checked_at' => now()->toIso8601String(),
            ],
            reason: match ($status) {
                TopUpStatusInquiryResult::STATUS_SUCCESS => 'Simulasi inquiry: transaksi demo selesai tanpa pengiriman eksternal.',
                TopUpStatusInquiryResult::STATUS_FAILED => 'Simulasi inquiry: transaksi demo gagal definitif tanpa pengiriman eksternal.',
                TopUpStatusInquiryResult::STATUS_PENDING => 'Simulasi inquiry: transaksi demo masih tertunda.',
                default => 'Simulasi inquiry: status transaksi demo tidak diketahui.',
            },
        );
    }

    public function resolveMode(): string
    {
        $configuredMode = $this->mode ?? config('services.topup.mock_mode');

        if ($configuredMode === null) {
            return self::MODE_ALWAYS_SUCCESS;
        }

        if (! is_string($configuredMode)) {
            Log::warning('Invalid TOPUP_MOCK_MODE type configured; falling back to always_success.', [
                'configured_type' => get_debug_type($configuredMode),
            ]);

            return self::MODE_ALWAYS_SUCCESS;
        }

        $normalizedMode = strtolower(trim($configuredMode));

        if ($normalizedMode === '') {
            return self::MODE_ALWAYS_SUCCESS;
        }

        if (! in_array($normalizedMode, self::SUPPORTED_MODES, true)) {
            Log::warning('Unknown TOPUP_MOCK_MODE configured; falling back to always_success.', [
                'configured_mode' => $configuredMode,
            ]);

            return self::MODE_ALWAYS_SUCCESS;
        }

        return $normalizedMode;
    }

    private function ensureNotProduction(): void
    {
        if (
            app()->environment('production')
            || strtolower(trim((string) config('app.env', ''))) === 'production'
        ) {
            throw new InvalidTopUpProviderException(
                'MockTopUpProvider tidak dapat dijalankan pada environment production.'
            );
        }
    }

    private function resolveOutcome(string $mode): string
    {
        return match ($mode) {
            self::MODE_ALWAYS_SUCCESS => 'success',
            self::MODE_ALWAYS_PENDING => 'pending',
            self::MODE_ALWAYS_FAILED => 'failed',
            self::MODE_RANDOM => $this->resolveRandomOutcome(),
        };
    }

    private function resolveRandomOutcome(): string
    {
        $outcomes = ['success', 'success', 'success', 'pending', 'failed'];

        return $outcomes[array_rand($outcomes)];
    }
}
