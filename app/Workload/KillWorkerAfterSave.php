<?php

namespace App\Workload;

use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Redis;

/**
 * Kills the current worker once, after the job saved its data and before the
 * job is removed from Redis. SIGKILL cannot be caught, so nothing is cleaned up.
 */
final class KillWorkerAfterSave
{
    private const FLAG = 'workload:kill-worker';

    public static function arm(): void
    {
        Redis::set(self::FLAG, 1);
    }

    public function handle(MessageLogged $event): void
    {
        // The last thing a successful job does before it is acknowledged.
        if ($event->message === 'Profile refresh finished' && Redis::del(self::FLAG) === 1) {
            posix_kill(getmypid(), SIGKILL);
        }
    }
}
