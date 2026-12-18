<?php

use App\Actions\Refresh\RequestProfileRefreshAction;
use App\DTO\ProfileSnapshot;
use App\Enums\RefreshOutcome;
use App\Exceptions\UpstreamException;
use App\Jobs\FetchProfileJob;
use App\Jobs\Middleware\EnforceRetryWindow;
use App\Models\Profile;
use App\Models\ProfileRefreshAttempt;
use App\Services\AccountCooldowns;
use App\Services\Upstream\FakeUpstreamClient;
use App\Services\Upstream\ProfileSource;
use Illuminate\Queue\Jobs\FakeJob;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

// The incident profile: its last valid likes value is 120,000 at revision 10.
beforeEach(function () {
    Queue::fake();
    $this->freezeSecond();
    $this->lastRefreshedAt = now()->subDay();
    $this->profile = Profile::factory()->create([
        'username' => 'incident-creator',
        'likes' => 120_000,
        'revision' => 10,
        'last_refreshed_at' => $this->lastRefreshedAt,
    ]);
});

/**
 * Claim a refresh the way the app does and return the dispatched job, wired to a fake queue job
 * so release() and fail() can be asserted.
 */
function claimRefresh(Profile $profile): FetchProfileJob
{
    app(RequestProfileRefreshAction::class)->execute($profile);

    return Queue::pushed(FetchProfileJob::class)->last()->withFakeQueueInteractions();
}

function runJob(FetchProfileJob $job): FetchProfileJob
{
    app()->call([$job, 'handle']);

    return $job;
}

/**
 * What the worker does after fail() or a final exception: call the job's failed() hook.
 */
function runFailedHook(FetchProfileJob $job, ?Throwable $exception = null): void
{
    $job->failed($exception ?? $job->job->failedWith);
}

function expectLastValidProfileKept(Profile $profile): void
{
    $profile->refresh();

    expect($profile->likes)->toBe(120_000)
        ->and($profile->revision)->toBe(10)
        ->and($profile->last_refreshed_at->equalTo(test()->lastRefreshedAt))->toBeTrue();
}

function lastAttemptOutcome(): ?RefreshOutcome
{
    return test()->profile->refreshAttempts()->latest('id')->first()?->outcome;
}

it('stores likes from an old-format response', function () {
    $this->profile->update(['likes' => 119_000, 'revision' => 9]);
    Http::fake(['*' => Http::response(responseFixture('upstream/incident-creator.legacy'))]);

    runJob(claimRefresh($this->profile));

    expect($this->profile->refresh()->likes)->toBe(120_000)
        ->and($this->profile->revision)->toBe(10);
});

it('stores likes from the new profile-format response', function () {
    $this->profile->update(['consecutive_failures' => 2]);
    Http::fake(['*' => Http::response(responseFixture('upstream/incident-creator.profile'))]);

    runJob(claimRefresh($this->profile))->assertNotFailed();

    $this->profile->refresh();
    expect($this->profile->likes)->toBe(121_000)
        ->and($this->profile->revision)->toBe(11)
        ->and($this->profile->name)->toBe('Incident Creator')
        ->and($this->profile->last_refreshed_at->equalTo(now()))->toBeTrue()
        ->and($this->profile->claim_token)->toBeNull()
        ->and($this->profile->consecutive_failures)->toBe(0)
        ->and(lastAttemptOutcome())->toBe(RefreshOutcome::Succeeded);
});

it('accepts an explicit zero likes value', function () {
    Http::fake(['*' => Http::response(['revision' => 12, 'profile' => ['username' => 'incident-creator', 'likes' => 0]])]);

    runJob(claimRefresh($this->profile));

    expect($this->profile->refresh()->likes)->toBe(0);
});

it('keeps the last valid profile when the likes field is missing', function () {
    Http::fake(['*' => Http::response(['revision' => 12, 'profile' => ['username' => 'incident-creator']])]);

    $job = runJob(claimRefresh($this->profile));

    $job->assertFailed();
    expect($job->job->failedWith->outcome)->toBe(RefreshOutcome::InvalidResponse)
        ->and(lastAttemptOutcome())->toBe(RefreshOutcome::InvalidResponse);
    expectLastValidProfileKept($this->profile);
});

