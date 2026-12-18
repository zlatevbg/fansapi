<?php

use App\Enums\RefreshOutcome;
use App\Models\Account;
use App\Models\Profile;
use App\Models\ProfileRefreshAttempt;
use App\Services\AccountCooldowns;

beforeEach(function () {
    $this->cooldowns = app(AccountCooldowns::class);
});

it('never shortens a running cooldown, nor replaces its reason', function () {
    $this->cooldowns->extend(1, 300, RefreshOutcome::AuthFailed);
    $this->cooldowns->extend(1, 5, RefreshOutcome::RateLimited);

    expect($this->cooldowns->remainingSeconds(1))->toBeGreaterThan(295)
        ->and($this->cooldowns->reason(1))->toBe(RefreshOutcome::AuthFailed);
});

it('extends a running cooldown and keeps the latest reason', function () {
    $this->cooldowns->extend(1, 5, RefreshOutcome::RateLimited);
    $this->cooldowns->extend(1, 300, RefreshOutcome::AuthFailed);

    expect($this->cooldowns->remainingSeconds(1))->toBeGreaterThan(295)
        ->and($this->cooldowns->reason(1))->toBe(RefreshOutcome::AuthFailed);
});

it('lists only the accounts in cooldown', function () {
    $this->cooldowns->extend(2, 30, RefreshOutcome::RateLimited);

    expect($this->cooldowns->accountsInCooldown([1, 2, 3]))->toBe([2])
        ->and($this->cooldowns->remainingSeconds(1))->toBe(0);
});

it('spreads released jobs over the time the account needs to drain its backlog, at 1 s per refresh before any are measured', function () {
    $account = Account::factory()->create(['max_concurrency' => 2]);
    Profile::factory()->for($account)->count(30)->sequence(fn ($sequence) => ['claim_token' => "token-{$sequence->index}"])->create();

    expect($this->cooldowns->spread($account))->toBe(15);
});

it('uses the minimum spread when the account has little waiting', function () {
    $account = Account::factory()->create(['max_concurrency' => 2]);

    expect($this->cooldowns->spread($account))->toBe(config('fansapi.refresh.release_spread_min'));
});

it('reopens on the first failure after an outage cooldown ends', function () {
    config(['fansapi.refresh.outage_breaker.cooldown' => 1]);
    foreach (range(1, config('fansapi.refresh.outage_breaker.threshold')) as $failure) {
        $this->cooldowns->recordOutageFailure(1, RefreshOutcome::ServerError);
    }
    usleep(1_100_000);
    expect($this->cooldowns->remainingSeconds(1))->toBe(0);

    $this->cooldowns->recordOutageFailure(1, RefreshOutcome::ServerError);

    expect($this->cooldowns->remainingSeconds(1))->toBe(1);
});

it('estimates the drain time from the account\'s recent refresh durations', function (int $durationMs, int $spread) {
    $account = Account::factory()->create(['max_concurrency' => 2]);
    $profiles = Profile::factory()->for($account)->count(30)->sequence(fn ($sequence) => ['claim_token' => "token-{$sequence->index}"])->create();
    ProfileRefreshAttempt::create([
        'profile_id' => $profiles->first()->id, 'account_id' => $account->id, 'job_attempt' => 1,
        'duration_ms' => $durationMs, 'started_at' => now(),
    ]);

    expect($this->cooldowns->spread($account))->toBe($spread);
})->with([
    'fast upstream: 100 ms' => [100, 2],
    'slow upstream: 4 s' => [4_000, 60],
]);

it('averages only the account\'s own attempts from the last 5 minutes', function () {
    $account = Account::factory()->create(['max_concurrency' => 2]);
    $profiles = Profile::factory()->for($account)->count(30)->sequence(fn ($sequence) => ['claim_token' => "token-{$sequence->index}"])->create();
    $other = Profile::factory()->create();
    $attempt = fn (Profile $profile, int $durationMs, $startedAt) => ProfileRefreshAttempt::create([
        'profile_id' => $profile->id, 'account_id' => $profile->account_id, 'job_attempt' => 1,
        'duration_ms' => $durationMs, 'started_at' => $startedAt,
    ]);
    $attempt($profiles[0], 1_000, now());
    $attempt($profiles[1], 3_000, now());
    $attempt($other, 60_000, now());
    $attempt($profiles[2], 60_000, now()->subSeconds(301));

    // 30 waiting × 2 s average / 2 slots. A max would give 45, a min 15.
    expect($this->cooldowns->spread($account))->toBe(30);
});
