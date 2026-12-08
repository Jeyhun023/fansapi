<?php

namespace Tests\Feature;

use App\Jobs\RefreshProfile;
use App\Models\Profile;
use App\Models\RefreshAttempt;
use App\Services\OnlyFans\AccountThrottle;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

/**
 * Runs jobs through a real Redis queue and the real queue worker.
 */
class QueueBehaviourTest extends TestCase
{
    use RefreshDatabase;

    private Profile $busy;

    private Profile $healthy;

    /** @var list<string> Usernames requested from the upstream, in order */
    private array $calls = [];

    private bool $busyAccountIsRateLimited = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('14', (string) config('database.redis.default.database'), 'Refusing to flush a real Redis database.');
        Redis::connection()->flushdb();

        $this->freezeSecond();
        $this->busy = Profile::track('busy-1', 'busy');
        $this->healthy = Profile::track('healthy-1', 'healthy');
    }

    #[TestWith([429, 'rate_limited'])]
    #[TestWith([500, 'temporary'])]
    #[TestWith([503, 'temporary'])]
    public function test_recoverable_failures_go_back_to_the_queue(int $status, string $outcome): void
    {
        Http::fake(['*' => Http::response('', $status)]);

        $this->push($this->busy);
        $this->work();

        $this->assertSame(1, $this->delayedJobs());
        $this->assertDatabaseCount('failed_jobs', 0);
        $this->assertSame([$outcome], RefreshAttempt::pluck('outcome')->all());
    }

    #[TestWith([400, '', 'permanent'])]
    #[TestWith([404, '', 'permanent'])]
    #[TestWith([200, '{"revision":11}', 'invalid'])]
    public function test_other_failures_are_not_retried(int $status, string $body, string $outcome): void
    {
        Http::fake(['*' => Http::response($body, $status)]);

        $this->push($this->busy);
        $this->work();

        $this->assertSame(0, $this->delayedJobs());
        $this->assertDatabaseCount('failed_jobs', 1);
        $this->assertSame([$outcome], RefreshAttempt::pluck('outcome')->all());
        $this->assertEquals(now()->addHour(), $this->busy->refresh()->next_refresh_at);

        $failedJob = json_encode(DB::table('failed_jobs')->first());
        $this->assertStringContainsString('RefreshProfile', $failedJob);
        $this->assertStringNotContainsString(config('onlyfans.signing.static_key'), $failedJob);
        $this->assertStringNotContainsString(config('onlyfans.signing.app_token'), $failedJob);
        $this->assertStringNotContainsString(config('onlyfans.signing.suffix'), $failedJob);
    }

    #[TestWith(['cURL error 7: Failed to connect', 'temporary', 5])]
    #[TestWith(['cURL error 28: Operation timed out', 'timeout', 3])]
    public function test_retries_are_limited_and_a_timeout_gets_fewer(string $error, string $outcome, int $calls): void
    {
        Http::fake(['*' => Http::failedConnection($error)]);
        $this->push($this->busy);

        for ($i = 0; $i < 8; $i++) {
            $this->work();
            $this->travel(5)->minutes();
        }

        $this->assertSame(array_fill(0, $calls, $outcome), RefreshAttempt::pluck('outcome')->all());
        $this->assertSame(range(1, $calls), RefreshAttempt::orderBy('id')->pluck('number')->all());
        $this->assertSame(0, $this->delayedJobs());
        $this->assertDatabaseCount('failed_jobs', 1);
    }

    public function test_a_timeout_waits_longer_than_a_server_error(): void
    {
        Http::fakeSequence()
            ->pushStatus(500)
            ->pushFailedConnection('cURL error 28: Operation timed out')
            ->push($this->fixture('new-format'));
        $this->push($this->busy, $this->healthy);
        $this->work(2);

        // Only the server error (5 to 10 seconds) is due, not the timeout (30 to 60 seconds).
        $this->travel(11)->seconds();
        $this->work(2);

        $this->assertSame(['temporary', 'timeout', 'updated'], RefreshAttempt::orderBy('id')->pluck('outcome')->all());
        $this->assertSame(1, $this->delayedJobs());
    }

    public function test_log_lines_and_horizon_identify_the_account_profile_and_job(): void
    {
        $context = [];
        Http::fake(function () use (&$context) {
            $context[] = Context::all();

            return Http::response($this->fixture('new-format'));
        });
        $this->push($this->busy, $this->healthy);
        $this->work(2);

        $this->assertSame([$this->busy->id, $this->healthy->id], array_column($context, 'profile_id'));
        $this->assertSame([$this->busy->account_id, $this->healthy->account_id], array_column($context, 'account_id'));
        $this->assertSame(RefreshAttempt::orderBy('id')->pluck('job_id')->all(), array_column($context, 'job_id'));
        $this->assertSame(
            ["account:{$this->busy->account_id}", "profile:{$this->busy->id}"],
            (new RefreshProfile($this->busy))->tags(),
        );
    }

    public function test_a_rate_limit_pauses_only_its_own_account(): void
    {
        $this->fakeUpstream();
        $this->busyAccountIsRateLimited = true;

        $this->push($this->busy, Profile::track('busy-2', 'busy'), Profile::track('busy-3', 'busy'), $this->healthy);
        $this->work(4);

        $this->assertSame(['busy-1', 'healthy-1'], $this->calls, 'Paused jobs must not call the upstream.');
        $this->assertSame(3, $this->delayedJobs());
        $this->assertSame(121_000, $this->healthy->refresh()->likes);
    }

    public function test_a_paused_account_recovers_when_the_rate_limit_clears(): void
    {
        $this->fakeUpstream();
        $this->busyAccountIsRateLimited = true;
        $this->push($this->busy, Profile::track('busy-2', 'busy'));
        $this->work(2);

        $this->busyAccountIsRateLimited = false;
        $this->travel(1)->minutes();
        $this->work(2);

        $this->assertSame(['busy-1', 'busy-1', 'busy-2'], collect($this->calls)->sort()->values()->all());
        $this->assertSame([121_000, 121_000], Profile::where('username', 'like', 'busy-%')->pluck('likes')->all());
        $this->assertSame(0, $this->delayedJobs());
    }

    public function test_pause_is_randomized_and_respects_retry_after(): void
    {
        $throttle = new AccountThrottle;

        $pauses = collect(range(1, 50))->map(fn (int $account) => $throttle->pause($account, null));
        $this->assertGreaterThanOrEqual(15, $pauses->min());
        $this->assertLessThanOrEqual(30, $pauses->max());
        $this->assertGreaterThan(1, $pauses->unique()->count());

        $withRetryAfter = $throttle->pause(100, 120);
        $this->assertGreaterThanOrEqual(120, $withRetryAfter);
        $this->assertLessThanOrEqual(125, $withRetryAfter);
    }

    public function test_an_account_cannot_use_more_than_its_share_of_workers(): void
    {
        $this->fakeUpstream();
        Sleep::fake(syncWithCarbon: true);
        $this->push($this->busy, $this->healthy);

        $this->whileBusyAccountUsesItsShare(fn () => $this->work(2));

        $this->assertSame(['healthy-1'], $this->calls);
        $this->assertSame(1, $this->delayedJobs());
    }

    public function test_jobs_of_a_failing_account_do_not_hold_a_worker_while_they_wait(): void
    {
        $this->fakeUpstream();
        Sleep::fake(syncWithCarbon: true);
        (new AccountThrottle)->recordFailure($this->busy->account_id);
        $this->push($this->busy);

        $this->whileBusyAccountUsesItsShare(fn () => $this->work());

        Sleep::assertNeverSlept();
        $this->assertSame(1, $this->delayedJobs());
    }

    public function test_a_working_account_waits_briefly_for_a_free_slot(): void
    {
        $this->fakeUpstream();
        Sleep::fake(syncWithCarbon: true);
        Sleep::whenFakingSleep(fn () => $this->freeSlotsOfBusyAccount());
        $this->push($this->busy);

        $this->whileBusyAccountUsesItsShare(fn () => $this->work());

        $this->assertSame(['busy-1'], $this->calls);
        $this->assertSame(0, $this->delayedJobs());
    }

    public function test_a_job_does_not_call_the_upstream_if_the_account_was_paused_while_it_waited(): void
    {
        $this->fakeUpstream();
        Sleep::fake(syncWithCarbon: true);
        Sleep::whenFakingSleep(function () {
            (new AccountThrottle)->pause($this->busy->account_id, null);
            $this->freeSlotsOfBusyAccount();
        });
        $this->push($this->busy);

        $this->whileBusyAccountUsesItsShare(fn () => $this->work());

        $this->assertSame([], $this->calls);
        $this->assertSame(1, $this->delayedJobs());
    }

    public function test_replaying_a_job_after_its_database_write_is_harmless(): void
    {
        Http::fake(['*' => Http::response($this->fixture('new-format'))]);
        $this->push($this->busy);

        // First delivery: the data is saved, then the worker "dies" before it
        // can remove the job from Redis.
        $this->runWithoutAcknowledging(Queue::connection('redis')->pop());
        $saved = $this->busy->refresh()->only(['likes', 'revision', 'data']);
        $this->assertSame(121_000, $saved['likes']);

        // Until retry_after (90s) has passed, no other worker can get the job.
        $this->travel(89)->seconds();
        $this->work();
        $this->assertSame(1, RefreshAttempt::count());

        $this->travel(2)->seconds();
        $this->work();

        $this->assertSame(['updated', 'unchanged'], RefreshAttempt::orderBy('id')->pluck('outcome')->all());
        $this->assertSame(1, RefreshAttempt::distinct()->count('job_id'));
        $this->assertSame($saved, $this->busy->refresh()->only(['likes', 'revision', 'data']));
        $this->assertSame(0, Queue::connection('redis')->size());
        $this->assertDatabaseCount('failed_jobs', 0);
    }

    public function test_timeouts_are_ordered_so_a_running_job_is_not_delivered_twice(): void
    {
        $http = config('onlyfans.connect_timeout') + config('onlyfans.timeout');
        $this->push($this->busy);
        $job = Queue::connection('redis')->pop()->timeout();
        $worker = config('horizon.defaults.refresh.timeout');
        $retryAfter = config('queue.connections.redis.retry_after');

        $this->assertLessThan($job, $http);
        $this->assertLessThan($worker, $job);
        $this->assertLessThan($retryAfter, $worker);
    }

    private function push(Profile ...$profiles): void
    {
        foreach ($profiles as $profile) {
            RefreshProfile::dispatch($profile)->onConnection('redis');
        }
    }

    private function work(int $jobs = 1): void
    {
        for ($i = 0; $i < $jobs; $i++) {
            Artisan::call('queue:work', ['connection' => 'redis', '--once' => true, '--sleep' => 0, '--tries' => 1]);
        }
    }

    /**
     * Two other workers are in the middle of requests for the busy account.
     */
    private function whileBusyAccountUsesItsShare(callable $callback): void
    {
        $occupySlot = fn (callable $callback) => Redis::funnel("account:{$this->busy->account_id}:requests")
            ->limit(2)->releaseAfter(40)->block(0)->then($callback);

        $occupySlot(fn () => $occupySlot($callback));
    }

    private function freeSlotsOfBusyAccount(): void
    {
        Redis::del("account:{$this->busy->account_id}:requests1", "account:{$this->busy->account_id}:requests2");
    }

    private function runWithoutAcknowledging(Job $delivery): void
    {
        $job = unserialize($delivery->payload()['data']['command']);
        $job->setJob($delivery);

        $this->app->call([$job, 'handle']);
    }

    private function delayedJobs(): int
    {
        return Queue::connection('redis')->delayedSize();
    }

    private function fakeUpstream(): void
    {
        Http::fake(function (Request $request) {
            $this->calls[] = $username = basename($request->url());

            return $this->busyAccountIsRateLimited && str_starts_with($username, 'busy')
                ? Http::response('', 429)
                : Http::response($this->fixture('new-format'));
        });
    }
}
