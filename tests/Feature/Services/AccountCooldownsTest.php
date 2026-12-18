<?php

use App\Enums\RefreshOutcome;
use App\Models\Account;
use App\Models\Profile;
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

it('spreads released jobs over the time the account needs to drain its backlog', function () {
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
