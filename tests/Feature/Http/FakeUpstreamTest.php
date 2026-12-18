<?php

use App\DTO\FakeUpstreamScenario;
use App\Enums\FakeUpstreamFormat;
use App\Services\FakeUpstream;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

beforeEach(function () {
    $this->upstream = app(FakeUpstream::class);
    $this->token = 'account-token';
});

function fetchFakeProfile(string $token): TestResponse
{
    return test()->withToken($token)->getJson('/fake-upstream/users/some-creator');
}

/**
 * One request per given scenario, made with the token.
 */
function answerRequests(string $token, FakeUpstreamScenario ...$scenarios): void
{
    foreach ($scenarios as $scenario) {
        test()->upstream->saveScenario($token, $scenario);
        fetchFakeProfile($token);
    }
}

function rateLimited(): FakeUpstreamScenario
{
    return new FakeUpstreamScenario(blockedUntil: now()->addMinute()->timestamp);
}

it('counts every answered request by status, per account', function () {
    answerRequests($this->token, rateLimited(), rateLimited(), new FakeUpstreamScenario(serverErrorRatio: 1), new FakeUpstreamScenario);
    answerRequests('other-account-token', new FakeUpstreamScenario);

    expect($this->upstream->requestCounts($this->token))->toBe([
        Response::HTTP_OK => 1,
        Response::HTTP_TOO_MANY_REQUESTS => 2,
        Response::HTTP_INTERNAL_SERVER_ERROR => 1,
    ]);
});

it('starts every status count from zero after a reset, for that account only', function () {
    answerRequests($this->token, rateLimited(), new FakeUpstreamScenario(serverErrorRatio: 1), new FakeUpstreamScenario);
    answerRequests('other-account-token', new FakeUpstreamScenario);

    $this->upstream->resetRequestCounts($this->token);

    expect($this->upstream->requestCounts($this->token))->each->toBe(0)
        ->and($this->upstream->requestCounts('other-account-token')[Response::HTTP_OK])->toBe(1);
});

it('reports the same likes on every call and a revision that starts again after a reset', function () {
    $this->upstream->saveScenario($this->token, new FakeUpstreamScenario(format: FakeUpstreamFormat::Profile));

    fetchFakeProfile($this->token)->assertJsonPath('revision', 1)
        ->assertJsonPath('profile.likes', $this->upstream->generatedLikes('some-creator'));
    fetchFakeProfile($this->token)->assertJsonPath('revision', 2)
        ->assertJsonPath('profile.likes', $this->upstream->generatedLikes('some-creator'));
    $this->upstream->resetRevision('some-creator');

    fetchFakeProfile($this->token)->assertJsonPath('revision', 1);
});
