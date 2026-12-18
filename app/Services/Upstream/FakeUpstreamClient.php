<?php

namespace App\Services\Upstream;

use App\DTO\ProfileSnapshot;
use App\Exceptions\UpstreamException;
use App\Models\Profile;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class FakeUpstreamClient implements ProfileSource
{
    public function __construct(private readonly ProfileResponseParser $parser) {}

    public function fetch(Profile $profile): ProfileSnapshot
    {
        try {
            $response = Http::baseUrl(config('services.fake_upstream.url'))
                ->withToken($profile->account->credentials['token'])
                ->acceptJson()
                ->connectTimeout(config('fansapi.refresh.http_connect_timeout'))
                ->timeout(config('fansapi.refresh.http_timeout'))
                ->get('users/'.rawurlencode($profile->username));
        } catch (ConnectionException $exception) {
            throw UpstreamException::connection($exception);
        }

        if ($response->failed()) {
            throw UpstreamException::fromResponse($response);
        }

        $body = $response->json();

        if (! is_array($body)) {
            throw UpstreamException::invalid('body is not a JSON object', $response->status());
        }

        return $this->parser->parse($body, $profile->username);
    }
}
