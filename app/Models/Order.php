<?php

namespace App\Models;

use App\Enums\PaymentStatus;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Order extends Model
{
    use HasFactory;

    public const CANCELLATION_REASON_PAYMENT_EXPIRED = 'payment_expired';

    public const CANCELLATION_REASON_CUSTOMER_CANCELLED = 'customer_cancelled';

    protected $fillable = [
        'order_number',
        'user_id',
        'product_id',
        'game_account_id',
        'game_server_id',
        'product_name_snapshot',
        'price_snapshot',
        'status',
        'expires_at',
        'cancelled_at',
        'cancellation_reason',
    ];

    protected $casts = [
        'price_snapshot' => 'decimal:2',
        'expires_at' => 'datetime',
        'cancelled_at' => 'datetime',
    ];

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->lte(now());
    }

    public function isCancelled(): bool
    {
        return $this->status === 'cancelled';
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function payment(): HasOne
    {
        return $this->hasOne(Payment::class)->latestOfMany('attempt_number');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class)->orderBy('attempt_number');
    }

    public function activePayment(): HasOne
    {
        return $this->hasOne(Payment::class)->whereIn('status', [
            PaymentStatus::PENDING->value,
            PaymentStatus::PAID->value,
            PaymentStatus::CHALLENGED->value,
        ]);
    }

    public function topUpTransaction(): HasOne
    {
        return $this->hasOne(TopUpTransaction::class);
    }
}
