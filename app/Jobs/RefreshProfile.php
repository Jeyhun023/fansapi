<?php

namespace App\Jobs;

use App\Jobs\Middleware\LimitAccount;
use App\Models\Profile;
use App\Models\RefreshAttempt;
use App\OnlyFans\AccountThrottle;
use App\OnlyFans\FailureType;
use App\OnlyFans\InvalidProfileResponse;
use App\OnlyFans\OnlyFansClient;
use App\OnlyFans\RetryDelay;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Queue\Attributes\Backoff;
use Illuminate\Queue\Attributes\MaxExceptions;
use Illuminate\Queue\Attributes\RetryFor;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Attributes\UniqueFor;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Only one job per profile can be pending. That saves work, but correctness
 * does not depend on it: Profile::applyRefresh() is safe to run twice.
 *
 * - Timeout: HTTP timeout (10s) < this < worker timeout (60s) < Redis retry_after (90s).
 * - RetryFor: waiting for a paused account also counts as a Laravel attempt, so
 *   the queue limits retries by time. Upstream calls are limited in this class.
 * - UniqueFor: longer than RetryFor, so a waiting job keeps its pending lock.
 * - MaxExceptions and Backoff: for unexpected errors, such as a lost database connection.
 */
#[Timeout(30)]
#[RetryFor(hours: 2)]
#[UniqueFor(9000)]
#[MaxExceptions(3)]
#[Backoff(10)]
class RefreshProfile implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    private const RETRY_FAILED_PROFILE_AFTER_HOURS = 1;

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
     * Makes the jobs of an account or profile easy to find in Horizon.
     *
     * @return list<string>
     */
    public function tags(): array
    {
        return ["account:{$this->accountId}", "profile:{$this->profileId}"];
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
            $this->fail(new MaxAttemptsExceededException('Too many attempts ended without a result.'));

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
            'username' => $profile->username,
            'call' => $attempt->number,
            'outcome' => $outcome->value,
            'likes' => $data->likes,
            'revision' => $data->revision,
            'peak_memory_mb' => round(memory_get_peak_usage(true) / 1048576, 1),
        ]);
    }

    /**
     * Runs when the job gives up.
     */
    public function failed(?Throwable $exception): void
    {
        $this->shareLogContext();

        $reason = match (true) {
            // handleFailure() has already recorded these.
            $exception instanceof RequestException,
            $exception instanceof ConnectionException,
            $exception instanceof InvalidProfileResponse => null,
            $exception instanceof MaxAttemptsExceededException => 'Retry limit reached',
            // Only the type: the message could contain data that does not belong here.
            default => 'Unexpected error: '.($exception ? class_basename($exception) : 'unknown'),
        };

        $profile = Profile::find($this->profileId);

        if ($reason !== null) {
            $profile?->recordFailure($reason);
        }

        // Without this the scheduler would queue a failing profile again every minute.
        Profile::whereKey($this->profileId)->due()->update([
            'next_refresh_at' => now()->addHours(self::RETRY_FAILED_PROFILE_AFTER_HOURS),
        ]);

        Log::error('Profile refresh gave up', ['reason' => $profile?->last_failure_reason]);
    }

    /**
     * Adds these values to every log line of this job. Laravel clears them
     * before the worker starts its next job.
     */
    public function shareLogContext(): void
    {
        Context::add([
            'account_id' => $this->accountId,
            'profile_id' => $this->profileId,
            'job_id' => $this->job ? $this->jobId() : null,
            'queue_attempt' => $this->attempts(),
        ]);
    }

    private function handleFailure(
        RequestException|ConnectionException|InvalidProfileResponse $exception,
        Profile $profile,
        RefreshAttempt $attempt,
        AccountThrottle $throttle,
    ): void {
        $type = FailureType::of($exception);
        $reason = $this->describe($exception, $type);

        $profile->recordFailure($reason);
        $attempt->finish($type->value, $reason);

        $retryIn = match ($type) {
            FailureType::RateLimited => $throttle->pause($this->accountId, $this->retryAfter($exception)) + random_int(0, 5),
            FailureType::Timeout => RetryDelay::seconds($attempt->number, config('onlyfans.retry.timeout_base')),
            FailureType::Temporary => RetryDelay::seconds($attempt->number, config('onlyfans.retry.temporary_base')),
            FailureType::Invalid, FailureType::Permanent => null,
        };

        if ($retryIn !== null) {
            $throttle->recordFailure($this->accountId);
        }

        if ($attempt->number >= $type->maxCalls()) {
            $retryIn = null;
        }

        Log::warning('Profile refresh failed', [
            'username' => $profile->username,
            'call' => $attempt->number,
            'type' => $type->value,
            'reason' => $reason,
            'retry_in' => $retryIn,
        ]);

        $retryIn === null ? $this->fail($exception) : $this->release($retryIn);
    }

    private function describe(RequestException|ConnectionException|InvalidProfileResponse $exception, FailureType $type): string
    {
        if ($exception instanceof InvalidProfileResponse) {
            return $exception->getMessage();
        }

        if ($exception instanceof ConnectionException) {
            return $type === FailureType::Timeout ? 'Timeout' : 'Connection error';
        }

        $status = $exception->response->status();

        return $status === 400
            ? 'HTTP 400: the signing values may be outdated, see docs/signing.md'
            : "HTTP {$status}";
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
