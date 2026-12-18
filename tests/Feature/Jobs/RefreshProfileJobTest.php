<?php

use App\Jobs\RefreshProfileJob;
use App\Models\Profile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

// The incident profile: its last valid likes value is 120,000.
beforeEach(function () {
    Sleep::fake();
    $this->lastRefreshedAt = now()->subDay()->startOfSecond();
    $this->profile = Profile::factory()->create([
        'username' => 'incident-creator',
        'likes' => 120_000,
        'last_refreshed_at' => $this->lastRefreshedAt,
    ]);
});

function refreshIncidentProfile(): Profile
{
    RefreshProfileJob::dispatchSync(test()->profile->id);

    return test()->profile->refresh();
}

function expectLastValidProfileKept(Profile $profile): void
{
    expect($profile->likes)->toBe(120_000)
        ->and($profile->last_refreshed_at->equalTo(test()->lastRefreshedAt))->toBeTrue();
}

it('stores likes from an old-format response', function () {
    $this->profile->update(['likes' => 119_000]);
    Http::fake(['*' => Http::response(upstreamFixture('incident-creator.legacy'))]);

    expect(refreshIncidentProfile()->likes)->toBe(120_000);
});

it('stores likes from the new profile-format response', function () {
    Http::fake(['*' => Http::response(upstreamFixture('incident-creator.profile'))]);

    expect(refreshIncidentProfile()->likes)->toBe(121_000);
});

it('accepts an explicit zero likes value', function () {
    Http::fake(['*' => Http::response(['revision' => 12, 'profile' => ['username' => 'incident-creator', 'likes' => 0]])]);

    expect(refreshIncidentProfile()->likes)->toBe(0);
});

it('keeps the last valid profile when the likes field is missing', function () {
    Http::fake(['*' => Http::response(['revision' => 12, 'profile' => ['username' => 'incident-creator']])]);

    expectLastValidProfileKept(refreshIncidentProfile());
});

it('keeps the last valid profile when likes is invalid', function (mixed $likes) {
    Http::fake(['*' => Http::response(['revision' => 12, 'profile' => ['username' => 'incident-creator', 'likes' => $likes]])]);

    expectLastValidProfileKept(refreshIncidentProfile());
})->with([
    'negative' => -1,
    'non-numeric string' => 'lots',
    'numeric string' => '121000',
    'float' => 1.5,
    'null' => null,
]);

it('keeps the last valid profile on a 429 without Retry-After', function () {
    Http::fake(['*' => Http::response('', 429)]);

    expectLastValidProfileKept(refreshIncidentProfile());
});

it('keeps the last valid profile on a 500 with an empty body', function () {
    Http::fake(['*' => Http::response('', 500)]);

    expectLastValidProfileKept(refreshIncidentProfile());
});

it('keeps newer data when an older revision arrives last', function () {
    Http::fake(['*' => Http::sequence([
        Http::response(upstreamFixture('incident-creator.profile')),
        Http::response(upstreamFixture('incident-creator.legacy')),
    ])]);

    refreshIncidentProfile();

    expect(refreshIncidentProfile()->likes)->toBe(121_000);
});

it('keeps one profile with the same data when the same job runs twice', function () {
    Http::fake(['*' => Http::response(upstreamFixture('incident-creator.profile'))]);

    refreshIncidentProfile();
    refreshIncidentProfile();

    expect(Profile::where('username', 'incident-creator')->count())->toBe(1)
        ->and($this->profile->refresh()->likes)->toBe(121_000);
});
