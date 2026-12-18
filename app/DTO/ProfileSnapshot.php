<?php

namespace App\DTO;

/**
 * A validated profile as returned by an upstream.
 */
final readonly class ProfileSnapshot
{
    /**
     * @param  array<string, mixed>  $raw  The full response body as received.
     */
    public function __construct(
        public string $username,
        public int $likes,
        public int $revision,
        public ?string $upstreamId,
        public ?string $name,
        public ?string $avatarUrl,
        public ?string $about,
        public array $raw,
    ) {}
}
