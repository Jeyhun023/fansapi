<?php

namespace App\Services\OnlyFans;

/**
 * Builds the headers the public OnlyFans web client sends when logged out.
 */
final class RequestSigner
{
    private const LOGGED_OUT_USER_ID = '0';

    /**
     * @return array<string, string>
     */
    public function headers(string $path, int $timeMs): array
    {
        return [
            'App-Token' => config('onlyfans.signing.app_token'),
            'Sign' => $this->sign($path, $timeMs),
            'Time' => (string) $timeMs,
            'X-Bc' => bin2hex(random_bytes(20)),
        ];
    }

    public function sign(string $path, int $timeMs): string
    {
        $rules = config('onlyfans.signing');

        $hash = sha1(implode("\n", [$rules['static_key'], $timeMs, $path, self::LOGGED_OUT_USER_ID]));

        $checksum = $rules['checksum_constant'];
        foreach ($rules['checksum_positions'] as $position) {
            $checksum += ord($hash[$position]);
        }

        return implode(':', [$rules['prefix'], $hash, dechex(abs($checksum)), $rules['suffix']]);
    }
}