it('keeps the last valid profile when likes is invalid', function (mixed $likes) {
    Http::fake(['*' => Http::response(['revision' => 12, 'profile' => ['username' => 'incident-creator', 'likes' => $likes]])]);

    $job = runJob(claimRefresh($this->profile));

    $job->assertFailed();
    expect($job->job->failedWith->outcome)->toBe(RefreshOutcome::InvalidResponse);
    expectLastValidProfileKept($this->profile);
})->with([
    'negative' => -1,
    'non-numeric string' => 'lots',
    'numeric string' => '121000',
    'float' => 1.5,
    'null' => null,
]);

it('keeps the last valid profile on a 429 without Retry-After', function () {
    Http::fake(['*' => Http::response('', 429)]);

    $job = runJob(claimRefresh($this->profile));

    $job->assertNotFailed();
    $job->assertReleased();
    $cooldown = app(AccountCooldowns::class)->remainingSeconds($this->profile->account_id);
    // -1: the cooldown end is computed from the frozen clock, Redis counts down on the real one.
    expect($cooldown)->toBeBetween(config('fansapi.refresh.rate_limit_cooldown.min') - 1, config('fansapi.refresh.rate_limit_cooldown.max'))
        ->and($job->job->releaseDelay)->toBeGreaterThanOrEqual($cooldown)
        ->and($this->profile->refresh()->claim_token)->toBe($job->claimToken)
        ->and(lastAttemptOutcome())->toBe(RefreshOutcome::RateLimited);
    expectLastValidProfileKept($this->profile);
});

it('keeps the last valid profile on a 500 with an empty body', function () {
    Http::fake(['*' => Http::response('', 500)]);
    $job = claimRefresh($this->profile);

    expect(fn () => runJob($job))->toThrow(fn (UpstreamException $exception) => expect($exception->outcome)->toBe(RefreshOutcome::ServerError));

    expect($this->profile->refresh()->claim_token)->toBe($job->claimToken)
        ->and(lastAttemptOutcome())->toBe(RefreshOutcome::ServerError);
    expectLastValidProfileKept($this->profile);
});

it('keeps newer data when an older revision arrives last', function () {
    Http::fake(['*' => Http::sequence([
        Http::response(responseFixture('upstream/incident-creator.profile')),
        Http::response(responseFixture('upstream/incident-creator.legacy')),
    ])]);

    runJob(claimRefresh($this->profile));
    $acceptedAt = now()->toImmutable();
    $this->travel(1)->minutes();
    runJob(claimRefresh($this->profile));

    $this->profile->refresh();
    expect($this->profile->likes)->toBe(121_000)
        ->and($this->profile->revision)->toBe(11)
        ->and($this->profile->last_refreshed_at->equalTo($acceptedAt))->toBeTrue()
        ->and($this->profile->claim_token)->toBeNull()
        ->and(lastAttemptOutcome())->toBe(RefreshOutcome::Stale);
});

it('keeps one profile with the same data when the same job runs twice', function () {
    // A worker dies after the DB write but before acknowledging the job, so Redis delivers it again.
    Http::fake(['*' => Http::response(responseFixture('upstream/incident-creator.profile'))]);
    $job = claimRefresh($this->profile);

    runJob($job);
    runJob($job);

    Http::assertSentCount(1);
    expect($this->profile->refresh()->likes)->toBe(121_000)
        ->and($this->profile->refreshAttempts()->count())->toBe(1);
});

it('confirms the stored data when the upstream returns the same revision', function () {
    $this->profile->update(['likes' => 121_000, 'revision' => 11, 'consecutive_failures' => 2]);
    Http::fake(['*' => Http::response(responseFixture('upstream/incident-creator.profile'))]);

    runJob(claimRefresh($this->profile));

    $this->profile->refresh();
    expect($this->profile->last_refreshed_at->equalTo(now()))->toBeTrue()
        ->and($this->profile->consecutive_failures)->toBe(0)
        ->and($this->profile->claim_token)->toBeNull()
        ->and($this->profile->next_refresh_at->equalTo(now()->addHours(24)))->toBeTrue()
        ->and(lastAttemptOutcome())->toBe(RefreshOutcome::Unchanged);
});

