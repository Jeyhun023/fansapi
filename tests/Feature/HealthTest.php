<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class HealthTest extends TestCase
{
    use RefreshDatabase;

    public function test_app_boots_against_the_test_database(): void
    {
        $this->get('/up')->assertOk();

        $this->assertSame('fansapi_test', DB::connection()->getDatabaseName());
    }
}
