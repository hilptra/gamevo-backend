<?php

use Illuminate\Console\Scheduling\Schedule;

it('hanya menjadwalkan orders:expire-unpaid dengan withoutOverlapping dan tidak menjadwalkan rekonsiliasi atau recovery massal', function () {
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
    }
});
