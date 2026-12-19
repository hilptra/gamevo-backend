<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Order Payment Expiration Policy
    |--------------------------------------------------------------------------
    |
    | Unpaid pending orders receive an authoritative server deadline calculated
    | when the order is created. Expired unpaid orders are cancelled by the
    | scheduled orders:expire-unpaid command when safe to do so.
    |
    */
    'payment_expiry_minutes' => max(1, (int) env('ORDER_PAYMENT_EXPIRY_MINUTES', 15)),

    'expire_batch_size' => max(1, (int) env('ORDER_EXPIRE_BATCH_SIZE', 100)),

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
    'snap_min_duration_minutes' => max(5, (int) env('ORDER_SNAP_MIN_DURATION_MINUTES', 5)),

    'snap_reuse_buffer_seconds' => max(0, (int) env('ORDER_SNAP_REUSE_BUFFER_SECONDS', 60)),

    'expire_snap_grace_seconds' => max(0, (int) env('ORDER_EXPIRE_SNAP_GRACE_SECONDS', 120)),
];
