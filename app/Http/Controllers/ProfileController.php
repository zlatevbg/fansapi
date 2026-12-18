<?php

namespace App\Http\Controllers;

use App\Http\Requests\IndexProfileRequest;
use App\Models\Profile;
use App\Services\RefreshMetrics;
use App\ViewModels\DashboardViewModel;
use Illuminate\View\View;

class ProfileController extends Controller
{
    public function index(IndexProfileRequest $request, DashboardViewModel $dashboard): View
    {
        $accounts = $dashboard->accounts();
        $search = $request->search();

        return view('profiles.index', [
            'accounts' => $accounts,
            'scenarios' => $dashboard->scenarios($accounts),
            'queueSizes' => $dashboard->queueSizes(),
            'profiles' => $dashboard->profiles($search),
            'search' => $search,
            'windowMinutes' => RefreshMetrics::WINDOW_MINUTES,
        ]);
    }

    public function show(Profile $profile): View
    {
        return view('profiles.show', [
            'profile' => $profile->load('account'),
            'attempts' => $profile->refreshAttempts()->latest('id')->limit(Profile::ATTEMPTS_SHOWN)->get(),
        ]);
    }
}
