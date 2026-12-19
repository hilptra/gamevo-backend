<?php

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Schedule as ScheduleFacade;

it('hanya menjadwalkan orders:expire-unpaid dengan withoutOverlapping secara default saat QUEUE_CRON_ENABLED nonaktif', function () {
    expect(config('queue.cron.enabled'))->toBeFalse();

    $schedule = app(Schedule::class);
    $events = collect($schedule->events());
    $commands = $events
        ->map(static fn ($event): string => (string) $event->command)
        ->all();

    expect($commands)->toHaveCount(1)
        ->and($commands[0])->toContain('orders:expire-unpaid')
        ->and($events->first()?->withoutOverlapping)->toBeTrue()
        ->and($events->first()?->expiresAt)->toBe(10);

    foreach ($commands as $command) {
        expect($command)->not->toContain('payments:reconcile');
        expect($command)->not->toContain('topups:recover');
        expect($command)->not->toContain('queue:work');
    }
});

it('mendaftarkan queue:work database --stop-when-empty secara aman dengan withoutOverlapping hanya ketika QUEUE_CRON_ENABLED aktif', function () {
    $originalSchedule = app(Schedule::class);
    $originalCronConfig = config('queue.cron');
    $originalRetryAfter = config('queue.connections.database.retry_after');

    $isolatedSchedule = new Schedule;

    try {
        config()->set('queue.cron.enabled', true);
        config()->set('queue.cron.timeout', 50);
        config()->set('queue.cron.max_time', 50);
        config()->set('queue.cron.overlap_expires_minutes', 5);
        config()->set('queue.connections.database.retry_after', 90);

        app()->instance(Schedule::class, $isolatedSchedule);
        ScheduleFacade::clearResolvedInstance(Schedule::class);

        require base_path('routes/console.php');

        $events = collect($isolatedSchedule->events());
        expect($events)->toHaveCount(2);

        $queueEvent = $events->first(
            static fn ($event): bool => str_contains((string) $event->command, 'queue:work')
        );

        expect($queueEvent)->not->toBeNull()
            ->and((string) $queueEvent->command)->toContain('queue:work')
            ->and((string) $queueEvent->command)->toContain('database')
            ->and((string) $queueEvent->command)->toContain('--stop-when-empty')
            ->and((string) $queueEvent->command)->toContain('--tries=3')
            ->and((string) $queueEvent->command)->toContain('--timeout=50')
            ->and((string) $queueEvent->command)->toContain('--max-time=50')
            ->and($queueEvent->expression)->toBe('* * * * *')
            ->and($queueEvent->withoutOverlapping)->toBeTrue()
            ->and($queueEvent->expiresAt)->toBe(5);
    } finally {
        app()->instance(Schedule::class, $originalSchedule);
        ScheduleFacade::clearResolvedInstance(Schedule::class);
        config()->set('queue.cron', $originalCronConfig);
        config()->set('queue.connections.database.retry_after', $originalRetryAfter);
    }
});

it('membatasi timeout cron queue agar selalu lebih kecil dari retry_after', function () {
    $originalSchedule = app(Schedule::class);
    $originalCronConfig = config('queue.cron');
    $originalRetryAfter = config('queue.connections.database.retry_after');

    $isolatedSchedule = new Schedule;

    try {
        config()->set('queue.cron.enabled', true);
        config()->set('queue.cron.timeout', 120);
        config()->set('queue.cron.max_time', 120);
        config()->set('queue.connections.database.retry_after', 45);

        app()->instance(Schedule::class, $isolatedSchedule);
        ScheduleFacade::clearResolvedInstance(Schedule::class);

        require base_path('routes/console.php');

        $queueEvent = collect($isolatedSchedule->events())->first(
            static fn ($event): bool => str_contains((string) $event->command, 'queue:work')
        );

        expect($queueEvent)->not->toBeNull()
            ->and((string) $queueEvent->command)->toContain('--timeout=35')
            ->and((string) $queueEvent->command)->toContain('--max-time=55');
    } finally {
        app()->instance(Schedule::class, $originalSchedule);
        ScheduleFacade::clearResolvedInstance(Schedule::class);
        config()->set('queue.cron', $originalCronConfig);
        config()->set('queue.connections.database.retry_after', $originalRetryAfter);
    }
});
