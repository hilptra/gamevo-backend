<?php

namespace App\Services\TopUp\Iak;

use App\Exceptions\TopUp\TopUpPreSubmissionException;
use App\Exceptions\TopUp\TopUpProviderRejectedException;
use App\Exceptions\TopUp\TopUpUncertainOutcomeException;
use App\Models\Order;
use App\Models\ProductProviderMapping;
use App\Models\TopUpTransaction;
use App\Services\TopUp\ProvidesTopUpIdentity;
use App\Services\TopUp\SupportsTopUpStatusInquiry;
use App\Services\TopUp\TopUpProviderInterface;
use App\Services\TopUp\TopUpStatusInquiryResult;

class IakTopUpProvider implements ProvidesTopUpIdentity, SupportsTopUpStatusInquiry, TopUpProviderInterface
{
    public const DRIVER_NAME = 'iak';

    /**
     * Documented IAK response codes representing definitive rejection without processing.
     *
     * @var array<int, string>
     */
    private const DEFINITIVE_REJECTION_CODES = [
        '102',
        '106',
        '107',
        '141',
        '142',
    ];

    public function __construct(
        private readonly IakSandboxConfig $config,
        private readonly IakClient $client,
    ) {}

    public function providerName(): string
    {
        return self::DRIVER_NAME;
    }

    public function process(Order $order, ?string $idempotencyKey = null): array
    {
        $this->config->validatedConfig();

        $refId = trim((string) ($idempotencyKey ?? ''));
        if ($refId === '') {
            throw new TopUpPreSubmissionException(
                'Idempotency key (ref_id) wajib tersedia sebelum mengirim permintaan ke IAK.'
            );
        }

        $mapping = $this->resolveActiveMapping($order);
        $customerId = $this->resolveCustomerId($order, $mapping);

        $response = $this->client->submitTopUp(
            refId: $refId,
            customerId: $customerId,
            productCode: $mapping->provider_product_code,
        );

        $data = $response['raw_data'];
        $sanitized = $response['sanitized_payload'];
        $rc = $this->extractResponseCode($data);
        $trId = $this->extractTransactionId($data);
        $responseRefId = $this->extractResponseRefId($data);

        if ($responseRefId !== null && $responseRefId !== $refId) {
            throw new TopUpUncertainOutcomeException(
                'Respons IAK mengembalikan ref_id yang tidak sesuai dengan transaksi awal.',
                $rc !== '' ? $rc : null,
                $sanitized
            );
        }

        if ($rc === '00') {
            if ($trId === null) {
                throw new TopUpUncertainOutcomeException(
                    'Respons IAK rc=00 tidak menyertakan tr_id yang valid.',
                    $rc,
                    $sanitized
                );
            }

            if ($this->isContradictorySuccessStatus($data['status'] ?? null)) {
                throw new TopUpUncertainOutcomeException(
                    'Field status pada respons IAK bertentangan dengan rc=00.',
                    $rc,
                    $sanitized
                );
            }

            return [
                'status' => 'success',
                'provider_reference_id' => $trId,
                'response_payload' => $sanitized,
            ];
        }

        if ($rc === '39') {
            return [
                'status' => 'pending',
                'provider_reference_id' => $trId,
                'response_payload' => $sanitized,
            ];
        }

        if (in_array($rc, self::DEFINITIVE_REJECTION_CODES, true)) {
            throw new TopUpProviderRejectedException(
                'Transaksi ditolak secara definitif oleh IAK Sandbox.',
                $rc,
                $sanitized
            );
        }

        throw new TopUpUncertainOutcomeException(
            'Respons IAK tidak dikenal atau belum pasti (memerlukan rekonsiliasi).',
            $rc !== '' ? $rc : null,
            $sanitized
        );
    }