it('schedules the next refresh by likes, with exactly 100,000 in the 72-hour group', function (int $likes, int $hours) {
    Http::fake(['*' => Http::response(['revision' => 12, 'likes' => $likes, 'username' => 'incident-creator'])]);

    runJob(claimRefresh($this->profile));

    expect($this->profile->refresh()->next_refresh_at->equalTo(now()->addHours($hours)))->toBeTrue();
})->with([
    'above 100,000' => [100_001, 24],
    'exactly 100,000' => [100_000, 72],
    'below 100,000' => [0, 72],
]);

it('keeps the last valid profile on a connection timeout and rethrows for the worker to retry', function () {
    Http::fake(['*' => Http::failedConnection()]);
    $job = claimRefresh($this->profile);

    expect(fn () => runJob($job))
        ->toThrow(fn (UpstreamException $exception) => expect($exception->outcome)->toBe(RefreshOutcome::Timeout));

    expect($this->profile->refresh()->claim_token)->toBe($job->claimToken)
        ->and(lastAttemptOutcome())->toBe(RefreshOutcome::Timeout);
    expectLastValidProfileKept($this->profile);
});

it('gives up on a 404 and records the failure apart from the last success', function () {
    Http::fake(['*' => Http::response(['error' => 'not found'], 404)]);

    $job = runJob(claimRefresh($this->profile));
    $job->assertFailed();
    runFailedHook($job);

    $this->profile->refresh();
    expect($this->profile->last_attempted_at->equalTo(now()))->toBeTrue()
        ->and($this->profile->last_failed_at->equalTo(now()))->toBeTrue()
        ->and($this->profile->last_failure_reason)->toBe(RefreshOutcome::PermanentFailure)
        ->and($this->profile->last_failure_message)->toContain('404')
        ->and($this->profile->consecutive_failures)->toBe(1)
        ->and($this->profile->claim_token)->toBeNull()
        ->and($this->profile->next_refresh_at->equalTo(now()->addSeconds(config('fansapi.refresh.failure_backoff.base'))))->toBeTrue();
    expectLastValidProfileKept($this->profile);
});

it('backs off longer after each consecutive failure, up to the cap', function (int $previousFailures, int $expectedBackoff) {
    $this->profile->update(['consecutive_failures' => $previousFailures]);
    $job = claimRefresh($this->profile);

    runFailedHook($job, new UpstreamException(RefreshOutcome::ServerError, 'HTTP 500', 500));

    $this->profile->refresh();
    expect($this->profile->consecutive_failures)->toBe($previousFailures + 1)
        ->and($this->profile->last_failure_reason)->toBe(RefreshOutcome::ServerError)
        ->and($this->profile->next_refresh_at->equalTo(now()->addSeconds($expectedBackoff)))->toBeTrue();
})->with([
    'third failure' => fn () => [2, 4 * config('fansapi.refresh.failure_backoff.base')],
    'capped' => fn () => [20, config('fansapi.refresh.failure_backoff.max')],
]);

it('records a worker timeout as a timeout', function () {
    $job = claimRefresh($this->profile);

    runFailedHook($job, new TimeoutExceededException('job ran too long'));

    expect($this->profile->refresh()->last_failure_reason)->toBe(RefreshOutcome::Timeout);
});

it('pauses the whole account on an auth failure and gives up', function (int $status) {
    Http::fake(['*' => Http::response('', $status)]);

    runJob(claimRefresh($this->profile))->assertFailed();

    $cooldowns = app(AccountCooldowns::class);
    expect($cooldowns->reason($this->profile->account_id))->toBe(RefreshOutcome::AuthFailed)
        ->and($cooldowns->remainingSeconds($this->profile->account_id))
        ->toBeBetween(config('fansapi.refresh.auth_cooldown') - 1, config('fansapi.refresh.auth_cooldown'));
})->with(['401' => 401, '403' => 403]);

