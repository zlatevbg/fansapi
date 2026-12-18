<?php

use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ProfileRefreshController;
use App\Http\Controllers\SessionController;
use Illuminate\Support\Facades\Route;

Route::middleware('guest')->group(function () {
    Route::get('login', [SessionController::class, 'create'])->name('login');
    Route::post('login', [SessionController::class, 'store'])->middleware('throttle:5,1')->name('login.store');
});

Route::middleware('auth')->group(function () {
    Route::get('/', [ProfileController::class, 'index'])->name('profiles.index');
    Route::get('profiles/{profile:username}', [ProfileController::class, 'show'])->name('profiles.show');
    Route::post('profiles/{profile:username}/refresh', [ProfileRefreshController::class, 'store'])->name('profiles.refresh.store');
    Route::post('logout', [SessionController::class, 'destroy'])->name('logout');
});
