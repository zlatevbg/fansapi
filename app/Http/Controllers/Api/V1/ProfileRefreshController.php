<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Refresh\RequestProfileRefreshAction;
use App\Http\Controllers\Controller;
use App\Models\Profile;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

class ProfileRefreshController extends Controller
{
    public function store(Profile $profile, RequestProfileRefreshAction $requestRefresh): JsonResponse
    {
        if (! $requestRefresh->execute($profile)) {
            return response()->json(['message' => 'A refresh for this profile is already pending.'], Response::HTTP_CONFLICT);
        }

        return response()->json(['message' => 'Refresh queued.'], Response::HTTP_ACCEPTED);
    }
}
