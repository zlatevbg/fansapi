<?php

namespace Database\Factories;

use App\Enums\AccountDriver;
use App\Models\Account;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Account>
 */
class AccountFactory extends Factory
{
    public function definition(): array
    {
        return [
            'name' => fake()->unique()->userName(),
            'driver' => AccountDriver::Fake,
            'credentials' => ['token' => Str::random(40)],
            'max_concurrency' => 2,
        ];
    }
}
