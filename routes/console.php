<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('orders:expire-unpaid')
    ->everyMinute()
    ->withoutOverlapping(10);

if ((bool) config('queue.cron.enabled', false)) {
    $retryAfter = max(30, (int) config('queue.connections.database.retry_after', 90));
    $maxSafeTimeout = max(10, min(55, $retryAfter - 10));
    $timeout = max(10, min((int) config('queue.cron.timeout', 50), $maxSafeTimeout));
    $maxTime = max(10, min((int) config('queue.cron.max_time', 50), 55));
    $overlapMinutes = max(2, (int) config('queue.cron.overlap_expires_minutes', 5));

    Schedule::command('queue:work', [
        'database',
        '--stop-when-empty',
        '--tries=3',
        "--timeout={$timeout}",
        "--max-time={$maxTime}",
    ])
        ->name('queue-work-database-cron')
        ->everyMinute()
        ->withoutOverlapping($overlapMinutes);
}
