<?php

use App\Http\Controllers\FakeUpstreamUserController;
use Illuminate\Support\Facades\Route;

Route::get('users/{username}', FakeUpstreamUserController::class)->name('fake-upstream.users.show');