it('honours Retry-After on a 429', function (string $retryAfter) {
    Http::fake(['*' => Http::response('', 429, ['Retry-After' => $retryAfter])]);

    $job = runJob(claimRefresh($this->profile));

    expect(app(AccountCooldowns::class)->remainingSeconds($this->profile->account_id))->toBeBetween(29, 30)
        ->and($job->job->releaseDelay)->toBeGreaterThanOrEqual(29);
})->with([
    'seconds' => '30',
    'HTTP date' => fn () => now()->addSeconds(30)->toRfc7231String(),
]);

it('does not touch the upstream or the new claim when its own claim was reclaimed', function () {
    Http::fake();
    $staleJob = claimRefresh($this->profile);
    $this->travel(config('fansapi.refresh.claim_ttl') + 1)->seconds();
    $currentJob = claimRefresh($this->profile);

    runJob($staleJob);
    runFailedHook($staleJob, new MaxAttemptsExceededException('retry window passed'));

    Http::assertNothingSent();
    expect($currentJob->claimToken)->not->toBe($staleJob->claimToken)
        ->and($this->profile->refresh()->claim_token)->toBe($currentJob->claimToken)
        ->and($this->profile->last_failed_at)->toBeNull();
});

it('stores newer data but leaves scheduling to the new owner when its claim is taken over mid-request', function () {
    $job = claimRefresh($this->profile);
    Http::fake(function () {
        // While this job waits on the upstream, its claim expires and another refresh claims the profile.
        test()->travel(config('fansapi.refresh.claim_ttl') + 1)->seconds();
        app(RequestProfileRefreshAction::class)->execute(test()->profile);
        test()->newOwnerNextRefreshAt = test()->profile->refresh()->next_refresh_at;

        return Http::response(responseFixture('upstream/incident-creator.profile'));
    });

    runJob($job);

    $newOwner = Queue::pushed(FetchProfileJob::class)->last();
    $this->profile->refresh();
    expect($this->profile->likes)->toBe(121_000)
        ->and($this->profile->claim_token)->toBe($newOwner->claimToken)
        ->and($this->profile->next_refresh_at->equalTo($this->newOwnerNextRefreshAt))->toBeTrue();
});

/**
 * Refresh $count other profiles of the same account once each, swallowing the rethrown 5xx/timeout.
 */
function refreshOtherProfiles(Profile $profile, int $count): void
{
    foreach (Profile::factory()->for($profile->account)->count($count)->create() as $other) {
        try {
            runJob(claimRefresh($other));
        } catch (UpstreamException) {
            // A 5xx or timeout: the worker would retry it.
        }
    }
}

it('pauses the account once its upstream fails threshold times in a row', function () {
    $threshold = config('fansapi.refresh.outage_breaker.threshold');
    Http::fake(['*' => Http::sequence()
        ->pushStatus(500)->pushStatus(500)->pushStatus(500)->pushStatus(500)
        ->pushFailedConnection()]);
    $cooldowns = app(AccountCooldowns::class);

    refreshOtherProfiles($this->profile, $threshold - 1);
    expect($cooldowns->remainingSeconds($this->profile->account_id))->toBe(0);

    refreshOtherProfiles($this->profile, 1);
    expect($cooldowns->reason($this->profile->account_id))->toBe(RefreshOutcome::Timeout)
        ->and($cooldowns->remainingSeconds($this->profile->account_id))
        ->toBeBetween(config('fansapi.refresh.outage_breaker.cooldown') - 1, config('fansapi.refresh.outage_breaker.cooldown'));
});

