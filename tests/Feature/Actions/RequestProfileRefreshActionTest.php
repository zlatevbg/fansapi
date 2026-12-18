<?php

use App\Actions\Refresh\RequestProfileRefreshAction;
use App\Jobs\FetchProfileJob;
use App\Models\Profile;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
    $this->profile = Profile::factory()->create();
});

it('queues one job when the same refresh is requested twice', function () {
    $action = app(RequestProfileRefreshAction::class);

    expect($action->execute($this->profile))->toBeTrue()
        ->and($action->execute($this->profile))->toBeFalse();

    Queue::assertPushed(FetchProfileJob::class, 1);
    Queue::assertPushed(fn (FetchProfileJob $job) => $job->claimToken === $this->profile->refresh()->claim_token);
});

it('reclaims a claim older than the claim TTL with a new token', function () {
    $action = app(RequestProfileRefreshAction::class);
    $action->execute($this->profile);
    $firstToken = $this->profile->refresh()->claim_token;

    $this->travel(config('fansapi.refresh.claim_ttl') + 1)->seconds();

    expect($action->execute($this->profile))->toBeTrue()
        ->and($this->profile->refresh()->claim_token)->not->toBe($firstToken);
    Queue::assertPushed(FetchProfileJob::class, 2);
});