    public function inquireStatus(
        string $idempotencyKey,
        ?string $providerReferenceId = null,
        ?Order $order = null,
    ): TopUpStatusInquiryResult {
        $this->config->validatedConfig();

        $refId = trim($idempotencyKey);
        if ($refId === '') {
            return new TopUpStatusInquiryResult(
                status: TopUpStatusInquiryResult::STATUS_UNKNOWN,
                providerReferenceId: $providerReferenceId,
                definitive: false,
                reason: 'Idempotency key (ref_id) kosong untuk status inquiry IAK.',
            );
        }

        $transaction = $order?->topUpTransaction
            ?? TopUpTransaction::query()->where('idempotency_key', $refId)->first();

        $snapshot = is_array($transaction?->request_payload) ? $transaction->request_payload : null;
        $snapshotRefId = is_string($snapshot['ref_id'] ?? null)
            ? trim($snapshot['ref_id'])
            : (is_string($snapshot['idempotency_key'] ?? null) ? trim($snapshot['idempotency_key']) : '');
        $snapshotProductCode = is_string($snapshot['product_code'] ?? null) ? trim($snapshot['product_code']) : '';
        $snapshotCustomerId = is_string($snapshot['customer_id'] ?? null) ? trim($snapshot['customer_id']) : '';

        if (
            $snapshot === null
            || $snapshotRefId === ''
            || $snapshotRefId !== $refId
            || $snapshotProductCode === ''
            || $snapshotCustomerId === ''
        ) {
            return new TopUpStatusInquiryResult(
                status: TopUpStatusInquiryResult::STATUS_UNKNOWN,
                providerReferenceId: $providerReferenceId,
                definitive: false,
                reason: 'Snapshot request awal (ref_id, product_code, customer_id) tidak tersedia atau tidak cocok; inquiry fail-closed tanpa HTTP call.',
            );
        }

        $storedRef = filled($transaction?->provider_reference_id)
            ? trim((string) $transaction->provider_reference_id)
            : null;
        $passedRef = filled($providerReferenceId) ? trim((string) $providerReferenceId) : null;

        if ($storedRef !== null && $passedRef !== null && $storedRef !== $passedRef) {
            return new TopUpStatusInquiryResult(
                status: TopUpStatusInquiryResult::STATUS_UNKNOWN,
                providerReferenceId: $storedRef,
                definitive: false,
                reason: 'Provider reference tidak konsisten dengan referensi transaksi yang tersimpan.',
            );
        }

        // Fail-closed: repeat POST /api/top-up dan /api/check-status belum diverifikasi pada IAK Sandbox aktual,
        // sehingga inquiry tidak mengirim request HTTP keluar sampai kontrak check-status terverifikasi live.
        return new TopUpStatusInquiryResult(
            status: TopUpStatusInquiryResult::STATUS_UNKNOWN,
            providerReferenceId: $storedRef ?? $passedRef,
            definitive: false,
            reason: 'Status inquiry IAK bersifat fail-closed sampai endpoint check-status diverifikasi pada IAK Sandbox.',
        );
    }

    private function resolveActiveMapping(Order $order): ProductProviderMapping
    {
        $mapping = ProductProviderMapping::query()
            ->where('product_id', $order->product_id)
            ->forProvider(self::DRIVER_NAME)
            ->active()
            ->orderBy('priority')
            ->orderBy('id')
            ->first();

        if (! $mapping) {
            throw new TopUpPreSubmissionException(
                'Mapping produk IAK aktif tidak tersedia untuk produk ini.'
            );
        }

        return $mapping;
    }

    private function resolveCustomerId(Order $order, ProductProviderMapping $mapping): string
    {
        $accountId = trim((string) $order->game_account_id);
        if ($accountId === '') {
            throw new TopUpPreSubmissionException(
                'Game account ID tidak boleh kosong untuk pengiriman IAK.'
            );
        }

        $requiresServer = (bool) ($mapping->account_rules['requires_server_id'] ?? $order->product?->game?->requires_server_id ?? false);
        $serverId = trim((string) ($order->game_server_id ?? ''));

        if ($requiresServer) {
            if ($serverId === '') {
                throw new TopUpPreSubmissionException(
                    'Server/Zone ID wajib tersedia untuk produk ini.'
                );
            }

            return "{$accountId}|{$serverId}";
        }

        return $accountId;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function extractResponseCode(array $data): string
    {
        if (! isset($data['rc']) || ! is_scalar($data['rc'])) {
            return '';
        }

        return trim((string) $data['rc']);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function extractTransactionId(array $data): ?string
    {
        if (! isset($data['tr_id']) || ! is_scalar($data['tr_id'])) {
            return null;
        }

        $trimmed = trim((string) $data['tr_id']);
        if ($trimmed === '' || preg_match('/^[A-Za-z0-9_-]{1,64}$/', $trimmed) !== 1) {
            return null;
        }

        return $trimmed;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function extractResponseRefId(array $data): ?string
    {
        if (! isset($data['ref_id']) || ! is_scalar($data['ref_id'])) {
            return null;
        }

        $trimmed = trim((string) $data['ref_id']);

        return $trimmed !== '' ? $trimmed : null;
    }

    private function isContradictorySuccessStatus(mixed $status): bool
    {
        if ($status === null) {
            return false;
        }

        if (is_int($status) || is_float($status) || (is_string($status) && is_numeric(trim($status)))) {
            $numeric = (int) $status;

            return in_array($numeric, [0, 2, 3, 39], true);
        }

        if (is_string($status)) {
            $normalized = strtolower(trim($status));

            return in_array($normalized, ['failed', 'fail', 'error', 'pending', 'process', 'processing'], true);
        }

        return false;
    }
}