it('starts counting again after any upstream answer that is not a 5xx', function (Closure $answer) {
    $threshold = config('fansapi.refresh.outage_breaker.threshold');
    Http::fake(['*' => Http::sequence()
        ->pushStatus(500)->pushStatus(500)->pushStatus(500)->pushStatus(500)
        ->pushResponse($answer())
        ->pushStatus(500)->pushStatus(500)->pushStatus(500)->pushStatus(500)]);

    refreshOtherProfiles($this->profile, 2 * ($threshold - 1) + 1);

    expect(app(AccountCooldowns::class)->remainingSeconds($this->profile->account_id))->toBe(0);
})->with([
    'a valid profile' => fn () => fn () => Http::response(['revision' => 1, 'likes' => 5, 'username' => 'x']),
    'a 404' => fn () => fn () => Http::response('', 404),
]);

it('does not count another account\'s failures', function () {
    Http::fake(['*' => Http::response('', 500)]);

    refreshOtherProfiles(Profile::factory()->create(), config('fansapi.refresh.outage_breaker.threshold'));

    expect(app(AccountCooldowns::class)->remainingSeconds($this->profile->account_id))->toBe(0);
});

/**
 * Make the account's upstream client throw, as an unreachable or misbehaving source would.
 */
function upstreamThrows(Throwable $exception): void
{
    app()->instance(FakeUpstreamClient::class, new class($exception) implements ProfileSource
    {
        public function __construct(private readonly Throwable $exception) {}

        public function fetch(Profile $profile): ProfileSnapshot
        {
            throw $this->exception;
        }
    });
}

/**
 * Claim a refresh whose fake queue job has a uuid, as a real one does, and record attempts against it.
 */
function claimRefreshWithAttempts(Profile $profile, array $outcomes): FetchProfileJob
{
    $job = claimRefresh($profile);
    $job->setJob(new class extends FakeJob
    {
        public function uuid(): string
        {
            return 'job-uuid';
        }
    });

    foreach ($outcomes as $outcome) {
        ProfileRefreshAttempt::create([
            'profile_id' => $profile->id, 'account_id' => $profile->account_id, 'job_uuid' => 'job-uuid',
            'job_attempt' => 1, 'outcome' => $outcome, 'started_at' => now(),
        ]);
    }

    return $job;
}

/**
 * Run only the retry-window middleware, as the worker does before the account gate.
 */
function runRetryWindow(FetchProfileJob $job): bool
{
    $reachedNext = false;
    app(EnforceRetryWindow::class)->handle($job, function () use (&$reachedNext) {
        $reachedNext = true;
    });

    return $reachedNext;
}

it('lets a job run while its retry window is open', function () {
    $job = claimRefreshWithAttempts($this->profile, [RefreshOutcome::ServerError]);
    $this->travel(config('fansapi.refresh.retry_for') - 1)->seconds();

    expect(runRetryWindow($job))->toBeTrue();
    $job->assertNotDeleted();
    $job->assertNotFailed();
});

it('gives the claim back and deletes the job, without a failure, when it only waited past its retry window', function (array $outcomes) {
    $this->profile->update(['consecutive_failures' => 2]);
    $job = claimRefreshWithAttempts($this->profile, $outcomes);
    $this->travel(config('fansapi.refresh.retry_for') + 1)->seconds();

    expect(runRetryWindow($job))->toBeFalse();

    $job->assertDeleted();
    $job->assertNotFailed();
    $this->profile->refresh();
    expect($this->profile->claim_token)->toBeNull()
        ->and($this->profile->consecutive_failures)->toBe(2)
        ->and($this->profile->last_failed_at)->toBeNull()
        ->and($this->profile->next_refresh_at->equalTo(now()))->toBeTrue();
})->with([
    'never called the upstream' => [[]],
    'only rate limited' => [[RefreshOutcome::RateLimited, RefreshOutcome::RateLimited]],
]);

