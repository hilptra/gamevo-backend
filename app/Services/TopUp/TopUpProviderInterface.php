<?php

namespace App\Services\TopUp;

use App\Models\Order;

interface TopUpProviderInterface
{
    /**
     * Execute a top-up fulfillment request for the given order.
     *
     * Contract for production providers:
     * - `$idempotencyKey` is a stable per-order key (e.g. `TOPUP-{order_number}`) persisted
     *   before provider submission and must not be regenerated across retries for the same order.
     * - Production providers must transmit `$idempotencyKey` to the upstream vendor API when
     *   supported and treat duplicate-key responses as idempotent status lookups rather than
     *   submitting a second top-up.
     * - Sending `$idempotencyKey` alone does not guarantee upstream idempotency; the external
     *   provider must enforce the key natively, otherwise status reconciliation must precede retry.
     *
     * @return array{
     *     status: string,
     *     provider_reference_id?: string|null,
     *     response_payload?: array<string, mixed>|null
     * }
     */
    public function process(Order $order, ?string $idempotencyKey = null): array;
}
