<?php

namespace App\Services\OnlyFans;

final class RetryDelay
{
    /**
     * Exponential delay, randomized between half and all of its value so that
     * jobs which failed together do not retry together.
     */
    public static function seconds(int $attempt, int $base): int
    {
        $max = min(config('onlyfans.retry.cap'), $base * 2 ** min($attempt - 1, 16));

        return random_int((int) ceil($max / 2), $max);
    }
}
