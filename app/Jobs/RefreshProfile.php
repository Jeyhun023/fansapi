<?php

namespace App\Jobs;

use App\Jobs\Middleware\LimitAccount;
use App\Models\Profile;
use App\Models\RefreshAttempt;
use App\OnlyFans\AccountThrottle;
use App\OnlyFans\Backoff;
use App\OnlyFans\FailureType;
use App\OnlyFans\InvalidProfileResponse;
use App\OnlyFans\OnlyFansClient;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Only one job per profile can be pending. That saves work, but correctness
 * does not depend on it: Profile::applyRefresh() is safe to run twice.
 */
class RefreshProfile implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    private const RETRY_WINDOW_HOURS = 2;

    private const RETRY_FAILED_PROFILE_AFTER_HOURS = 1;

    /** HTTP timeout (10s) < this < worker timeout (60s) < Redis retry_after (90s). */
    public int $timeout = 30;

    /** For unexpected errors, such as a lost database connection. */
    public int $maxExceptions = 3;

    public int $backoff = 10;

    /** Longer than the retry window, so a waiting job keeps its pending lock. */
    public int $uniqueFor = 9000;

    public readonly int $profileId;

    public readonly int $accountId;

    public function __construct(Profile $profile)
    {
        $this->profileId = $profile->id;
        $this->accountId = $profile->account_id;
    }

    public function uniqueId(): string
    {
        return (string) $this->profileId;
    }

    /**
     * Waiting for a paused account also counts as a Laravel attempt, so the
     * queue limits retries by time. Upstream calls are limited in handle().
     */
    public function retryUntil(): DateTimeInterface
    {
        return now()->addHours(self::RETRY_WINDOW_HOURS);
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [app(LimitAccount::class)];
    }

    public function handle(OnlyFansClient $client, AccountThrottle $throttle): void
    {
        $profile = Profile::findOrFail($this->profileId);
        $attempt = RefreshAttempt::start($profile, $this->jobId());

        // Only possible when earlier attempts died without an outcome.
        if ($attempt->number > config('onlyfans.retry.max_calls')) {
            $attempt->finish('abandoned');
            $this->fail(new RuntimeException('Too many attempts ended without a result.'));

            return;
        }

        $profile->update(['last_attempt_at' => now()]);

        try {
            $data = $client->profile($profile->username);
        } catch (RequestException|ConnectionException|InvalidProfileResponse $exception) {
            $this->handleFailure($exception, $profile, $attempt, $throttle);

            return;
        }

        $outcome = $profile->applyRefresh($data);
        $attempt->finish($outcome->value);
        $throttle->recordSuccess($this->accountId);

        Log::info('Profile refresh finished', [
            ...$this->logContext(),
            'username' => $profile->username,
            'call' => $attempt->number,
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
        $profile = Profile::find($this->profileId);

        if ($exception instanceof MaxAttemptsExceededException) {
            $profile?->recordFailure('Retry window ended');
        }

        Profile::whereKey($this->profileId)->due()->update([
            'next_refresh_at' => now()->addHours(self::RETRY_FAILED_PROFILE_AFTER_HOURS),
        ]);

        Log::error('Profile refresh gave up', [...$this->logContext(), 'reason' => $profile?->last_failure_reason]);
    }

    /**
     * @return array<string, mixed>
     */
    public function logContext(): array
    {
        return [
            'account_id' => $this->accountId,
            'profile_id' => $this->profileId,
            'job_id' => $this->job ? $this->jobId() : null,
            'queue_attempt' => $this->attempts(),
        ];
    }

    private function handleFailure(
        RequestException|ConnectionException|InvalidProfileResponse $exception,
        Profile $profile,
        RefreshAttempt $attempt,
        AccountThrottle $throttle,
    ): void {
        $type = FailureType::of($exception);
        $reason = match (true) {
            $exception instanceof RequestException => "HTTP {$exception->response->status()}",
            $exception instanceof ConnectionException => 'Timeout or connection error',
            default => $exception->getMessage(),
        };

        $profile->recordFailure($reason);
        $attempt->finish($type->value, $reason);

        if ($type === FailureType::RateLimited || $type === FailureType::Temporary) {
            $throttle->recordFailure($this->accountId);
        }

        $retryIn = match ($type) {
            FailureType::RateLimited => $throttle->pause($this->accountId, $this->retryAfter($exception)) + random_int(0, 5),
            FailureType::Temporary => Backoff::seconds($attempt->number, config('onlyfans.retry.temporary_base')),
            FailureType::Invalid, FailureType::Permanent => null,
        };

        if ($attempt->number >= config('onlyfans.retry.max_calls')) {
            $retryIn = null;
        }

        Log::warning('Profile refresh failed', [
            ...$this->logContext(),
            'username' => $profile->username,
            'call' => $attempt->number,
            'type' => $type->value,
            'reason' => $reason,
            'retry_in' => $retryIn,
        ]);

        $retryIn === null ? $this->fail($exception) : $this->release($retryIn);
    }

    /**
     * Retry-After is either a number of seconds or a date. Often it is missing.
     */
    private function retryAfter(RequestException $exception): ?int
    {
        $header = $exception->response->header('Retry-After');

        if (ctype_digit($header)) {
            return (int) $header;
        }

        $date = $header === '' ? false : strtotime($header);

        return $date === false ? null : max(0, $date - now()->getTimestamp());
    }

    private function jobId(): string
    {
        return $this->job->uuid() ?? $this->job->getJobId();
    }
}
