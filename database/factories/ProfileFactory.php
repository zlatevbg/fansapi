<?php

namespace Database\Factories;

use App\Models\Account;
use App\Models\Profile;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Profile>
 */
class ProfileFactory extends Factory
{
    public function definition(): array
    {
        return [
            'account_id' => Account::factory(),
            'username' => fake()->unique()->userName(),
            'likes' => null,
        ];
    }

    /**
     * A refresh is pending: claimed the way the app claims, so next_refresh_at is the claim expiry.
     */
    public function claimed(): static
    {
        return $this->state(fn () => Profile::claimColumns((string) Str::uuid()));
    }
}
