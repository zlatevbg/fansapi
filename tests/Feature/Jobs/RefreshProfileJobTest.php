<?php

use App\Jobs\FetchProfileJob;
use App\Jobs\RefreshProfileJob;
use App\Models\Profile;
use Illuminate\Support\Facades\Queue;

// Payloads queued before the deploy hold only the profile id. The class name is all that survives.
it('turns a job queued by the old code into a claimed FetchProfileJob', function () {
    Queue::fake();
    $profile = Profile::factory()->create();
    $queuedBeforeDeploy = unserialize(serialize(new RefreshProfileJob($profile->id)));

    app()->call([$queuedBeforeDeploy, 'handle']);

    Queue::assertPushed(FetchProfileJob::class, fn (FetchProfileJob $job) => $job->profileId === $profile->id
        && $job->claimToken === $profile->refresh()->claim_token);
});

it('does not queue a second refresh when one is already pending', function () {
    Queue::fake();
    $profile = Profile::factory()->create(['claim_token' => 'pending', 'queued_at' => now()]);

    app()->call([new RefreshProfileJob($profile->id), 'handle']);

    Queue::assertNothingPushed();
});
