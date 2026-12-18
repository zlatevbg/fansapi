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
    Profile::factory()->for($this->account)->create([
        'next_refresh_at' => now()->subMinute(),
        'claim_token' => 'pending-token',
        'queued_at' => now()->subMinute(),
    ]);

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

it('reclaims a profile whose claim is older than the claim TTL', function () {
    $stuck = Profile::factory()->for($this->account)->create([
        'next_refresh_at' => now()->subHour(),
        'claim_token' => 'lost-job-token',
        'queued_at' => now()->subSeconds(config('fansapi.refresh.claim_ttl') + 1),
    ]);

    app(DispatchDueProfilesAction::class)->execute(100);

    expect(dispatchedProfileIds())->toBe([$stuck->id])
        ->and($stuck->refresh()->claim_token)->not->toBe('lost-job-token');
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
