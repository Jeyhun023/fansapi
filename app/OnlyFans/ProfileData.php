<?php

namespace App\OnlyFans;

/**
 * A validated profile response. An instance only exists if the data is usable.
 */
final readonly class ProfileData
{
    /**
     * @param  array<string, mixed>  $payload
     */
    private function __construct(
        public int $likes,
        public int $revision,
        public array $payload,
    ) {}

    /**
     * The live API has no revision field, so the request start time is used to
     * order responses: a request that started later wins.
     */
    public static function fromLiveResponse(mixed $json, string $username, int $requestedAtMs): self
    {
        if (! is_array($json)) {
            throw new InvalidProfileResponse('Response body is not a JSON object.');
        }

        if (! is_int($json['id'] ?? null) || strcasecmp((string) ($json['username'] ?? ''), $username) !== 0) {
            throw new InvalidProfileResponse('Response does not describe the requested profile.');
        }

        return new self(self::likes($json, 'favoritedCount'), $requestedAtMs, $json);
    }

    /**
     * @param  array<string, mixed>  $source
     */
    private static function likes(array $source, string $key): int
    {
        if (! array_key_exists($key, $source)) {
            throw new InvalidProfileResponse("Response has no {$key} field.");
        }

        if (! is_int($source[$key]) || $source[$key] < 0) {
            throw new InvalidProfileResponse("Field {$key} is not a non-negative integer.");
        }

        return $source[$key];
    }
}
