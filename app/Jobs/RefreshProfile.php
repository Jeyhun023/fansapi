<?php

namespace App\Jobs;

use App\Models\Profile;
use App\OnlyFans\OnlyFansClient;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

class RefreshProfile implements ShouldQueue
{
    use Queueable;

    public int $timeout = 30;

    public function __construct(public readonly int $profileId) {}

    public function handle(OnlyFansClient $client): void
    {
        $profile = Profile::findOrFail($this->profileId);
        $profile->update(['last_attempt_at' => now()]);

        $data = $client->profile($profile->username);

        $profile->update([
            'onlyfans_id' => $data->payload['id'],
            'name' => $data->payload['name'] ?? null,
            'about' => $data->payload['about'] ?? null,
            'likes' => $data->likes,
            'revision' => $data->revision,
            'data' => $data->payload,
            'last_success_at' => now(),
        ]);

        Log::info('Profile refreshed', [
            'account_id' => $profile->account_id,
            'profile_id' => $profile->id,
            'username' => $profile->username,
            'job_id' => $this->job?->uuid(),
            'attempt' => $this->attempts(),
            'likes' => $data->likes,
            'revision' => $data->revision,
            'peak_memory_mb' => round(memory_get_peak_usage(true) / 1048576, 1),
        ]);
    }
}
