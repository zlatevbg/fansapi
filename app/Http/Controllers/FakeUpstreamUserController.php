<?php

namespace App\Http\Controllers;

use App\Services\FakeUpstream;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Lottery;
use Illuminate\Support\Sleep;

class FakeUpstreamUserController extends Controller
{
    public function __invoke(Request $request, string $username, FakeUpstream $upstream): Response|JsonResponse
    {
        $token = $request->bearerToken();

        if ($token === null) {
            return response()->json(['error' => 'Unauthenticated.'], Response::HTTP_UNAUTHORIZED);
        }

        $scenario = $upstream->scenario($token);

        if ($scenario->latencyMs > 0) {
            Sleep::for($scenario->latencyMs)->milliseconds();
        }

        if ($upstream->isRateLimited($token, $scenario)) {
            $headers = $scenario->retryAfter === null ? [] : ['Retry-After' => $scenario->retryAfter];

            return response('', Response::HTTP_TOO_MANY_REQUESTS, $headers);
        }

        if (Lottery::odds($scenario->serverErrorRatio)->choose()) {
            return response('', Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        return response()->json($upstream->profileBody($username, $scenario->format));
    }
}
