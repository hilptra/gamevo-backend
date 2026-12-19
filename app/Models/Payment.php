<?php

namespace App\Models;

use App\Enums\PaymentStatus;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Payment extends Model
{
    use HasFactory;

    public const PROVIDER_STATUS_LATE_SETTLEMENT = 'late_settlement_requires_review';

    protected $fillable = [
        'order_id',
        'attempt_number',
        'payment_method',
        'midtrans_order_id',
        'midtrans_transaction_id',
        'snap_token',
        'snap_requested_at',
        'snap_expires_at',
        'snap_session_expires_at',
        'amount',
        'status',
        'provider_status',
        'fraud_status',
        'paid_at',
    ];

    protected $casts = [
        'attempt_number' => 'integer',
        'amount' => 'decimal:2',
        'status' => PaymentStatus::class,
        'snap_requested_at' => 'datetime',
        'snap_expires_at' => 'datetime',
        'snap_session_expires_at' => 'datetime',
        'paid_at' => 'datetime',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function hasKnownExternalSnapExpiry(): bool
    {
        return $this->snap_session_expires_at !== null;
    }

    public function hasValidSnapToken(): bool
    {
        if ($this->status !== PaymentStatus::PENDING || blank($this->snap_token)) {
            return false;
        }

        if ($this->snap_session_expires_at !== null) {
            return $this->snap_session_expires_at->isFuture()
                && ($this->snap_expires_at === null || $this->snap_expires_at->isFuture());
        }

        return $this->snap_expires_at !== null && $this->snap_expires_at->isFuture();
    }

    public function isSnapTokenExpired(): bool
    {
        return $this->status === PaymentStatus::PENDING
            && filled($this->snap_token)
            && $this->snap_expires_at !== null
            && $this->snap_expires_at->lte(now());
    }

    public function isSnapRequestInFlight(int $timeoutSeconds = 60): bool
    {
        return $this->status === PaymentStatus::PENDING
            && blank($this->snap_token)
            && $this->provider_status === 'requesting_snap'
            && $this->snap_requested_at !== null
            && $this->snap_requested_at->gt(now()->subSeconds($timeoutSeconds));
    }

    public function isSnapRequestUncertain(int $timeoutSeconds = 60): bool
    {
        if ($this->status !== PaymentStatus::PENDING || filled($this->snap_token)) {
            return false;
        }

        if ($this->provider_status === 'snap_uncertain') {
            return true;
        }

        if ($this->provider_status === 'requesting_snap') {
            return $this->snap_requested_at === null
                || $this->snap_requested_at->lte(now()->subSeconds($timeoutSeconds));
        }

        return false;
    }

    public function isSafeToRetrySnapCreation(): bool
    {
        return $this->status === PaymentStatus::FAILED
            && $this->provider_status === 'gateway_error'
            && blank($this->snap_token)
            && blank($this->midtrans_transaction_id)
            && blank($this->payment_method)
            && $this->paid_at === null;
    }

    public function hasLateSettlementReconciliationRequired(): bool
    {
        return $this->provider_status === self::PROVIDER_STATUS_LATE_SETTLEMENT;
    }

    /**
     * Determine whether this payment state must block manual customer cancellation.
     * Fails closed for ANY pending payment (including issued Snap tokens without local
     * transaction ID or payment method) because Midtrans sessions remain live until revoked/expired.
     */
    public function blocksOrderCancellation(int $snapInFlightTimeoutSeconds = 60): bool
    {
        if ($this->hasLateSettlementReconciliationRequired()) {
            return true;
        }

        if (in_array($this->status, [
            PaymentStatus::PAID,
            PaymentStatus::REFUNDED,
            PaymentStatus::CHALLENGED,
            PaymentStatus::PENDING,
        ], true)) {
            return true;
        }

        if ($this->status === PaymentStatus::FAILED && filled($this->snap_token)) {
            return true;
        }

        return false;
    }

    /**
     * Determine whether this payment state must block automatic order expiration.
     * For PENDING payments with an issued Snap token, requires a known external session
     * deadline (`snap_session_expires_at`) plus the configured grace period to have elapsed.
     */
    public function blocksOrderExpiration(int $graceSeconds = 120, int $snapInFlightTimeoutSeconds = 60): bool
    {
        if ($this->hasLateSettlementReconciliationRequired()) {
            return true;
        }

        if (in_array($this->status, [
            PaymentStatus::PAID,
            PaymentStatus::REFUNDED,
            PaymentStatus::CHALLENGED,
        ], true)) {
            return true;
        }

        if ($this->status !== PaymentStatus::PENDING) {
            return false;
        }

        if ($this->isSnapRequestInFlight($snapInFlightTimeoutSeconds) || $this->isSnapRequestUncertain($snapInFlightTimeoutSeconds)) {
            return true;
        }

        if (blank($this->snap_token)) {
            return true;
        }

        if (
            $this->midtrans_transaction_id !== null
            || $this->payment_method !== null
            || $this->provider_status === 'authorize'
        ) {
            return true;
        }

        if ($this->snap_session_expires_at === null) {
            return true;
        }

        $safeAfter = $this->snap_session_expires_at->copy()->addSeconds(max(0, $graceSeconds));

        return $safeAfter->gt(now());
    }
}
