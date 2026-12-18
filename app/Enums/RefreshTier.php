<?php

namespace App\Enums;

enum RefreshTier: string
{
    /** More than 100,000 likes. */
    case Hot = 'hot';

    /** 100,000 likes or fewer, including exactly 100,000. */
    case Standard = 'standard';

    private const int HOT_ABOVE_LIKES = 100_000;

    public static function fromLikes(int $likes): self
    {
        return $likes > self::HOT_ABOVE_LIKES ? self::Hot : self::Standard;
    }

    public function intervalHours(): int
    {
        return match ($this) {
            self::Hot => 24,
            self::Standard => 72,
        };
    }
}
