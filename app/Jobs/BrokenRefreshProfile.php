<?php

namespace App\Jobs;

use App\Models\Profile;
use App\OnlyFans\OnlyFansClient;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * The handler from the incident, kept only to reproduce it. Never use it for
 * real refreshes: see RefreshProfile for the fixed version.
 */
class BrokenRefreshProfile implements ShouldQueue
{
    use Queueable;

    public int $timeout = 30;

    public readonly int $profileId;

    public function __construct(Profile $profile)
    {
        $this->profileId = $profile->id;
    }

    public function handle(OnlyFansClient $client): void
    {
        $profile = Profile::findOrFail($this->profileId);
        $response = $client->get($profile->username);

        $profile->update([
            'likes' => $response->json('likes', 0), // Bug: a missing value becomes zero
            'last_attempt_at' => now(),
            'last_success_at' => now(),             // Bug: the response is never checked
        ]);
    }
}
