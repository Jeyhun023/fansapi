<?php

namespace App\Enums;

enum FailureType: string
{
    /** HTTP 429. Pause the whole account, then retry. */
    case RateLimited = 'rate_limited';

    /** No answer in time. It held a worker all along, so retry later and less often. */
    case Timeout = 'timeout';

    /** 5xx or a failed connection. Retry this job with backoff. */
    case Temporary = 'temporary';

    /** The body is not a valid profile. Retrying cannot fix a format change. */
    case Invalid = 'invalid';

    /** Other 4xx, such as an unknown profile or a rejected signature. */
    case Permanent = 'permanent';

    public static function fromStatus(int $status): self
    {
        return match (true) {
            $status === 429 => self::RateLimited,
            $status === 408, $status >= 500 => self::Temporary,
            default => self::Permanent,
        };
    }

    /**
     * Upstream calls a job may make before it gives up on this kind of failure.
     */
    public function maxCalls(): int
    {
        return match ($this) {
            self::RateLimited, self::Temporary => config('onlyfans.retry.max_calls'),
            self::Timeout => config('onlyfans.retry.max_calls_timeout'),
            self::Invalid, self::Permanent => 1,
        };
    }
}
