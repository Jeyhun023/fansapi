<?php

namespace App\Console\Commands;

use App\Jobs\RefreshProfile;
use App\Models\Profile;
use Illuminate\Console\Command;

class RefreshDueProfiles extends Command
{
    protected $signature = 'profiles:refresh-due';

    protected $description = 'Queue a refresh for every due profile that has none pending';

    public function handle(): int
    {
        Profile::query()->due()->select('id')->lazyById(1000)
            ->each(fn (Profile $profile) => RefreshProfile::dispatch($profile->id));

        return self::SUCCESS;
    }
}
