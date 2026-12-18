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

        $response = match (true) {
            $upstream->isRateLimited($token, $scenario) => response(
                '',
                Response::HTTP_TOO_MANY_REQUESTS,
                $scenario->retryAfter === null ? [] : ['Retry-After' => $scenario->retryAfter],
            ),
            Lottery::odds($scenario->serverErrorRatio)->choose() => response('', Response::HTTP_INTERNAL_SERVER_ERROR),
            default => response()->json($upstream->profileBody($username, $scenario->format)),
        };

        $upstream->recordRequest($token, $response->getStatusCode());

        return $response;
    }
}
