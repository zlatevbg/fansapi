<?php

namespace App\Enums;

/**
 * The result of one upstream call, and the reason stored when a refresh gives up.
 */
enum RefreshOutcome: string
{
    /** Newer revision accepted and stored. */
    case Succeeded = 'succeeded';

    /** Same revision as stored: the stored data is confirmed current. */
    case Unchanged = 'unchanged';

    /** Older revision than stored: ignored, stored data kept. */
    case Stale = 'stale';

    case RateLimited = 'rate_limited';
    case ServerError = 'server_error';
    case Timeout = 'timeout';
    case InvalidResponse = 'invalid_response';
    case AuthFailed = 'auth_failed';
    case PermanentFailure = 'permanent_failure';

    /** Only a failure reason: the retry window or exception budget ran out. */
    case RetriesExhausted = 'retries_exhausted';

    public function isSuccessfulRefresh(): bool
    {
        return $this === self::Succeeded || $this === self::Unchanged;
    }
}
