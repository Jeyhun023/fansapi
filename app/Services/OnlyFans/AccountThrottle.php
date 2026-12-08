<?php

namespace App\Services\OnlyFans;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Remembers which accounts are rate limited, shared by all workers.
 */
final class AccountThrottle
{
    private const FAILING_FOR_SECONDS = 60;

    /**
     * Seconds until the account may be used again, or 0 if it is not paused.
     */
    public function pausedFor(int $accountId): int
    {
        return max(0, (int) Cache::get("account:{$accountId}:paused_until") - now()->getTimestamp());
    }

    /**
     * @param  int|null  $retryAfter  Seconds requested by the upstream, if it said so
     */
    public function pause(int $accountId, ?int $retryAfter): int
    {
        // Another worker already paused it for the same rate limit.
        if ($remaining = $this->pausedFor($accountId)) {
            return $remaining;
        }

        Cache::add("account:{$accountId}:rate_limits", 0, now()->addHours(6));
        $rateLimits = (int) Cache::increment("account:{$accountId}:rate_limits");

        $seconds = $retryAfter === null
            ? RetryDelay::seconds($rateLimits, config('onlyfans.retry.rate_limit_base'))
            : min($retryAfter, 3600) + random_int(0, 5);

        Cache::put("account:{$accountId}:paused_until", now()->getTimestamp() + $seconds, $seconds);
        Log::warning('Account paused', ['account_id' => $accountId, 'seconds' => $seconds, 'rate_limits_in_a_row' => $rateLimits]);

        return $seconds;
    }

    public function recordSuccess(int $accountId): void
    {
        Cache::forget("account:{$accountId}:rate_limits");
        Cache::forget("account:{$accountId}:failing");
    }

    public function recordFailure(int $accountId): void
    {
        Cache::put("account:{$accountId}:failing", true, self::FAILING_FOR_SECONDS);
    }

    /**
     * Whether its latest requests were rate limited, timed out or got a 5xx.
     */
    public function isFailing(int $accountId): bool
    {
        return Cache::has("account:{$accountId}:failing");
    }
}
