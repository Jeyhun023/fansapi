<?php

namespace App\Console\Commands\Workload;

use App\Jobs\RefreshProfile;
use App\Models\Profile;
use App\Models\RefreshAttempt;
use App\Workload\KillWorkerAfterSave;
use App\Workload\Workload;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Redis;

class CrashWorker extends Command
{
    protected $signature = 'workload:crash';

    protected $description = 'Kill a real Horizon worker after it saved a profile and before it confirmed the job';

    public function handle(): int
    {
        $workload = new Workload;
        $workload->start();
        $workload->createProfiles('healthy', 2);
        $workload->resetUpstream(0);
        $profile = Profile::firstWhere('username', 'healthy-2');

        KillWorkerAfterSave::arm();
        $startedAt = microtime(true);
        RefreshProfile::dispatch($profile);

        $workload->waitFor(30, fn () => $profile->refresh()->revision === 11);
        sleep(1);
        $this->report($startedAt, $profile, 'Worker killed after saving');

        $workload->waitFor(150, fn () => $workload->queueIsEmpty());
        $this->report($startedAt, $profile, 'Job delivered again and finished');

        $workload->stop();

        $this->table(
            ['Job', 'Call', 'Outcome', 'Started'],
            RefreshAttempt::orderBy('id')->get()->map(fn (RefreshAttempt $attempt) => [
                $attempt->job_id, $attempt->number, $attempt->outcome, $attempt->started_at->format('H:i:s.v'),
            ]),
        );

        return self::SUCCESS;
    }

    private function report(float $startedAt, Profile $profile, string $event): void
    {
        $profile->refresh();

        $this->line(sprintf(
            '%5.1fs  %s: likes=%d revision=%d, profiles=%d, unconfirmed jobs in Redis=%d',
            microtime(true) - $startedAt, $event, $profile->likes, $profile->revision,
            Profile::count(), Redis::zcard('queues:default:reserved'),
        ));
    }
}
