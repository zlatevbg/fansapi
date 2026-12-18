<?php

namespace App\Services\Upstream;

use App\DTO\ProfileSnapshot;
use App\Exceptions\UpstreamException;

/**
 * Validates an upstream body before anything is stored. Throws instead of defaulting:
 * a missing or invalid value must never overwrite the last valid profile.
 */
class ProfileResponseParser
{
    /** Column widths of the optional display fields (characters; `about` is TEXT, 64 KB at 4 bytes a character). */
    private const int MAX_STRING_LENGTH = 255;

    private const int MAX_URL_LENGTH = 2048;

    private const int MAX_TEXT_LENGTH = 16_383;

    /**
     * The fake upstream format, old or new:
     *   old: { likes, revision, username?, ... }
     *   new: { revision, profile: { likes, username?, ... } }
     *
     * @param  array<mixed>  $body
     */
    public function parse(array $body, string $username): ProfileSnapshot
    {
        $profile = array_key_exists('profile', $body) ? $body['profile'] : $body;

        if (! is_array($profile)) {
            throw UpstreamException::invalid('profile is not an object');
        }

        return $this->snapshot($profile, $username, $this->revision($body), $body, likesField: 'likes');
    }

    /**
     * An OnlyFans /api2/v2/users/{username} body. It has no revision, so the caller passes the
     * attempt's start time in milliseconds: a weaker ordering guard than a real upstream version.
     *
     * @param  array<mixed>  $body
     */
    public function parseOnlyFans(array $body, string $username, int $revision): ProfileSnapshot
    {
        return $this->snapshot($body, $username, $revision, $body, likesField: 'favoritedCount');
    }

    /**
     * @param  array<mixed>  $profile
     * @param  array<mixed>  $body
     */
    private function snapshot(array $profile, string $username, int $revision, array $body, string $likesField): ProfileSnapshot
    {
        // Optional: the documented payloads carry only likes and revision. When present, it must match.
        $receivedUsername = $profile['username'] ?? null;

        if ($receivedUsername !== null && (! is_string($receivedUsername) || strcasecmp($receivedUsername, $username) !== 0)) {
            throw UpstreamException::invalid("expected username {$username}, got ".$this->describe($receivedUsername));
        }

        if (! array_key_exists($likesField, $profile)) {
            throw UpstreamException::invalid("{$likesField} is missing");
        }

        $likes = $profile[$likesField];

        if (! is_int($likes) || $likes < 0) {
            throw UpstreamException::invalid("{$likesField} must be a non-negative integer, got ".$this->describe($likes));
        }

        return new ProfileSnapshot(
            username: $username,
            likes: $likes,
            revision: $revision,
            upstreamId: $this->stringOrNull(is_int($profile['id'] ?? null) ? (string) $profile['id'] : ($profile['id'] ?? null), self::MAX_STRING_LENGTH),
            name: $this->stringOrNull($profile['name'] ?? null, self::MAX_STRING_LENGTH),
            avatarUrl: $this->stringOrNull($profile['avatar'] ?? null, self::MAX_URL_LENGTH),
            about: $this->stringOrNull($profile['about'] ?? null, self::MAX_TEXT_LENGTH),
            raw: $body,
        );
    }

    /**
     * @param  array<mixed>  $body
     */
    private function revision(array $body): int
    {
        $revision = $body['revision'] ?? null;

        if (! is_int($revision) || $revision < 1) {
            throw UpstreamException::invalid('revision must be a positive integer, got '.$this->describe($revision));
        }

        return $revision;
    }

    /**
     * A display field that isn't a string or doesn't fit its column is treated as absent, so it
     * can't fail the write of valid likes; the profile keeps its last known value.
     */
    private function stringOrNull(mixed $value, int $maxLength): ?string
    {
        return is_string($value) && mb_strlen($value) <= $maxLength ? $value : null;
    }

    private function describe(mixed $value): string
    {
        return mb_strimwidth((string) json_encode($value), 0, 50, '…');
    }
}
