<?php

namespace App\Services;

use App\DTO\FakeUpstreamScenario;
use App\Enums\FakeUpstreamFormat;
use Illuminate\Contracts\Cache\Repository;

/**
 * A stand-in for the profile upstream, so failures can be reproduced on demand.
 *
 * Scenarios are keyed by a hash of the caller's token, never the token itself.
 */
class FakeUpstream
{
    private const string KEY_PREFIX = 'fake-upstream:';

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
            'likes' => crc32($username) % 250_000,
        ];
        $revision = $this->cache->increment(self::KEY_PREFIX."revision:{$username}");

        return match ($format) {
            FakeUpstreamFormat::Legacy => [...$profile, 'revision' => $revision],
            FakeUpstreamFormat::Profile => ['revision' => $revision, 'profile' => $profile],
        };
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
