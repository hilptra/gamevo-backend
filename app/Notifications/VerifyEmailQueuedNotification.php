<?php

namespace App\Notifications;

use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Support\Facades\Log;
use Throwable;

class VerifyEmailQueuedNotification extends VerifyEmail implements ShouldQueue, ShouldQueueAfterCommit
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 30;

    /**
     * @var array<int, int>
     */
    public array $backoff = [10, 30, 60];

    public function __construct()
    {
        $this->afterCommit();
    }

    public function failed(Throwable $exception): void
    {
        Log::error('Queued email verification notification failed permanently.', [
            'exception_class' => $exception::class,
        ]);
    }
}
