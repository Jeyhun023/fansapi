<?php

namespace App\Workload;

use App\Models\Account;
use App\Models\Profile;
use Illuminate\Contracts\Process\InvokedProcess;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Laravel\Horizon\Contracts\SupervisorRepository;
use RuntimeException;

/**
 * The repeatable two-account workload: a real Horizon process, a real Redis
 * queue and a mock upstream.
 */
final class Workload
{
    public const BUSY_PROFILES = 40;

    public const HEALTHY_PROFILES = 20;

    public const RATE_LIMIT_SECONDS = 10;

    private InvokedProcess $horizon;

    public function start(): void
    {
        if (! config('workload.enabled') || DB::connection()->getDatabaseName() !== 'fansapi_workload') {
            throw new RuntimeException('Run this with: docker compose run --rm workload');
        }

        Artisan::call('migrate:fresh', ['--force' => true]);
        Redis::connection('default')->flushdb();
        Redis::connection('cache')->flushdb();

        $this->horizon = Process::forever()->start('exec php artisan horizon');
        $this->waitFor(60, fn () => collect(app(SupervisorRepository::class)->all())
            ->sum(fn (object $supervisor) => array_sum((array) $supervisor->processes)) === 4);
    }

    public function stop(): void
    {
        $this->horizon->signal(SIGTERM);
        $this->horizon->wait();
    }

    /**
     * Every profile starts with valid data from yesterday.
     */
    public function createProfiles(string $account, int $count): void
    {
        $accountId = Account::create(['name' => $account])->id;

        foreach (range(1, $count) as $number) {
            Profile::create([
                'account_id' => $accountId,
                'username' => "{$account}-{$number}",
                'likes' => 120_000,
                'revision' => 10,
                'last_success_at' => now()->subDay(),
            ]);
        }
    }

    public function resetUpstream(int $rateLimitSeconds): void
    {
        $this->waitFor(30, fn () => rescue(fn () => Http::get(config('onlyfans.base_url').'/reset', [
            'rate_limit_seconds' => $rateLimitSeconds,
        ])->ok(), false, report: false));
    }

    /**
     * Calls counted by the upstream itself, such as ['busy 429' => 3].
     *
     * @return array<string, int>
     */
    public function upstreamCalls(): array
    {
        return Http::get(config('onlyfans.base_url').'/calls')->json();
    }

    /**
     * Age in seconds of the oldest job per account that is ready or delayed.
     *
     * @param  array<int, string>  $accountsByProfile
     * @return array<string, float>
     */
    public function oldestWaitingJobs(array $accountsByProfile): array
    {
        $waiting = [
            ...Redis::lrange('queues:default', 0, -1),
            ...Redis::zrange('queues:default:delayed', 0, -1),
        ];

        $ages = [];
        foreach ($waiting as $payload) {
            $payload = json_decode($payload, true);
            $account = $accountsByProfile[unserialize($payload['data']['command'])->profileId];
            $ages[$account] = max($ages[$account] ?? 0, microtime(true) - (float) $payload['pushedAt']);
        }

        return $ages;
    }

    public function queueIsEmpty(): bool
    {
        return Queue::connection('redis')->size() === 0;
    }

    /**
     * The JSON log lines the workers wrote.
     *
     * @return list<array<string, mixed>>
     */
    public function logs(): array
    {
        return collect(explode("\n", $this->horizon->output()."\n".$this->horizon->errorOutput()))
            ->map(fn (string $line) => json_decode(trim($line), true))
            ->filter(fn (mixed $line) => is_array($line) && isset($line['message'], $line['datetime']))
            ->map(fn (array $line) => [...$line, 'context' => [...$line['extra'], ...$line['context']]])
            ->sortBy('datetime')
            ->values()
            ->all();
    }

    public function waitFor(int $seconds, callable $condition, int $intervalMs = 100): void
    {
        $deadline = microtime(true) + $seconds;

        while (! $condition()) {
            if (microtime(true) > $deadline) {
                throw new RuntimeException("Gave up waiting after {$seconds} seconds.");
            }

            usleep($intervalMs * 1000);
        }
    }
}
