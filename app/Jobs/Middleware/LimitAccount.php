<?php

namespace App\Jobs\Middleware;

use App\Jobs\RefreshProfile;
use App\OnlyFans\AccountThrottle;
use Closure;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;

/**
 * Keeps one account from using all workers. A job that has to wait goes back
 * to the queue, so its worker is free for other accounts.
 */
final class LimitAccount
{
    /** Frees the slot of a worker that died. Must be longer than the job timeout. */
    private const SLOT_EXPIRES_AFTER_SECONDS = 40;

    public function __construct(private AccountThrottle $throttle) {}

    public function handle(RefreshProfile $job, Closure $next): void
    {
        if ($this->releaseIfPaused($job)) {
            return;
        }

        // A working account frees a slot within moments, so a short wait is
        // cheaper than another trip through the queue. A failing account may
        // hold its slots until they time out, so its jobs never wait here.
        // The limiter counts whole clock seconds: 2 means one to two seconds.
        $waitSeconds = $this->throttle->isFailing($job->accountId) ? 0 : 2;

        Redis::funnel("account:{$job->accountId}:requests")
            ->limit(config('onlyfans.max_concurrent_per_account'))
            ->releaseAfter(self::SLOT_EXPIRES_AFTER_SECONDS)
            ->block($waitSeconds)
            ->sleep(50)
            ->then(
                // The account may have been paused while this job was waiting.
                fn () => $this->releaseIfPaused($job) || $next($job),
                function () use ($job) {
                    Log::debug('Profile refresh waiting: account busy', $job->logContext());
                    $job->release(random_int(1, 3));
                },
            );
    }

    private function releaseIfPaused(RefreshProfile $job): bool
    {
        $seconds = $this->throttle->pausedFor($job->accountId);

        if ($seconds === 0) {
            return false;
        }

        $delay = $seconds + random_int(0, 5);
        Log::info('Profile refresh waiting: account paused', [...$job->logContext(), 'retry_in' => $delay]);
        $job->release($delay);

        return true;
    }
}
