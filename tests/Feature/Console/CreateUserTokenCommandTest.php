<?php

use App\Enums\TokenAbility;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Laravel\Sanctum\PersonalAccessToken;

it('issues a token with every ability, or read-only, and prints it', function (array $options, array $abilities) {
    $user = User::factory()->create();

    $exitCode = Artisan::call('user:token', ['email' => $user->email, ...$options]);

    $token = PersonalAccessToken::findToken(trim(Artisan::output()));
    expect($exitCode)->toBe(0)
        ->and($token->tokenable->is($user))->toBeTrue()
        ->and($token->abilities)->toBe($abilities);
})->with([
    'full' => [[], [TokenAbility::ReadProfiles->value, TokenAbility::RefreshProfiles->value]],
    'read-only' => [['--read-only' => true], [TokenAbility::ReadProfiles->value]],
]);

it('fails for an unknown email', function () {
    $this->artisan('user:token', ['email' => 'nobody@example.com'])->assertFailed();
});
