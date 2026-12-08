<?php

namespace Tests\Feature;

use App\Jobs\RefreshProfile;
use App\Models\Profile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class RefreshScheduleTest extends TestCase
{
    use RefreshDatabase;

    #[TestWith([99_999, 72])]
    #[TestWith([100_000, 72])]
    #[TestWith([100_001, 24])]
    public function test_next_refresh_depends_on_likes(int $likes, int $hours): void
    {
        $this->freezeSecond();
        Http::fake(['*' => Http::response(['likes' => $likes, 'revision' => 1])]);
        $profile = Profile::track('creator');

        RefreshProfile::dispatchSync($profile->id);

        $this->assertEquals(now()->addHours($hours), $profile->refresh()->next_refresh_at);
    }

    public function test_only_due_profiles_are_queued(): void
    {
        Queue::fake();
        $new = Profile::track('new');
        $due = Profile::track('due');
        $due->update(['next_refresh_at' => now()->subMinute()]);
        Profile::track('fresh')->update(['next_refresh_at' => now()->addHour()]);

        $this->artisan('profiles:refresh-due');

        $this->assertEqualsCanonicalizing(
            [$new->id, $due->id],
            Queue::pushed(RefreshProfile::class)->pluck('profileId')->all(),
        );
    }

    public function test_a_profile_with_a_pending_job_is_not_queued_again(): void
    {
        Queue::fake();
        Profile::track('creator');

        $this->artisan('profiles:refresh-due');
        $this->artisan('profiles:refresh-due');

        Queue::assertPushed(RefreshProfile::class, 1);
    }

    public function test_a_failed_profile_waits_before_it_is_queued_again(): void
    {
        $this->freezeSecond();
        $profile = Profile::track('creator');

        (new RefreshProfile($profile->id))->failed(null);

        $this->assertEquals(now()->addHour(), $profile->refresh()->next_refresh_at);
    }
}
