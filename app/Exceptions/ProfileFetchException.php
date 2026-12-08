<?php

namespace App\Exceptions;

use App\Enums\FailureType;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use RuntimeException;
use Throwable;

/**
 * A profile could not be fetched. The message is a short reason without any
 * request data, so it is safe to store and log.
 */
final class ProfileFetchException extends RuntimeException
{
    private function __construct(
        public readonly FailureType $type,
        string $reason,
        public readonly ?int $retryAfter = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($reason, previous: $previous);
    }

    public static function fromHttpError(RequestException|ConnectionException $exception): self
    {
        if ($exception instanceof ConnectionException) {
            return str_contains($exception->getMessage(), 'cURL error 28')
                ? new self(FailureType::Timeout, 'Timeout', previous: $exception)
                : new self(FailureType::Temporary, 'Connection error', previous: $exception);
        }

        $status = $exception->response->status();

        return new self(
            FailureType::fromStatus($status),
            $status === 400 ? 'HTTP 400: the signing values may be outdated, see docs/signing.md' : "HTTP {$status}",
            self::parseRetryAfter($exception->response->header('Retry-After')),
            $exception,
        );
    }

    public static function invalidResponse(string $reason): self
    {
        return new self(FailureType::Invalid, $reason);
    }

    /**
     * Retry-After is either a number of seconds or a date. Often it is missing.
     */
    private static function parseRetryAfter(string $header): ?int
    {
        if (ctype_digit($header)) {
            return (int) $header;
        }

        $date = $header === '' ? false : strtotime($header);

        return $date === false ? null : max(0, $date - now()->getTimestamp());
    }
}
