<?php

namespace Database\Seeders;

use App\Enums\AccountDriver;
use App\Models\Account;
use App\Models\Profile;
use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    public function run(): void
    {
        User::firstOrCreate(
            ['email' => 'test@example.com'],
            ['name' => 'Test User', 'password' => config('fansapi.test_user_password')],
        );

        $alpha = Account::firstOrCreate(['name' => 'alpha'], ['credentials' => ['token' => Str::random(40)]]);
        $bravo = Account::firstOrCreate(['name' => 'bravo'], ['credentials' => ['token' => Str::random(40)]]);

        // The profile from the incident report: its last valid likes value is 120,000.
        Profile::firstOrCreate(
            ['username' => 'incident-creator'],
            ['account_id' => $alpha->id, 'likes' => 120_000, 'last_refreshed_at' => now()->subDay()],
        );
        Profile::firstOrCreate(['username' => 'steady-creator'], ['account_id' => $bravo->id]);

        // The real profile from the task, fetched from onlyfans.com without credentials.
        $onlyFans = Account::firstOrCreate(
            ['name' => 'onlyfans-public'],
            ['driver' => AccountDriver::OnlyFans, 'credentials' => [], 'max_concurrency' => 1],
        );
        Profile::firstOrCreate(['username' => 'madison420ivy'], ['account_id' => $onlyFans->id]);
    }
}
