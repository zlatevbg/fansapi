<?php

use App\Enums\RefreshOutcome;
use App\Models\Account;
use App\Models\Profile;
use App\Models\ProfileRefreshAttempt;
use App\Services\AccountCooldowns;
use App\Services\RefreshMetrics;

function recordAttempt(Profile $profile, ?RefreshOutcome $outcome, ?string $workloadRun = null): void
{
    ProfileRefreshAttempt::create([
        'profile_id' => $profile->id,
        'account_id' => $profile->account_id,
        'job_attempt' => 1,
        'workload_run' => $workloadRun,
        'outcome' => $outcome,
        'started_at' => now(),
    ]);
}

beforeEach(function () {
    $this->freezeSecond();
    $this->account = Account::factory()->create();
    $this->profile = Profile::factory()->for($this->account)->create(['next_refresh_at' => now()->addDay()]);
});

it('keeps each account\'s numbers apart', function () {
    $other = Profile::factory()->create(['next_refresh_at' => now()->subMinutes(5)]);
    recordAttempt($this->profile, RefreshOutcome::Succeeded);
    recordAttempt($other, RefreshOutcome::RateLimited);
    recordAttempt($other, RefreshOutcome::RateLimited);

    $metrics = app(RefreshMetrics::class)->forAccounts(now()->subHour())->keyBy(fn ($metrics) => $metrics->account->id);

    expect($metrics[$this->account->id]->outcomes)->toBe(['succeeded' => 1])
        ->and($metrics[$this->account->id]->oldestWaitingSeconds)->toBeNull()
        ->and($metrics[$other->account_id]->outcomes)->toBe(['rate_limited' => 2])
        ->and($metrics[$other->account_id]->oldestWaitingSeconds)->toBe(5 * 60);
});

it('counts attempts and successful refreshes per account within the window', function () {
    $this->travel(-20)->minutes();
    recordAttempt($this->profile, RefreshOutcome::Succeeded);
    $this->travelBack();
    $this->freezeSecond();
    recordAttempt($this->profile, RefreshOutcome::RateLimited);
    recordAttempt($this->profile, RefreshOutcome::RateLimited);
    recordAttempt($this->profile, RefreshOutcome::Succeeded);
    recordAttempt($this->profile, RefreshOutcome::Unchanged);
    recordAttempt($this->profile, null); // still running

    $metrics = app(RefreshMetrics::class)->forAccounts(now()->subMinutes(15))->first();

    expect($metrics->outcomes)->toEqualCanonicalizing(['rate_limited' => 2, 'succeeded' => 1, 'unchanged' => 1])
        ->and($metrics->attempts())->toBe(4)
        ->and($metrics->successfulRefreshes())->toBe(2)
        ->and($metrics->attemptsPerSuccess())->toBe(2.0);
});

it('limits the counts to one workload run', function () {
    recordAttempt($this->profile, RefreshOutcome::Succeeded, 'run-a');
    recordAttempt($this->profile, RefreshOutcome::Succeeded, 'run-b');

    $metrics = app(RefreshMetrics::class)->forAccounts(now()->subHour(), 'run-a')->first();

    expect($metrics->attempts())->toBe(1);
});

it('reports no ratio when nothing succeeded', function () {
    recordAttempt($this->profile, RefreshOutcome::ServerError);

    expect(app(RefreshMetrics::class)->forAccounts(now()->subHour())->first()->attemptsPerSuccess())->toBeNull();
});

it('measures the oldest wait from when a refresh was requested or became due, whichever came first', function () {
    // Queued 2 minutes ago, before it was due: waiting since it was queued.
    Profile::factory()->for($this->account)->create(['claim_token' => 'a', 'queued_at' => now()->subMinutes(2), 'next_refresh_at' => now()->addDay()]);
    // Due 10 minutes ago, held back while the account is paused, never queued.
    Profile::factory()->for($this->account)->create(['next_refresh_at' => now()->subMinutes(10)]);
    // Became due 30 minutes ago, queued 1 minute ago: waiting since it became due.
    Profile::factory()->for($this->account)->create(['claim_token' => 'b', 'queued_at' => now()->subMinute(), 'next_refresh_at' => now()->subMinutes(30)]);

    $metrics = app(RefreshMetrics::class)->forAccounts(now()->subHour())->first();

    expect($metrics->oldestWaitingSeconds)->toBe(30 * 60)
        ->and($metrics->pendingRefreshes)->toBe(2);
});

it('measures a refresh queued before it was due from when it was queued', function () {
    $this->profile->update(['claim_token' => 'a', 'queued_at' => now()->subMinutes(2)]);

    expect(app(RefreshMetrics::class)->forAccounts(now()->subHour())->first()->oldestWaitingSeconds)->toBe(2 * 60);
});

it('reports nothing waiting when every profile is fresh', function () {
    $metrics = app(RefreshMetrics::class)->forAccounts(now()->subHour())->first();

    expect($metrics->oldestWaitingSeconds)->toBeNull()
        ->and($metrics->pendingRefreshes)->toBe(0);
});

it('includes the account pause', function () {
    app(AccountCooldowns::class)->extend($this->account->id, 60, RefreshOutcome::RateLimited);

    $metrics = app(RefreshMetrics::class)->forAccounts(now()->subHour())->first();

    expect($metrics->cooldownSeconds)->toBeBetween(59, 60)
        ->and($metrics->cooldownReason)->toBe(RefreshOutcome::RateLimited);
});
