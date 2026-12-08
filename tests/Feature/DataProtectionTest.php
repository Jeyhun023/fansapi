<?php

namespace Tests\Feature;

use App\Jobs\BrokenRefreshProfile;
use App\Jobs\RefreshProfile;
use App\Models\Profile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;
use Throwable;

/**
 * What a refresh must do with good and bad upstream responses.
 *
 * Reproduce the incident by running these tests against the broken handler:
 * docker compose exec -e HANDLER=broken app php artisan test --filter=DataProtectionTest
 */
class DataProtectionTest extends TestCase
{
    use RefreshDatabase;

    private Profile $profile;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeSecond();

        $this->profile = Profile::track('creator');
        $this->profile->update([
            'likes' => 120_000,
            'revision' => 10,
            'last_success_at' => now()->subDay(),
        ]);
    }

    public function test_old_format_is_accepted(): void
    {
        Http::fake(['*' => Http::response($this->fixture('old-format'))]);

        $this->refreshProfile();

        $this->assertStored(likes: 120_000, countedAsSuccess: true);
    }

    public function test_new_format_is_accepted(): void
    {
        Http::fake(['*' => Http::response($this->fixture('new-format'))]);

        $this->refreshProfile();

        $this->assertStored(likes: 121_000, countedAsSuccess: true);
    }

    public function test_rate_limit_keeps_the_last_valid_data(): void
    {
        Http::fake(['*' => Http::response(['error' => 'Too many requests'], 429)]);

        $this->refreshProfile();

        $this->assertStored(likes: 120_000, countedAsSuccess: false);
    }

    public function test_empty_server_error_keeps_the_last_valid_data(): void
    {
        Http::fake(['*' => Http::response('', 500)]);

        $this->refreshProfile();

        $this->assertStored(likes: 120_000, countedAsSuccess: false);
    }

    public function test_older_response_arriving_last_does_not_overwrite_newer_data(): void
    {
        $this->profile->update(['likes' => 121_000, 'revision' => 11]);
        Http::fake(['*' => Http::response($this->fixture('old-format'))]);

        $this->refreshProfile();

        $this->assertStored(likes: 121_000, countedAsSuccess: false);
    }

    private function refreshProfile(): void
    {
        $job = getenv('HANDLER') === 'broken' ? BrokenRefreshProfile::class : RefreshProfile::class;

        try {
            $job::dispatchSync($this->profile->id);
        } catch (Throwable) {
            // A failed refresh may fail the job. What matters here is the stored data.
        }

        $this->profile->refresh();
    }

    private function assertStored(int $likes, bool $countedAsSuccess): void
    {
        $this->assertSame(
            ['likes' => $likes, 'counted as success' => $countedAsSuccess],
            ['likes' => $this->profile->likes, 'counted as success' => $this->profile->last_success_at->equalTo(now())],
        );
    }
}
