<?php

use App\Enums\TokenAbility;
use App\Http\Controllers\Api\V1\AccountController;
use App\Http\Controllers\Api\V1\ProfileController;
use App\Http\Controllers\Api\V1\ProfileRefreshController;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;

Route::prefix('v1')->name('api.v1.')->middleware(['auth:sanctum', 'throttle:60,1'])->group(function () {
    Route::middleware(CheckAbilities::class.':'.TokenAbility::ReadProfiles->value)->group(function () {
        Route::get('accounts', [AccountController::class, 'index'])->name('accounts.index');
        Route::get('profiles', [ProfileController::class, 'index'])->name('profiles.index');
        Route::get('profiles/{profile:username}', [ProfileController::class, 'show'])->name('profiles.show');
    });

    Route::post('profiles/{profile:username}/refresh', [ProfileRefreshController::class, 'store'])
        ->middleware(CheckAbilities::class.':'.TokenAbility::RefreshProfiles->value)
        ->name('profiles.refresh.store');
});
