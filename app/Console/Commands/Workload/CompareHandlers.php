<?php

namespace App\Console\Commands\Workload;

use App\Jobs\RefreshProfile;
use App\Models\Profile;
use App\Workload\BrokenRefreshProfile;
use App\Workload\Workload;
use Illuminate\Console\Command;

class CompareHandlers extends Command
{
    protected $signature = 'workload:compare';

    protected $description = 'Run the same two-account workload on the broken and the fixed handler';

    public function handle(): int
    {
        $this->line(sprintf(
            'Workload: %d "busy" jobs, then %d "healthy" jobs, 4 workers. "busy" is rate limited for the first %d seconds.',
            Workload::BUSY_PROFILES, Workload::HEALTHY_PROFILES, Workload::RATE_LIMIT_SECONDS,
        ));

        $broken = $this->measure(BrokenRefreshProfile::class);
        $fixed = $this->measure(RefreshProfile::class, trace: 'busy-1');

        $this->table(
            ['', 'Broken handler', 'Fixed handler'],
            array_map(fn (string $label) => [$label, $broken[$label], $fixed[$label]], array_keys($broken)),
        );

        return self::SUCCESS;
    }

    /**
     * @param  class-string  $job
     * @return array<string, string>
     */
    private function measure(string $job, ?string $trace = null): array
    {
        $this->line('Running '.class_basename($job).' ...');

        $workload = new Workload;
        $workload->start();
        $workload->createProfiles('busy', Workload::BUSY_PROFILES);
        $workload->createProfiles('healthy', Workload::HEALTHY_PROFILES);
        $profiles = Profile::with('account')->orderBy('id')->get();
        $accounts = $profiles->pluck('account.name', 'id')->all();

        $workload->resetUpstream(Workload::RATE_LIMIT_SECONDS);
        $startedAt = microtime(true);
        $profiles->each(fn (Profile $profile) => $job::dispatch($profile));

        $oldest = ['busy' => 0.0, 'healthy' => 0.0];
        $finishedAt = [];

        $workload->waitFor(180, function () use ($workload, $accounts, $startedAt, &$oldest, &$finishedAt) {
            foreach ($workload->oldestWaitingJobs($accounts) as $account => $age) {
                $oldest[$account] = max($oldest[$account], $age);
            }

            $unfinished = Profile::where('last_success_at', '<', now()->subHour())->pluck('id')
                ->map(fn (int $id) => $accounts[$id])->unique();

            foreach (array_diff(['busy', 'healthy'], $unfinished->all(), array_keys($finishedAt)) as $account) {
                $finishedAt[$account] = microtime(true) - $startedAt;
            }

            return $workload->queueIsEmpty();
        });

        $calls = $workload->upstreamCalls();
        $workload->stop();

        if ($trace !== null) {
            $this->printTrace($workload, $trace);
        }

        $stored = Profile::orderBy('id')->get();
        $reported = $stored->filter(fn (Profile $profile) => $profile->last_success_at->gt(now()->subHour()));
        $correct = $reported->filter(fn (Profile $profile) => $profile->likes === $this->expectedLikes($profile->username));
        $seconds = fn (?float $value) => $value === null ? 'never' : number_format($value, 1).'s';

        return [
            'Jobs' => (string) $stored->count(),
            'Reported as refreshed' => (string) $reported->count(),
            'Refreshed with correct data' => (string) $correct->count(),
            'Profiles with likes wiped to 0' => (string) $stored->where('likes', 0)->count(),
            'Upstream calls' => array_sum($calls).' ('.collect($calls)->sortKeys()->map(fn (int $count, string $type) => "{$type}: {$count}")->implode(', ').')',
            'Calls per correct refresh' => number_format(array_sum($calls) / max(1, $correct->count()), 2),
            'Oldest waiting job, healthy' => $seconds($oldest['healthy']),
            'Oldest waiting job, busy' => $seconds($oldest['busy']),
            'All healthy profiles reported after' => $seconds($finishedAt['healthy'] ?? null),
            'All busy profiles reported after' => $seconds($finishedAt['busy'] ?? null),
        ];
    }

    /**
     * What the upstream returns once it answers with HTTP 200.
     */
    private function expectedLikes(string $username): int
    {
        [$account, $number] = explode('-', $username);

        return $account === 'healthy' && $number % 2 ? 120_000 : 121_000;
    }

    private function printTrace(Workload $workload, string $username): void
    {
        $profile = Profile::firstWhere('username', $username);
        $this->newLine();
        $this->line("Log lines for {$username} (account {$profile->account_id}, profile {$profile->id}):");

        foreach ($workload->logs() as $line) {
            if (($line['context']['profile_id'] ?? null) === $profile->id) {
                $details = collect($line['context'])->only(['job_id', 'queue_attempt', 'call', 'reason', 'retry_in', 'outcome', 'likes'])
                    ->map(fn (mixed $value, string $key) => "{$key}={$value}")->implode(' ');
                $this->line('  '.substr($line['datetime'], 11, 12)." {$line['message']} {$details}");
            }
        }

        $this->newLine();
    }
}
