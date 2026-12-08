<?php

namespace Database\Factories;

use App\Models\Account;
use App\Models\Profile;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Profile>
 */
class ProfileFactory extends Factory
{
    public function definition(): array
    {
        return [
            'account_id' => Account::factory(),
            'username' => fake()->unique()->slug(2),
        ];
    }

    /**
     * The last valid data from the incident, stored a day ago.
     */
    public function withValidData(): static
    {
        return $this->state(fn () => [
            'likes' => 120_000,
            'revision' => 10,
            'last_success_at' => now()->subDay(),
        ]);
    }
}
