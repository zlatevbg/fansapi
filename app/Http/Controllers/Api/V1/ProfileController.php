<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\IndexProfileRequest;
use App\Http\Resources\V1\ProfileResource;
use App\Models\Profile;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class ProfileController extends Controller
{
    private const int PER_PAGE = 50;

    private const int ATTEMPTS_SHOWN = 20;

    public function index(IndexProfileRequest $request): AnonymousResourceCollection
    {
        $profiles = Profile::search($request->search())
            ->query(fn ($query) => $query->with('account'))
            ->orderBy('username')
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        return ProfileResource::collection($profiles);
    }

    public function show(Profile $profile): ProfileResource
    {
        return new ProfileResource($profile->load([
            'account',
            'refreshAttempts' => fn ($query) => $query->latest('id')->limit(self::ATTEMPTS_SHOWN),
        ]));
    }
}
