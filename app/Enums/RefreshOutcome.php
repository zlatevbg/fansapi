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

    /** OnlyFans rejected the request signature: the signing rules rotated. Retrying signs with fresh rules. */
    case SignatureRejected = 'signature_rejected';

    case PermanentFailure = 'permanent_failure';

    /** Not an upstream answer: a bug or an infrastructure error (DB, Redis) during the attempt. */
    case UnexpectedError = 'unexpected_error';

    /** Only a failure reason: the retry window ran out after a failed upstream call. */
    case RetriesExhausted = 'retries_exhausted';

    public function isSuccessfulRefresh(): bool
    {
        return $this === self::Succeeded || $this === self::Unchanged;
    }

    /** The upstream is down or not answering: counts toward the account's outage breaker. */
    public function isOutage(): bool
    {
        return $this === self::ServerError || $this === self::Timeout;
    }
}
