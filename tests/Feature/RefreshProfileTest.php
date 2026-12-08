<?php

namespace Tests\Feature;

use App\Data\ProfileData;
use App\Enums\RefreshOutcome;
use App\Jobs\RefreshProfile;
use App\Models\Account;
use App\Models\Profile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class RefreshProfileTest extends TestCase
{
    use RefreshDatabase;

    private Profile $profile;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeSecond();

        $this->profile = Profile::factory()->withValidData()->create(['username' => 'creator']);
    }

    public static function invalidBodies(): array
    {
        return [
            'missing likes, old format' => ['{"revision":11}'],
            'missing likes, new format' => ['{"profile":{},"revision":11}'],
            'null likes' => ['{"likes":null,"revision":11}'],
            'negative likes' => ['{"likes":-1,"revision":11}'],
            'text likes' => ['{"likes":"many","revision":11}'],
            'fractional likes' => ['{"profile":{"likes":1.5},"revision":11}'],
            'missing revision' => ['{"likes":121000}'],
            'not JSON' => ['<html>Maintenance</html>'],
            'empty body' => [''],
        ];
    }

    #[DataProvider('invalidBodies')]
    public function test_invalid_response_changes_only_the_failure_details(string $body): void
    {
        Http::fake(['*' => Http::response($body)]);

        RefreshProfile::dispatchSync($this->profile);

        $this->profile->refresh();
        $this->assertSame(120_000, $this->profile->likes);
        $this->assertSame(10, $this->profile->revision);
        $this->assertEquals(now()->subDay(), $this->profile->last_success_at);
        $this->assertEquals(now(), $this->profile->last_attempt_at);
        $this->assertEquals(now(), $this->profile->last_failure_at);
        $this->assertNotEmpty($this->profile->last_failure_reason);
    }

    public function test_explicit_zero_is_valid(): void
    {
        Http::fake(['*' => Http::response('{"profile":{"likes":0},"revision":11}')]);

        RefreshProfile::dispatchSync($this->profile);

        $this->assertSame(0, $this->profile->refresh()->likes);
        $this->assertEquals(now(), $this->profile->last_success_at);
    }

    public function test_failure_reason_is_recorded_for_each_kind_of_failed_request(): void
    {
        Http::fakeSequence()
            ->pushStatus(429)
            ->pushStatus(500)
            ->pushFailedConnection('cURL error 28: Operation timed out')
            ->pushFailedConnection('cURL error 7: Failed to connect');

        foreach (['HTTP 429', 'HTTP 500', 'Timeout', 'Connection error'] as $reason) {
            RefreshProfile::dispatchSync($this->profile);
            $this->travel(1)->hours(); // Past the pause a 429 causes

            $this->assertSame($reason, $this->profile->refresh()->last_failure_reason);
        }

        $this->assertSame(120_000, $this->profile->likes);
    }

    public function test_a_rejected_signature_is_recognizable(): void
    {
        Http::fake(['*' => Http::response('', 400)]);

        RefreshProfile::dispatchSync($this->profile);

        $this->assertStringContainsString('signing values', $this->profile->refresh()->last_failure_reason);
    }

    public function test_an_unexpected_error_is_recorded_without_its_message(): void
    {
        (new RefreshProfile($this->profile))->failed(new RuntimeException('password=secret'));

        $this->assertSame('Unexpected error: RuntimeException', $this->profile->refresh()->last_failure_reason);
        $this->assertEquals(now(), $this->profile->last_failure_at);
        $this->assertSame(120_000, $this->profile->likes);
    }

    public function test_running_the_same_refresh_twice_is_harmless(): void
    {
        Http::fake(['*' => Http::response($this->fixture('new-format'))]);

        RefreshProfile::dispatchSync($this->profile);
        $first = $this->profile->refresh()->only(['likes', 'revision', 'data']);
        RefreshProfile::dispatchSync($this->profile);

        $this->assertSame($first, $this->profile->refresh()->only(['likes', 'revision', 'data']));
        $this->assertSame(121_000, $this->profile->likes);
        $this->assertSame(1, Profile::count());
    }

    public function test_the_database_decides_when_two_workers_hold_the_same_old_copy(): void
    {
        $workerA = Profile::find($this->profile->id);
        $workerB = Profile::find($this->profile->id);

        $newer = ProfileData::fromResponse(['profile' => ['likes' => 122_000], 'revision' => 12], 'creator', 0);
        $older = ProfileData::fromResponse(['profile' => ['likes' => 121_000], 'revision' => 11], 'creator', 0);

        $this->assertSame(RefreshOutcome::Updated, $workerA->applyRefresh($newer));
        $this->assertSame(RefreshOutcome::Stale, $workerB->applyRefresh($older));
        $this->assertSame(RefreshOutcome::Unchanged, $workerB->applyRefresh($newer));

        $this->assertSame(122_000, $this->profile->refresh()->likes);
        $this->assertSame(12, $this->profile->revision);
    }

    /**
     * The broken handler saved 0 but left the revision as it was, so the same
     * revision from the upstream looks unchanged. The repair has to clear it.
     */
    public function test_a_wiped_profile_is_repaired_once_its_revision_is_cleared(): void
    {
        Http::fake(['*' => Http::response($this->fixture('old-format'))]);
        $this->profile->update(['likes' => 0]);

        RefreshProfile::dispatchSync($this->profile);
        $this->assertSame(0, $this->profile->refresh()->likes);

        $this->profile->update(['revision' => null]);

        RefreshProfile::dispatchSync($this->profile);
        $this->assertSame(120_000, $this->profile->refresh()->likes);
    }

    public function test_a_response_without_details_keeps_the_stored_ones(): void
    {
        $this->profile->update(['name' => 'Creator', 'about' => 'Bio']);
        Http::fake(['*' => Http::response($this->fixture('new-format'))]);

        RefreshProfile::dispatchSync($this->profile);

        $this->assertSame('Creator', $this->profile->refresh()->name);
        $this->assertSame('Bio', $this->profile->about);
    }

    public function test_tracking_a_profile_twice_creates_one_row(): void
    {
        $first = Profile::track('someone');
        $second = Profile::track('Someone');

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, Profile::where('username', 'someone')->count());
        $this->assertSame(1, Account::where('name', 'default')->count());
    }
}
