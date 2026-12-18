<?php

use App\Actions\Refresh\RequestProfileRefreshAction;
use App\Enums\RefreshOutcome;
use App\Jobs\FetchProfileJob;
use App\Jobs\Middleware\AccountGate;
use App\Models\Account;
use App\Models\Profile;
use App\Services\AccountCooldowns;
use Illuminate\Support\Facades\Http;

function gatedJob(Account $account): FetchProfileJob
{
    $profile = Profile::factory()->for($account)->create();

    return (new FetchProfileJob($profile->id, $account->id, 'claim-token'))->withFakeQueueInteractions();
}

it('releases a job of an account in cooldown without running it', function () {
    $account = Account::factory()->create();
    app(AccountCooldowns::class)->extend($account->id, 30, RefreshOutcome::RateLimited);
    $job = gatedJob($account);
    $ran = false;

    app(AccountGate::class)->handle($job, function () use (&$ran) {
        $ran = true;
    });

    $job->assertReleased();
    expect($ran)->toBeFalse()
        ->and($job->job->releaseDelay)->toBeGreaterThanOrEqual(30);
});

it('releases a job when its account already has max_concurrency refreshes running', function () {
    $account = Account::factory()->create(['max_concurrency' => 2]);
    [$first, $second, $third] = [gatedJob($account), gatedJob($account), gatedJob($account)];
    $gate = app(AccountGate::class);
    $ran = [];

    // The third job arrives while the first two hold both of the account's slots.
    $gate->handle($first, function () use ($gate, $second, $third, &$ran) {
        $ran[] = 'first';
        $gate->handle($second, function () use ($gate, $third, &$ran) {
            $ran[] = 'second';
            $gate->handle($third, function () use (&$ran) {
                $ran[] = 'third';
            });
        });
    });

    expect($ran)->toBe(['first', 'second']);
    $third->assertReleased();
});

it('gives each account its own concurrency slots', function () {
    $busy = Account::factory()->create(['max_concurrency' => 1]);
    [$holding, $other] = [gatedJob($busy), gatedJob(Account::factory()->create(['max_concurrency' => 1]))];
    $gate = app(AccountGate::class);
    $otherRan = false;

    $gate->handle($holding, function () use ($gate, $other, &$otherRan) {
        $gate->handle($other, function () use (&$otherRan) {
            $otherRan = true;
        });
    });

    expect($otherRan)->toBeTrue();
    $other->assertNotReleased();
});

it('lets jobs of other accounts through while one account is in cooldown', function () {
    $paused = Account::factory()->create();
    app(AccountCooldowns::class)->extend($paused->id, 30, RefreshOutcome::RateLimited);
    $job = gatedJob(Account::factory()->create());
    $ran = false;

    app(AccountGate::class)->handle($job, function () use (&$ran) {
        $ran = true;
    });

    $job->assertNotReleased();
    expect($ran)->toBeTrue();
});

it('is applied to the job when it runs on a queue', function () {
    // No Queue::fake(): the sync connection runs the job through the middleware, as a worker would.
    Http::fake();
    $profile = Profile::factory()->create();
    app(AccountCooldowns::class)->extend($profile->account_id, 30, RefreshOutcome::RateLimited);

    app(RequestProfileRefreshAction::class)->execute($profile);

    Http::assertNothingSent();
    expect($profile->refresh()->claim_token)->not->toBeNull();
});

it('lets the retry window end a job before the gate defers it again', function () {
    // No Queue::fake(): the sync connection runs the job through its middleware, as a worker would.
    Http::fake();
    $profile = Profile::factory()->claimed()->create();
    $this->travel(config('fansapi.refresh.retry_for') + 1)->seconds();
    app(AccountCooldowns::class)->extend($profile->account_id, 30, RefreshOutcome::RateLimited);

    FetchProfileJob::dispatch($profile->id, $profile->account_id, $profile->claim_token);

    Http::assertNothingSent();
    expect($profile->refresh()->claim_token)->toBeNull()
        ->and($profile->last_failed_at)->toBeNull();
});
