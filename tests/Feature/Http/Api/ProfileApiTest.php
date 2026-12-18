<?php

use App\Enums\RefreshOutcome;
use App\Enums\TokenAbility;
use App\Jobs\FetchProfileJob;
use App\Models\Profile;
use App\Models\ProfileRefreshAttempt;
use App\Models\User;
use App\Services\AccountCooldowns;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    Queue::fake();
    $this->profile = Profile::factory()->create(['username' => 'creator', 'name' => 'Cleo', 'likes' => 121_000]);
});

function actingWithAbilities(TokenAbility ...$abilities): void
{
    Sanctum::actingAs(User::factory()->create(), array_column($abilities, 'value'));
}

it('rejects requests without a token', function (string $method, string $uri) {
    $this->json($method, $uri)->assertUnauthorized();
})->with([
    ['GET', '/api/v1/accounts'],
    ['GET', '/api/v1/profiles'],
    ['GET', '/api/v1/profiles/creator'],
    ['POST', '/api/v1/profiles/creator/refresh'],
]);

it('lets a read-only token read but not refresh', function () {
    actingWithAbilities(TokenAbility::ReadProfiles);

    $this->getJson(route('api.v1.profiles.show', $this->profile))->assertOk();
    $this->postJson(route('api.v1.profiles.refresh.store', $this->profile))->assertForbidden();

    Queue::assertNothingPushed();
});

it('lets a refresh-only token refresh but not read', function () {
    actingWithAbilities(TokenAbility::RefreshProfiles);

    $this->getJson(route('api.v1.profiles.index'))->assertForbidden();
    $this->postJson(route('api.v1.profiles.refresh.store', $this->profile))->assertAccepted();
});

it('searches profiles by username or name', function (string $search) {
    Profile::factory()->create(['username' => 'someone-else', 'name' => 'Other']);
    actingWithAbilities(TokenAbility::ReadProfiles);

    $this->getJson(route('api.v1.profiles.index', ['search' => $search]))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.username', 'creator')
        ->assertJsonPath('meta.total', 1);
})->with(['username' => 'creat', 'name' => 'cleo']);

function recordApiAttempt(Profile $profile, RefreshOutcome $outcome, ?int $httpStatus = null): void
{
    ProfileRefreshAttempt::create([
        'profile_id' => $profile->id, 'account_id' => $profile->account_id, 'job_attempt' => 1,
        'outcome' => $outcome, 'http_status' => $httpStatus, 'started_at' => now(),
    ]);
}

it('shows a profile with its refresh state and latest attempts, newest first', function () {
    recordApiAttempt($this->profile, RefreshOutcome::Succeeded, 200);
    recordApiAttempt($this->profile, RefreshOutcome::RateLimited, 429);
    actingWithAbilities(TokenAbility::ReadProfiles);

    $this->getJson(route('api.v1.profiles.show', $this->profile))
        ->assertOk()
        ->assertJsonPath('data.likes', 121_000)
        ->assertJsonPath('data.attempts.0.outcome', 'rate_limited')
        ->assertJsonPath('data.attempts.0.http_status', 429)
        ->assertJsonPath('data.attempts.1.outcome', 'succeeded')
        ->assertJsonMissingPath('data.raw');
});

it('reports whether a refresh is pending', function (?string $claimToken, bool $pending) {
    $this->profile->update(['claim_token' => $claimToken]);
    actingWithAbilities(TokenAbility::ReadProfiles);

    $this->getJson(route('api.v1.profiles.show', $this->profile))->assertJsonPath('data.refresh.pending', $pending);
})->with([
    'claimed' => ['token', true],
    'not claimed' => [null, false],
]);

it('returns 404 as JSON for an unknown profile', function () {
    actingWithAbilities(TokenAbility::ReadProfiles);

    $this->getJson('/api/v1/profiles/nobody')->assertNotFound()->assertJsonStructure(['message']);
});

it('queues a refresh once and answers 409 while it is pending', function () {
    actingWithAbilities(TokenAbility::RefreshProfiles);

    $this->postJson(route('api.v1.profiles.refresh.store', $this->profile))->assertAccepted();
    $this->postJson(route('api.v1.profiles.refresh.store', $this->profile))->assertConflict();

    Queue::assertPushed(FetchProfileJob::class, 1);
});

it('lists accounts with their refresh metrics', function () {
    recordApiAttempt($this->profile, RefreshOutcome::RateLimited, 429);
    recordApiAttempt($this->profile, RefreshOutcome::Succeeded, 200);
    app(AccountCooldowns::class)->extend($this->profile->account_id, 60, RefreshOutcome::RateLimited);
    actingWithAbilities(TokenAbility::ReadProfiles);

    $this->getJson(route('api.v1.accounts.index'))
        ->assertOk()
        ->assertJsonPath('data.0.name', $this->profile->account->name)
        ->assertJsonPath('data.0.attempts', 2)
        ->assertJsonPath('data.0.successful_refreshes', 1)
        ->assertJsonPath('data.0.attempts_per_success', 2)
        ->assertJsonPath('data.0.outcomes.rate_limited', 1)
        ->assertJsonPath('data.0.pause_reason', 'rate_limited')
        ->assertJsonPath('meta.window_minutes', 15);
});
