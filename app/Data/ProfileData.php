<?php

namespace App\Data;

use App\Exceptions\ProfileFetchException;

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
     * Accepts three formats:
     * - live site:   { id, username, favoritedCount, ... }
     * - old format:  { likes, revision }
     * - new format:  { profile: { likes }, revision }
     */
    public static function fromResponse(mixed $json, string $username, int $requestedAtMs): self
    {
        if (! is_array($json)) {
            throw ProfileFetchException::invalidResponse('Response body is not a JSON object.');
        }

        if (array_key_exists('favoritedCount', $json)) {
            if (! is_int($json['id'] ?? null) || strcasecmp((string) ($json['username'] ?? ''), $username) !== 0) {
                throw ProfileFetchException::invalidResponse('Response does not describe the requested profile.');
            }

            // The live site has no revision, so responses are ordered by when
            // their request started: the request that started later wins.
            return new self(self::count($json, 'favoritedCount'), $requestedAtMs, $json);
        }

        $source = is_array($json['profile'] ?? null) ? $json['profile'] : $json;

        return new self(self::count($source, 'likes'), self::count($json, 'revision'), $json);
    }

    /**
     * Profile details present in this response. Missing ones are left out, so
     * they never overwrite stored values.
     *
     * @return array<string, mixed>
     */
    public function details(): array
    {
        return array_filter([
            'onlyfans_id' => $this->payload['id'] ?? null,
            'name' => $this->payload['name'] ?? null,
            'about' => $this->payload['about'] ?? null,
        ], fn (mixed $value) => $value !== null);
    }

    /**
     * Zero is a valid count. A missing value is not zero.
     *
     * @param  array<string, mixed>  $source
     */
    private static function count(array $source, string $key): int
    {
        if (! array_key_exists($key, $source)) {
            throw ProfileFetchException::invalidResponse("Response has no {$key} field.");
        }

        if (! is_int($source[$key]) || $source[$key] < 0) {
            throw ProfileFetchException::invalidResponse("Field {$key} is not a non-negative integer.");
        }

        return $source[$key];
    }
}
