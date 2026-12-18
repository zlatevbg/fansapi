<?php

use App\Jobs\LegacyRefreshProfileJob;
use App\Models\Profile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

// Characterisation of the job as it ran during the incident: these assert the broken behaviour,
// so the reproduction stays runnable after the fix (see docs/evidence).
beforeEach(function () {
    Sleep::fake();
    $this->profile = Profile::factory()->create([
        'username' => 'incident-creator',
        'likes' => 120_000,
        'last_refreshed_at' => now()->subDay(),
    ]);
});

it('stores zero likes from the new profile-format response and calls it a successful refresh', function () {
    Http::fake(['*' => Http::response(responseFixture('upstream/incident-creator.profile'))]);

    LegacyRefreshProfileJob::dispatchSync($this->profile->id);

    $this->profile->refresh();
    expect($this->profile->likes)->toBe(0)
        ->and($this->profile->last_refreshed_at->isToday())->toBeTrue();
});

it('wipes the profile on a 429 and sleeps in the worker between retries', function () {
    Http::fake(['*' => Http::response('', 429)]);

    LegacyRefreshProfileJob::dispatchSync($this->profile->id);

    $this->profile->refresh();
    expect($this->profile->likes)->toBe(0)
        ->and($this->profile->raw)->toBe([])
        ->and($this->profile->last_refreshed_at->isToday())->toBeTrue();
    Http::assertSentCount(3);
    Sleep::assertSleptTimes(2);
});
