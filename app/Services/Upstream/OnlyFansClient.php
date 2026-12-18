<?php

namespace App\Services\Upstream;

use App\DTO\ProfileSnapshot;
use App\Enums\RefreshOutcome;
use App\Exceptions\UpstreamException;
use App\Models\Profile;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Public profile data from onlyfans.com, unauthenticated, with requests signed by the
 * community-maintained dynamic rules (config services.onlyfans.rules_url).
 */
class OnlyFansClient implements ProfileSource
{
    private const string RULES_CACHE_KEY = 'onlyfans:dynamic-rules';

    private const int RULES_CACHE_SECONDS = 3600;

    private const string USER_AGENT = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/142.0.0.0 Safari/537.36';

    public function __construct(
        private readonly ProfileResponseParser $parser,
        private readonly Repository $cache,
    ) {}

    public function fetch(Profile $profile): ProfileSnapshot
    {
        $path = '/api2/v2/users/'.rawurlencode($profile->username);
        $revision = now()->getTimestampMs();

        try {
            $response = Http::baseUrl(config('services.onlyfans.url'))
                ->withHeaders($this->signedHeaders($path))
                ->connectTimeout(config('fansapi.refresh.http_connect_timeout'))
                ->timeout(config('fansapi.refresh.http_timeout'))
                ->get($path);
        } catch (ConnectionException $exception) {
            throw UpstreamException::connection($exception);
        }

        if ($this->isRejectedSignature($response)) {
            // Rules rotated: drop the cached copy so the next attempt signs with fresh rules.
            $this->cache->forget(self::RULES_CACHE_KEY);

            throw new UpstreamException(RefreshOutcome::SignatureRejected, 'OnlyFans rejected the request signature (stale signing rules)', $response->status());
        }

        if ($response->failed()) {
            throw UpstreamException::fromResponse($response);
        }

        $body = $response->json();

        if (! is_array($body)) {
            throw UpstreamException::invalid('body is not a JSON object', $response->status());
        }

        return $this->parser->parseOnlyFans($body, $profile->username, $revision);
    }

    /**
     * @return array<string, string>
     */
    private function signedHeaders(string $path): array
    {
        $rules = $this->rules();
        $time = (string) now()->getTimestampMs();
        $hash = sha1(implode("\n", [$rules['static_param'], $time, $path, '0']));
        $checksum = array_sum(array_map(fn (int $index) => ord($hash[$index]), $rules['checksum_indexes'])) + $rules['checksum_constant'];
        $format = $rules['format'] ?? "{$rules['prefix']}:{}:{:x}:{$rules['suffix']}";

        $headers = [
            'accept' => 'application/json, text/plain, */*',
            'app-token' => $rules['app_token'] ?? $rules['app-token'],
            'sign' => str_replace(['{}', '{:x}'], [$hash, dechex(abs($checksum))], $format),
            'time' => $time,
            'user-id' => '0',
            'x-bc' => bin2hex(random_bytes(20)),
            'user-agent' => self::USER_AGENT,
        ];

        foreach ($rules['remove_headers'] ?? [] as $header) {
            unset($headers[$header]);
        }

        return $headers;
    }

    /**
     * @return array<string, mixed>
     */
    private function rules(): array
    {
        return $this->cache->remember(self::RULES_CACHE_KEY, self::RULES_CACHE_SECONDS, function (): array {
            try {
                $rules = Http::timeout(config('fansapi.refresh.http_timeout'))->get(config('services.onlyfans.rules_url'))->throw()->json();
            } catch (ConnectionException $exception) {
                throw UpstreamException::connection($exception);
            } catch (RequestException $exception) {
                throw new UpstreamException(RefreshOutcome::ServerError, 'Could not load the signing rules: HTTP '.$exception->response->status());
            }

            // Thrown inside remember(), so a broken rules file is never cached and the next attempt fetches again.
            if (! $this->hasSigningRules($rules)) {
                throw new UpstreamException(RefreshOutcome::SignatureRejected, 'The signing rules are malformed');
            }

            return $rules;
        });
    }

    private function hasSigningRules(mixed $rules): bool
    {
        return is_array($rules)
            && is_string($rules['static_param'] ?? null)
            && is_array($rules['checksum_indexes'] ?? null)
            && is_int($rules['checksum_constant'] ?? null)
            && (is_string($rules['app_token'] ?? null) || is_string($rules['app-token'] ?? null))
            && (is_string($rules['format'] ?? null) || (isset($rules['prefix'], $rules['suffix'])));
    }

    /**
     * Stale signing rules come back as HTTP 400 with {"error":{"code":401,"message":"Please refresh the page"}}.
     */
    private function isRejectedSignature(Response $response): bool
    {
        return $response->status() === 400 && $response->json('error.code') === 401;
    }
}
