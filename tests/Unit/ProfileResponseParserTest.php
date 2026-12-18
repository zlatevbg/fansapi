<?php

use App\Enums\RefreshOutcome;
use App\Exceptions\UpstreamException;
use App\Services\Upstream\ProfileResponseParser;

beforeEach(function () {
    $this->parser = new ProfileResponseParser;
});

function expectInvalid(callable $parse, string $reason): void
{
    expect($parse)->toThrow(function (UpstreamException $exception) use ($reason) {
        expect($exception->outcome)->toBe(RefreshOutcome::InvalidResponse)
            ->and($exception->getMessage())->toContain($reason);
    });
}

it('reads both response formats', function (string $fixture, int $likes, int $revision) {
    $snapshot = $this->parser->parse(responseFixture("upstream/{$fixture}"), 'incident-creator');

    expect($snapshot->likes)->toBe($likes)
        ->and($snapshot->revision)->toBe($revision)
        ->and($snapshot->name)->toBe('Incident Creator')
        ->and($snapshot->upstreamId)->toBe('900001');
})->with([
    'old: likes at the top level' => ['incident-creator.legacy', 120_000, 10],
    'new: likes inside profile' => ['incident-creator.profile', 121_000, 11],
]);

it('rejects a missing revision', function () {
    $body = responseFixture('upstream/incident-creator.profile');
    unset($body['revision']);

    expectInvalid(fn () => $this->parser->parse($body, 'incident-creator'), 'revision');
});

it('rejects a revision that is not a positive integer', function (mixed $revision) {
    $body = responseFixture('upstream/incident-creator.profile');
    $body['revision'] = $revision;

    expectInvalid(fn () => $this->parser->parse($body, 'incident-creator'), 'revision');
})->with(['null' => null, 'zero' => 0, 'string' => '11']);

it('rejects a response for a different username', function () {
    expectInvalid(fn () => $this->parser->parse(responseFixture('upstream/incident-creator.profile'), 'someone-else'), 'expected username');
});

it('rejects a profile that is not an object', function () {
    expectInvalid(fn () => $this->parser->parse(['revision' => 11, 'profile' => 'gone'], 'incident-creator'), 'profile is not an object');
});

it('accepts the documented payloads, which carry no username', function (array $body, int $likes) {
    expect($this->parser->parse($body, 'incident-creator')->likes)->toBe($likes);
})->with([
    'old format' => [['likes' => 120_000, 'revision' => 10], 120_000],
    'new format' => [['profile' => ['likes' => 121_000], 'revision' => 11], 121_000],
]);
