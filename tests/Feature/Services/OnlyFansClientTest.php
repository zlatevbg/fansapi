<?php

use App\Enums\AccountDriver;
use App\Enums\RefreshOutcome;
use App\Exceptions\UpstreamException;
use App\Models\Account;
use App\Models\Profile;
use App\Services\Upstream\OnlyFansClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $account = Account::factory()->create(['driver' => AccountDriver::OnlyFans, 'credentials' => []]);
    $this->profile = Profile::factory()->for($account)->create(['username' => 'madison420ivy']);
    $this->rulesUrl = config('services.onlyfans.rules_url');
});

function fakeOnlyFans(array $profileResponses): void
{
    Http::fake([
        test()->rulesUrl => Http::response(responseFixture('onlyfans/dynamic-rules')),
        'onlyfans.com/*' => Http::sequence($profileResponses),
    ]);
}

it('maps a public OnlyFans profile, with favoritedCount as likes', function () {
    $this->freezeTime();
    fakeOnlyFans([Http::response(responseFixture('onlyfans/madison420ivy'))]);

    $snapshot = app(OnlyFansClient::class)->fetch($this->profile);

    expect($snapshot->likes)->toBe(617_367)
        ->and($snapshot->name)->toBe('Madison Ivy')
        ->and($snapshot->upstreamId)->toBe('5140520')
        ->and($snapshot->revision)->toBe(now()->getTimestampMs())
        ->and($snapshot->raw['postsCount'])->toBe(184);
});

it('signs the request with the dynamic rules', function () {
    // Expected value computed independently (Python, same rules file) for time 1700000000000.
    $this->travelTo(Carbon::createFromTimestampMs(1_700_000_000_000));
    fakeOnlyFans([Http::response(responseFixture('onlyfans/madison420ivy'))]);

    app(OnlyFansClient::class)->fetch($this->profile);

    Http::assertSent(fn (Request $request) => $request->url() === 'https://onlyfans.com/api2/v2/users/madison420ivy'
        && $request->header('sign') === ['68463:c85f450ff733f27a9e32d0a51c818a81c886aff5:68b:6b002f45']
        && $request->header('time') === ['1700000000000']
        && $request->header('app-token') === ['33d57ade8c02dbc5a333db99ff9ae26a']
        && ! $request->hasHeader('user-id'));
});

it('reports a rejected signature as retryable and reloads the rules for the next attempt', function () {
    fakeOnlyFans([
        Http::response(['error' => ['code' => 401, 'message' => 'Please refresh the page']], 400),
        Http::response(responseFixture('onlyfans/madison420ivy')),
    ]);
    $client = app(OnlyFansClient::class);

    expect(fn () => $client->fetch($this->profile))
        ->toThrow(fn (UpstreamException $exception) => expect($exception->outcome)->toBe(RefreshOutcome::SignatureRejected));
    expect($client->fetch($this->profile)->likes)->toBe(617_367);

    Http::assertSentCount(4);
    Http::assertSent(fn (Request $request) => $request->url() === $this->rulesUrl);
});

it('rejects a profile without favoritedCount', function () {
    $body = responseFixture('onlyfans/madison420ivy');
    unset($body['favoritedCount']);
    fakeOnlyFans([Http::response($body)]);

    expect(fn () => app(OnlyFansClient::class)->fetch($this->profile))
        ->toThrow(fn (UpstreamException $exception) => expect($exception->outcome)->toBe(RefreshOutcome::InvalidResponse));
});

it('does not cache malformed signing rules, so the next attempt loads them again', function () {
    Http::fake([
        $this->rulesUrl => Http::sequence([
            Http::response(['message' => 'rate limited']),
            Http::response(responseFixture('onlyfans/dynamic-rules')),
        ]),
        'onlyfans.com/*' => Http::response(responseFixture('onlyfans/madison420ivy')),
    ]);
    $client = app(OnlyFansClient::class);

    expect(fn () => $client->fetch($this->profile))
        ->toThrow(fn (UpstreamException $exception) => expect($exception->outcome)->toBe(RefreshOutcome::SignatureRejected));
    expect($client->fetch($this->profile)->likes)->toBe(617_367);
});
