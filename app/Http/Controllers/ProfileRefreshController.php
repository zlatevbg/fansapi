<?php

namespace App\Http\Controllers;

use App\Actions\Refresh\RequestProfileRefreshAction;
use App\Models\Profile;
use Illuminate\Http\RedirectResponse;

class ProfileRefreshController extends Controller
{
    public function store(Profile $profile, RequestProfileRefreshAction $requestRefresh): RedirectResponse
    {
        $queued = $requestRefresh->execute($profile);

        return back()->with('status', $queued
            ? "Refresh queued for {$profile->username}."
            : "A refresh for {$profile->username} is already pending.");
    }
}
