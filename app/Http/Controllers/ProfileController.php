<?php

namespace App\Http\Controllers;

use App\Models\Profile;
use Illuminate\View\View;

class ProfileController extends Controller
{
    public function index(): View
    {
        return view('profiles.index', [
            'profiles' => Profile::with('account')->orderBy('username')->paginate(50),
        ]);
    }
}
