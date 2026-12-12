<?php

namespace App\Models;

use App\Enums\PaymentStatus;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Payment extends Model
{
    use HasFactory;

    protected $fillable = [
        'order_id',
        'attempt_number',
        'payment_method',
        'midtrans_order_id',
        'midtrans_transaction_id',
        'snap_token',
        'snap_requested_at',
        'snap_expires_at',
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
        'paid_at' => 'datetime',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function hasValidSnapToken(): bool
    {
        if ($this->status !== PaymentStatus::PENDING || blank($this->snap_token)) {
            return false;
        }

        return $this->snap_expires_at === null || $this->snap_expires_at->isFuture();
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
}
