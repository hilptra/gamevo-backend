<?php

$rawSnapMinDuration = env('ORDER_SNAP_MIN_DURATION_MINUTES', 5);
$snapMinDurationMinutes = is_numeric($rawSnapMinDuration) && (int) $rawSnapMinDuration > 0
    ? max(5, (int) $rawSnapMinDuration)
    : 5;

$rawPaymentExpiry = env('ORDER_PAYMENT_EXPIRY_MINUTES', 15);
$paymentExpiryMinutes = is_numeric($rawPaymentExpiry) && (int) $rawPaymentExpiry > 0
    ? max($snapMinDurationMinutes, (int) $rawPaymentExpiry)
    : max($snapMinDurationMinutes, 15);

$rawExpireBatchSize = env('ORDER_EXPIRE_BATCH_SIZE', 100);
$expireBatchSize = is_numeric($rawExpireBatchSize) && (int) $rawExpireBatchSize > 0
    ? max(1, (int) $rawExpireBatchSize)
    : 100;

$rawSnapReuseBuffer = env('ORDER_SNAP_REUSE_BUFFER_SECONDS', 60);
$snapReuseBufferSeconds = is_numeric($rawSnapReuseBuffer)
    ? max(0, (int) $rawSnapReuseBuffer)
    : 60;

$rawExpireSnapGrace = env('ORDER_EXPIRE_SNAP_GRACE_SECONDS', 120);
$expireSnapGraceSeconds = is_numeric($rawExpireSnapGrace)
    ? max(0, (int) $rawExpireSnapGrace)
    : 120;

return [
    /*
    |--------------------------------------------------------------------------
    | Order Payment Expiration Policy
    |--------------------------------------------------------------------------
    |
    | Unpaid pending orders receive an authoritative server deadline calculated
    | when the order is created. The effective payment_expiry_minutes is always
    | clamped to at least snap_min_duration_minutes (minimum 5 minutes) so new
    | orders remain compatible with Midtrans Snap expiry requirements.
    |
    */
    'payment_expiry_minutes' => $paymentExpiryMinutes,

    'expire_batch_size' => $expireBatchSize,

    /*
    |--------------------------------------------------------------------------
    | Midtrans Snap Session Safety Policy
    |--------------------------------------------------------------------------
    |
    | Midtrans requires at least 5 minutes for page_expiry and Virtual Account
    | custom expiry. Near-expiry reuse blocking and post-expiry grace period
    | prevent closing local orders while an external Snap session may still run.
    |
    */
    'snap_min_duration_minutes' => $snapMinDurationMinutes,

    'snap_reuse_buffer_seconds' => $snapReuseBufferSeconds,

    'expire_snap_grace_seconds' => $expireSnapGraceSeconds,
];
