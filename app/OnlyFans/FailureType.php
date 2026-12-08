<?php

namespace App\OnlyFans;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;

enum FailureType: string
{
    /** HTTP 429. Pause the whole account, then retry. */
    case RateLimited = 'rate_limited';

    /** Timeout, connection error or 5xx. Retry this job with backoff. */
    case Temporary = 'temporary';

    /** The body is not a valid profile. Retrying cannot fix a format change. */
    case Invalid = 'invalid';

    /** Other 4xx, such as an unknown profile or a rejected signature. */
    case Permanent = 'permanent';

    public static function of(RequestException|ConnectionException|InvalidProfileResponse $exception): self
    {
        if ($exception instanceof InvalidProfileResponse) {
            return self::Invalid;
        }

        if ($exception instanceof ConnectionException) {
            return self::Temporary;
        }

        $status = $exception->response->status();

        return match (true) {
            $status === 429 => self::RateLimited,
            $status === 408, $status >= 500 => self::Temporary,
            default => self::Permanent,
        };
    }
}
