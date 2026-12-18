<?php

use App\Actions\Refresh\DispatchDueProfilesAction;
use App\Enums\RefreshOutcome;
use App\Jobs\FetchProfileJob;
use App\Models\Account;
use App\Models\Profile;
use App\Services\AccountCooldowns;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
    $this->account = Account::factory()->create();
});

function dispatchedProfileIds(): array
{
    return Queue::pushed(FetchProfileJob::class)->map(fn (FetchProfileJob $job) => $job->profileId)->sort()->values()->all();
}

it('claims and queues only due profiles without a pending refresh', function () {
    $due = Profile::factory()->for($this->account)->create(['next_refresh_at' => now()->subMinute()]);
    Profile::factory()->for($this->account)->create(['next_refresh_at' => now()->addHour()]);
    Profile::factory()->for($this->account)->claimed()->create();

    $dispatched = app(DispatchDueProfilesAction::class)->execute(100);

    expect($dispatched)->toBe(1)
        ->and(dispatchedProfileIds())->toBe([$due->id]);
    Queue::assertPushed(fn (FetchProfileJob $job) => $job->claimToken === $due->refresh()->claim_token);
});

it('does not queue the same profile again on the next tick', function () {
    Profile::factory()->for($this->account)->create(['next_refresh_at' => now()->subMinute()]);
    $action = app(DispatchDueProfilesAction::class);

    $action->execute(100);
    $action->execute(100);

    Queue::assertPushed(FetchProfileJob::class, 1);
});

it('moves a claimed profile out of the due range until its claim expires', function () {
    $this->freezeSecond();
    $profile = Profile::factory()->for($this->account)->create(['next_refresh_at' => now()->subMinute()]);

    app(DispatchDueProfilesAction::class)->execute(100);

    expect($profile->refresh()->next_refresh_at->equalTo(now()->addSeconds(config('fansapi.refresh.claim_ttl'))))->toBeTrue();
});

it('reclaims a profile whose job was lost, once the claim TTL has passed', function () {
    $stuck = Profile::factory()->for($this->account)->claimed()->create();
    $lostToken = $stuck->claim_token;

    $this->travel(config('fansapi.refresh.claim_ttl') + 1)->seconds();
    app(DispatchDueProfilesAction::class)->execute(100);

    expect(dispatchedProfileIds())->toBe([$stuck->id])
        ->and($stuck->refresh()->claim_token)->not->toBe($lostToken);
});

it('skips accounts in cooldown', function () {
    $paused = Account::factory()->create();
    app(AccountCooldowns::class)->extend($paused->id, 60, RefreshOutcome::RateLimited);
    $active = Profile::factory()->for($this->account)->create(['next_refresh_at' => now()->subMinute()]);
    Profile::factory()->for($paused)->create(['next_refresh_at' => now()->subMinute()]);

    app(DispatchDueProfilesAction::class)->execute(100);

    expect(dispatchedProfileIds())->toBe([$active->id]);
});

it('queues the most overdue profiles first when over the batch size', function () {
    $oldest = Profile::factory()->for($this->account)->create(['next_refresh_at' => now()->subHours(3)]);
    $older = Profile::factory()->for($this->account)->create(['next_refresh_at' => now()->subHours(2)]);
    Profile::factory()->for($this->account)->create(['next_refresh_at' => now()->subHour()]);

    app(DispatchDueProfilesAction::class)->execute(2);

    expect(dispatchedProfileIds())->toBe([$oldest->id, $older->id]);
});

it('caps each account at its share of the batch, so a backlog does not starve other accounts', function () {
    config(['fansapi.refresh.dispatch_claims_per_slot' => 1]);
    $backlogged = Account::factory()->create(['max_concurrency' => 2]);
    Profile::factory()->for($backlogged)->count(5)->create(['next_refresh_at' => now()->subHour()]);
    $other = Profile::factory()->for($this->account)->create(['next_refresh_at' => now()->subMinute()]);

    app(DispatchDueProfilesAction::class)->execute(100);

    expect(Queue::pushed(FetchProfileJob::class)->countBy(fn (FetchProfileJob $job) => $job->accountId)->all())
        ->toEqualCanonicalizing([$backlogged->id => 2, $this->account->id => 1])
        ->and($other->refresh()->claim_token)->not->toBeNull();
});

it('never claims more than the batch size across accounts', function () {
    Profile::factory()->for($this->account)->count(2)->create(['next_refresh_at' => now()->subMinute()]);
    Profile::factory()->for(Account::factory())->count(2)->create(['next_refresh_at' => now()->subMinute()]);

    expect(app(DispatchDueProfilesAction::class)->execute(3))->toBe(3);
});
