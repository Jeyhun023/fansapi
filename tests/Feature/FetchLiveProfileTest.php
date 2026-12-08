<?php

namespace Tests\Feature;

use App\Jobs\RefreshProfile;
use App\Models\Profile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class FetchLiveProfileTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_stores_the_full_profile(): void
    {
        Http::fake(['onlyfans.com/api2/v2/users/madison420ivy' => Http::response($this->fixture('live-profile'))]);
        $profile = Profile::track('madison420ivy');

        RefreshProfile::dispatchSync($profile);

        $profile->refresh();
        $this->assertSame(617029, $profile->likes);
        $this->assertSame(5140520, $profile->onlyfans_id);
        $this->assertSame('Madison Ivy', $profile->name);
        $this->assertEquals($this->fixture('live-profile'), $profile->data);
        $this->assertNotNull($profile->last_success_at);

        Http::assertSent(fn (Request $request) => $request->hasHeader('Sign')
            && $request->hasHeader('Time')
            && ! $request->hasHeader('Cookie'));
    }

    public function test_it_rejects_a_response_for_another_profile(): void
    {
        Http::fake(['*' => Http::response($this->fixture('live-profile'))]);
        $profile = Profile::track('someone-else');

        RefreshProfile::dispatchSync($profile);

        $this->assertNull($profile->refresh()->likes);
        $this->assertSame('Response does not describe the requested profile.', $profile->last_failure_reason);
        $this->assertNull($profile->last_success_at);
    }

    public function test_the_page_queues_a_refresh_and_lists_the_profile(): void
    {
        Queue::fake();

        $this->post('/profiles', ['username' => 'Madison420Ivy'])->assertRedirect('/');
        $this->post('/profiles', ['username' => '../users/me'])->assertSessionHasErrors('username');

        Queue::assertPushed(RefreshProfile::class, 1);
        $this->get('/')->assertOk()->assertSee('/profiles/madison420ivy"', false);
        $this->get('/?q=madison')->assertOk()->assertSee('/profiles/madison420ivy"', false);
        $this->get('/?q=nobody')->assertOk()->assertSee('No profiles found');
        $this->get('/profiles/madison420ivy')->assertOk();
    }
}
