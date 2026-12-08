<?php

namespace App\Models;

use App\Enums\FailureType;
use App\Enums\RefreshOutcome;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;

class RefreshAttempt extends Model
{
    use MassPrunable;

    public $timestamps = false;

    protected $guarded = [];

    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public static function start(Profile $profile, string $jobId): self
    {
        return self::create([
            'account_id' => $profile->account_id,
            'profile_id' => $profile->id,
            'job_id' => $jobId,
            'number' => self::where('job_id', $jobId)->count() + 1,
            'started_at' => now(),
        ]);
    }

    public function finish(RefreshOutcome|FailureType $outcome, ?string $reason = null): void
    {
        $this->update(['outcome' => $outcome->value, 'reason' => $reason, 'finished_at' => now()]);
    }

    public function prunable(): Builder
    {
        return self::where('started_at', '<', now()->subWeek());
    }
}
