<?php

use Illuminate\Console\Scheduling\Schedule;

it('tidak menjadwalkan command rekonsiliasi atau recovery massal tanpa target eksplisit', function () {
    $schedule = app(Schedule::class);
    $commands = collect($schedule->events())
        ->map(static fn ($event): string => (string) $event->command)
        ->all();

    expect($commands)->toBeArray()->toBeEmpty();

    foreach ($commands as $command) {
        expect($command)->not->toContain('payments:reconcile');
        expect($command)->not->toContain('topups:recover');
    }
});
