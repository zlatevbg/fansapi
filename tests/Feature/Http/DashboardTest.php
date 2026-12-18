<?php

use App\Enums\RefreshOutcome;
use App\Jobs\FetchProfileJob;
use App\Models\Profile;
use App\Models\ProfileRefreshAttempt;
use App\Models\User;
use App\Services\AccountCooldowns;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
    $this->user = User::factory()->create();
});

it('sends guests to the login page', function (string $method, string $uri) {
    Profile::factory()->create(['username' => 'creator']);

    $this->call($method, $uri)->assertRedirect(route('login'));
})->with([
    'dashboard' => ['GET', '/'],
    'profile' => ['GET', '/profiles/creator'],
    'refresh' => ['POST', '/profiles/creator/refresh'],
]);

it('finds profiles by username or name', function (string $search) {
    Profile::factory()->create(['username' => 'sunny-days', 'name' => 'Sunny']);
    Profile::factory()->create(['username' => 'night-owl', 'name' => 'Moonlight Mia']);

    $this->actingAs($this->user)->get(route('profiles.index', ['search' => $search]))
        ->assertOk()
        ->assertSee('night-owl')
        ->assertDontSee('sunny-days');
})->with(['username' => 'night', 'name' => 'moon']);

it('shows a paused account with its waiting refreshes', function () {
    $this->freezeSecond();
    $profile = Profile::factory()->create(['claim_token' => 'pending', 'queued_at' => now()->subSeconds(90)]);
    app(AccountCooldowns::class)->extend($profile->account_id, 60, RefreshOutcome::RateLimited);

    $this->actingAs($this->user)->get(route('profiles.index'))
        ->assertOk()
        ->assertSeeInOrder(['Pending refreshes', '1', 'Oldest waiting', '90 s'])
        ->assertSee('rate_limited</span>', false)
        ->assertSee('paused');
});

it('shows each profile\'s refresh status', function (array $state, string $badge) {
    $profile = Profile::factory()->create($state);

    $this->actingAs($this->user)->get(route('profiles.show', $profile))->assertSee($badge, false);
})->with([
    'pending' => [['claim_token' => 'x', 'last_refreshed_at' => now()], '<span class="badge wait">pending</span>'],
    'failed after the last success' => [['last_refreshed_at' => now()->subDay(), 'last_failed_at' => now()], '<span class="badge bad">failing</span>'],
    'failed, then succeeded' => [['last_refreshed_at' => now(), 'last_failed_at' => now()->subDay()], '<span class="badge ok">ok</span>'],
    'never refreshed' => [['last_refreshed_at' => null], '<span class="badge">never refreshed</span>'],
]);

it('shows the profile with its refresh attempts', function () {
    $profile = Profile::factory()->create(['likes' => 121_000]);
    ProfileRefreshAttempt::create([
        'profile_id' => $profile->id, 'account_id' => $profile->account_id, 'job_attempt' => 1,
        'outcome' => RefreshOutcome::RateLimited, 'http_status' => 429, 'started_at' => now(),
    ]);

    $this->actingAs($this->user)->get(route('profiles.show', $profile))
        ->assertOk()
        ->assertSee('121,000')
        ->assertSee('rate_limited');
});

it('queues a refresh from the Refresh button, once', function () {
    $profile = Profile::factory()->create();

    $this->actingAs($this->user)->from(route('profiles.index'))->post(route('profiles.refresh.store', $profile))
        ->assertRedirect(route('profiles.index'))
        ->assertSessionHas('status', "Refresh queued for {$profile->username}.");
    $this->actingAs($this->user)->post(route('profiles.refresh.store', $profile))
        ->assertSessionHas('status', "A refresh for {$profile->username} is already pending.");

    Queue::assertPushed(FetchProfileJob::class, 1);
});
