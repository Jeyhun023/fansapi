<?php

namespace App\Console\Commands;

use App\Jobs\RefreshProfile;
use App\Models\Profile;
use Illuminate\Console\Command;

class FetchProfile extends Command
{
    protected $signature = 'profile:fetch {username} {--sync : Fetch now instead of using the queue}';

    protected $description = 'Fetch an OnlyFans profile and store it';

    public function handle(): int
    {
        $profile = Profile::track($this->argument('username'));

        if (! $this->option('sync')) {
            RefreshProfile::dispatch($profile->id);
            $this->info("Queued {$profile->username}.");

            return self::SUCCESS;
        }

        RefreshProfile::dispatchSync($profile->id);
        $profile->refresh();

        $this->table(['Field', 'Value'], [
            ['OnlyFans ID', $profile->onlyfans_id],
            ['Name', $profile->name],
            ['Likes', number_format($profile->likes)],
            ['Posts / photos / videos', implode(' / ', [$profile->data['postsCount'], $profile->data['photosCount'], $profile->data['videosCount']])],
            ['Fields stored', count($profile->data)],
            ['Peak memory', round(memory_get_peak_usage(true) / 1048576, 1).' MB'],
        ]);

        return self::SUCCESS;
    }
}
