<?php

namespace App\Jobs\Middleware;

use App\Jobs\RefreshProfile;
use App\OnlyFans\AccountThrottle;
use Closure;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;

/**
 * Keeps one account from using all workers. A job that has to wait goes back
 * to the queue, so its worker is free for other accounts straight away.
 */
final class LimitAccount
{
    /** Frees the slot of a worker that died. Must be longer than the job timeout. */
    private const SLOT_EXPIRES_AFTER_SECONDS = 40;

    public function handle(RefreshProfile $job, Closure $next): void
    {
        if ($seconds = app(AccountThrottle::class)->pausedFor($job->accountId)) {
            $delay = $seconds + random_int(0, 5);
            Log::info('Profile refresh waiting: account paused', [...$job->logContext(), 'retry_in' => $delay]);
            $job->release($delay);

            return;
        }

        Redis::funnel("account:{$job->accountId}:requests")
            ->limit(config('onlyfans.max_concurrent_per_account'))
            ->releaseAfter(self::SLOT_EXPIRES_AFTER_SECONDS)
            ->block(0)
            ->then(
                fn () => $next($job),
                function () use ($job) {
                    Log::debug('Profile refresh waiting: account busy', $job->logContext());
                    $job->release(random_int(1, 3));
                },
            );
    }
}
