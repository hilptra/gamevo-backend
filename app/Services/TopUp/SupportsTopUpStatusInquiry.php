<?php

namespace App\Services\TopUp;

use App\Models\Order;

interface SupportsTopUpStatusInquiry
{
    /**
     * Inquire the current status of a previously submitted top-up transaction without resubmitting it.
     */
    public function inquireStatus(
        string $idempotencyKey,
        ?string $providerReferenceId = null,
        ?Order $order = null,
    ): TopUpStatusInquiryResult;
}
