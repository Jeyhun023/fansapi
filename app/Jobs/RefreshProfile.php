<?php

namespace App\Jobs;

use App\Models\Profile;
use App\OnlyFans\InvalidProfileResponse;
use App\OnlyFans\OnlyFansClient;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Only one job per profile can be pending. That saves work, but correctness
 * does not depend on it: Profile::applyRefresh() is safe to run twice.
 */
class RefreshProfile implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    private const RETRY_FAILED_PROFILE_AFTER_HOURS = 1;

    public int $timeout = 30;

    /** Releases the pending lock if a job is lost before it can finish. */
    public int $uniqueFor = 7200;

    public function __construct(public readonly int $profileId) {}

    public function uniqueId(): string
    {
        return (string) $this->profileId;
    }

    public function handle(OnlyFansClient $client): void
    {
        $profile = Profile::findOrFail($this->profileId);
        $profile->update(['last_attempt_at' => now()]);

        try {
            $data = $client->profile($profile->username);
        } catch (RequestException|ConnectionException|InvalidProfileResponse $exception) {
            $reason = $this->describe($exception);
            $profile->recordFailure($reason);
            Log::warning('Profile refresh failed', [...$this->logContext($profile), 'reason' => $reason]);

            throw $exception;
        }

        $outcome = $profile->applyRefresh($data);

        Log::info('Profile refresh finished', [
            ...$this->logContext($profile),
            'outcome' => $outcome->value,
            'likes' => $data->likes,
            'revision' => $data->revision,
            'peak_memory_mb' => round(memory_get_peak_usage(true) / 1048576, 1),
        ]);
    }

    /**
     * Runs when the job gives up. Without this the scheduler would queue a
     * failing profile again every minute.
     */
    public function failed(?Throwable $exception): void
    {
        Profile::whereKey($this->profileId)->due()->update([
            'next_refresh_at' => now()->addHours(self::RETRY_FAILED_PROFILE_AFTER_HOURS),
        ]);
    }

    private function describe(Throwable $exception): string
    {
        return match (true) {
            $exception instanceof RequestException => "HTTP {$exception->response->status()}",
            $exception instanceof ConnectionException => 'Timeout or connection error',
            default => $exception->getMessage(),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function logContext(Profile $profile): array
    {
        return [
            'account_id' => $profile->account_id,
            'profile_id' => $profile->id,
            'username' => $profile->username,
            'job_id' => $this->job?->uuid(),
            'attempt' => $this->attempts(),
        ];
    }
}
