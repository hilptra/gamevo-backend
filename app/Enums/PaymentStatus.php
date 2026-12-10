<?php

namespace App\Enums;

enum PaymentStatus: string
{
    case PENDING = 'pending';
    case PAID = 'paid';
    case CHALLENGED = 'challenged';
    case FAILED = 'failed';
    case CANCELLED = 'cancelled';
    case EXPIRED = 'expired';
    case REFUNDED = 'refunded';

    public function isTerminal(): bool
    {
        return in_array($this, [
            self::FAILED,
            self::CANCELLED,
            self::EXPIRED,
            self::REFUNDED,
        ], true);
    }

    public function isActive(): bool
    {
        return in_array($this, [
            self::PENDING,
            self::PAID,
            self::CHALLENGED,
        ], true);
    }

    public function canTransitionTo(self $next): bool
    {
        if ($this === $next) {
            return true;
        }

        return match ($this) {
            self::PENDING => in_array($next, [
                self::PAID,
                self::CHALLENGED,
                self::FAILED,
                self::CANCELLED,
                self::EXPIRED,
            ], true),
            self::CHALLENGED => in_array($next, [
                self::PAID,
                self::FAILED,
                self::CANCELLED,
                self::EXPIRED,
                self::REFUNDED,
            ], true),
            self::PAID => $next === self::REFUNDED,
            self::FAILED,
            self::CANCELLED,
            self::EXPIRED,
            self::REFUNDED => false,
        };
    }

    /**
     * Map raw Midtrans transaction_status + fraud_status to internal PaymentStatus.
     * Returns null for unrecognized statuses.
     */
    public static function fromMidtrans(string $transactionStatus, ?string $fraudStatus = null): ?self
    {
        return match ($transactionStatus) {
            'pending', 'authorize' => self::PENDING,
            'settlement' => self::PAID,
            'capture' => match ($fraudStatus) {
                'accept' => self::PAID,
                'challenge' => self::CHALLENGED,
                'deny' => self::FAILED,
                default => null,
            },
            'deny' => self::FAILED,
            'cancel' => self::CANCELLED,
            'expire' => self::EXPIRED,
            'refund', 'partial_refund' => self::REFUNDED,
            default => null,
        };
    }
}
