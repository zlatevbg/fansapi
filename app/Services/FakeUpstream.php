<?php

namespace App\Services;

use App\DTO\FakeUpstreamScenario;
use App\Enums\FakeUpstreamFormat;
use Illuminate\Contracts\Cache\Repository;
use Symfony\Component\HttpFoundation\Response;

/**
 * A stand-in for the profile upstream, so failures can be reproduced on demand.
 *
 * Scenarios are keyed by a hash of the caller's token, never the token itself.
 */
class FakeUpstream
{
    private const string KEY_PREFIX = 'fake-upstream:';

    /** The statuses an account's requests are answered with (a request without a token has no account). */
    public const array STATUSES = [
        Response::HTTP_OK,
        Response::HTTP_TOO_MANY_REQUESTS,
        Response::HTTP_INTERNAL_SERVER_ERROR,
    ];

    public function __construct(private readonly Repository $cache) {}

    public function scenario(string $token): FakeUpstreamScenario
    {
        $attributes = $this->cache->get($this->scenarioKey($token));

        return $attributes === null ? new FakeUpstreamScenario : FakeUpstreamScenario::fromArray($attributes);
    }

    public function saveScenario(string $token, FakeUpstreamScenario $scenario): void
    {
        $this->cache->forever($this->scenarioKey($token), $scenario->toArray());
    }

    /**
     * Count one answered request per account and status: the workload's neutral attempt count,
     * the same for the legacy job (which records nothing) and the fixed one.
     */
    public function recordRequest(string $token, int $status): void
    {
        $this->cache->increment($this->requestsKey($token, $status));
    }

    /**
     * @return array<int, int> Requests answered per status since the last reset.
     */
    public function requestCounts(string $token): array
    {
        return collect(self::STATUSES)->mapWithKeys(fn (int $status) => [$status => (int) $this->cache->get($this->requestsKey($token, $status), 0)])->all();
    }

    public function resetRequestCounts(string $token): void
    {
        foreach (self::STATUSES as $status) {
            $this->cache->forget($this->requestsKey($token, $status));
        }
    }

    /**
     * The likes a generated profile always reports: what a correct refresh must store.
     */
    public function generatedLikes(string $username): int
    {
        return crc32($username) % 250_000;
    }

    /**
     * Start the profile's revision counter again, so a repeated workload sees the same revisions.
     */
    public function resetRevision(string $username): void
    {
        $this->cache->forget(self::KEY_PREFIX."revision:{$username}");
    }

    public function isRateLimited(string $token, FakeUpstreamScenario $scenario): bool
    {
        if ($scenario->blockedUntil !== null && now()->timestamp < $scenario->blockedUntil) {
            return true;
        }

        if ($scenario->rateLimitPerSecond === null) {
            return false;
        }

        // ponytail: fixed one-second window, bursty at window edges; good enough to trigger 429s.
        $windowKey = self::KEY_PREFIX.'hits:'.$this->hash($token).':'.now()->timestamp;
        $this->cache->add($windowKey, 0, 5);

        return $this->cache->increment($windowKey) > $scenario->rateLimitPerSecond;
    }

    /**
     * The response body for a profile: a fixture when one exists for the username and format,
     * otherwise generated with stable likes and a revision that grows on every call.
     *
     * @return array<string, mixed>
     */
    public function profileBody(string $username, FakeUpstreamFormat $format): array
    {
        $fixture = resource_path("fixtures/upstream/{$username}.{$format->value}.json");

        if (is_file($fixture)) {
            return json_decode(file_get_contents($fixture), true, flags: JSON_THROW_ON_ERROR);
        }

        $profile = [
            'id' => crc32($username),
            'username' => $username,
            'name' => str($username)->replace(['-', '_'], ' ')->title()->toString(),
            'about' => "Generated profile for {$username}.",
            'avatar' => "https://example.test/avatars/{$username}.jpg",
            'likes' => $this->generatedLikes($username),
        ];
        $revision = $this->cache->increment(self::KEY_PREFIX."revision:{$username}");

        return match ($format) {
            FakeUpstreamFormat::Legacy => [...$profile, 'revision' => $revision],
            FakeUpstreamFormat::Profile => ['revision' => $revision, 'profile' => $profile],
        };
    }

    private function requestsKey(string $token, int $status): string
    {
        return self::KEY_PREFIX.'requests:'.$this->hash($token).':'.$status;
    }

    private function scenarioKey(string $token): string
    {
        return self::KEY_PREFIX.'scenario:'.$this->hash($token);
    }

    private function hash(string $token): string
    {
        return hash('sha256', $token);
    }
}