it('fails the job and counts a failure when its retry window passes after a failed upstream call', function (?RefreshOutcome $lastOutcome, string $message) {
    $job = claimRefreshWithAttempts($this->profile, [RefreshOutcome::RateLimited, $lastOutcome]);
    $this->travel(config('fansapi.refresh.retry_for') + 1)->seconds();

    expect(runRetryWindow($job))->toBeFalse();
    $job->assertFailed();
    runFailedHook($job);

    $this->profile->refresh();
    expect($this->profile->last_failure_reason)->toBe(RefreshOutcome::RetriesExhausted)
        ->and($this->profile->last_failure_message)->toBe($message)
        ->and($this->profile->consecutive_failures)->toBe(1)
        ->and($this->profile->claim_token)->toBeNull();
})->with([
    'server error' => [RefreshOutcome::ServerError, 'Retry window passed; last attempt: server_error'],
    'killed mid-request' => [null, 'Retry window passed; last attempt: timeout'],
]);

it('leaves a job whose claim was taken over to handle(), which stops it', function () {
    $job = claimRefreshWithAttempts($this->profile, []);
    $this->profile->update(['claim_token' => 'someone-else']);
    $this->travel(config('fansapi.refresh.retry_for') + 1)->seconds();

    expect(runRetryWindow($job))->toBeTrue();
    expect($this->profile->refresh()->claim_token)->toBe('someone-else');
});

it('retries a rejected OnlyFans signature without pausing the account', function () {
    upstreamThrows(new UpstreamException(RefreshOutcome::SignatureRejected, 'stale signing rules', 400));
    $job = claimRefresh($this->profile);

    expect(fn () => runJob($job))->toThrow(UpstreamException::class);

    $job->assertNotFailed();
    expect(app(AccountCooldowns::class)->remainingSeconds($this->profile->account_id))->toBe(0)
        ->and(lastAttemptOutcome())->toBe(RefreshOutcome::SignatureRejected);
});

it('closes the attempt when the refresh fails for a reason other than the upstream', function () {
    upstreamThrows(new RuntimeException('Deadlock found when trying to get lock'));
    $job = claimRefresh($this->profile);

    expect(fn () => runJob($job))->toThrow(RuntimeException::class);

    $attempt = $this->profile->refreshAttempts()->sole();
    expect($attempt->outcome)->toBe(RefreshOutcome::UnexpectedError)
        ->and($attempt->finished_at)->not->toBeNull()
        ->and($attempt->error)->toContain('Deadlock');
    expectLastValidProfileKept($this->profile);
});

it('records an unexpected error as the failure reason once the job gives up', function () {
    $job = claimRefresh($this->profile);

    runFailedHook($job, new RuntimeException('Deadlock found when trying to get lock'));

    expect($this->profile->refresh()->last_failure_reason)->toBe(RefreshOutcome::UnexpectedError);
});

it('keeps display fields that a valid response leaves out', function () {
    $this->profile->update(['upstream_id' => '900001', 'name' => 'Incident Creator', 'avatar_url' => 'https://cdn.test/a.jpg', 'about' => 'Bio']);
    Http::fake(['*' => Http::response(['revision' => 12, 'profile' => ['likes' => 121_500]])]);

    runJob(claimRefresh($this->profile))->assertNotFailed();

    $this->profile->refresh();
    expect($this->profile->likes)->toBe(121_500)
        ->and($this->profile->only(['upstream_id', 'name', 'avatar_url', 'about']))
        ->toBe(['upstream_id' => '900001', 'name' => 'Incident Creator', 'avatar_url' => 'https://cdn.test/a.jpg', 'about' => 'Bio']);
});

it('stores valid likes when a display field is too long for its column, keeping that field\'s last value', function () {
    $this->profile->update(['name' => 'Incident Creator']);
    Http::fake(['*' => Http::response(['revision' => 12, 'profile' => ['likes' => 121_500, 'name' => str_repeat('n', 256), 'avatar' => 'https://cdn.test/'.str_repeat('a', 2048)]])]);

    runJob(claimRefresh($this->profile))->assertNotFailed();

    $this->profile->refresh();
    expect($this->profile->likes)->toBe(121_500)
        ->and($this->profile->name)->toBe('Incident Creator')
        ->and($this->profile->avatar_url)->toBeNull()
        ->and(lastAttemptOutcome())->toBe(RefreshOutcome::Succeeded);
});
