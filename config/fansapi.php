<?php

$retryFor = (int) env('REFRESH_RETRY_FOR', 300);
$queueRetryAfter = (int) env('REDIS_QUEUE_RETRY_AFTER', 90);
$outageCooldown = (int) env('REFRESH_OUTAGE_COOLDOWN', 30);
// How long the outage count outlives the breaker's pause, so the first failure after it reopens it.
$outageWindowMargin = 30;

return [

    'test_user_password' => env('TEST_USER_PASSWORD', 'password'),

    /*
    | Profile refresh settings. The timeouts must stay strictly ordered:
    |
    |   http_timeout (10 s) < job timeout (30 s, FetchProfileJob) < queue retry_after (90 s) < claim_ttl
    |
    | so an upstream stall is classified by the HTTP client, a stuck job is killed before Redis hands it
    | to another worker, and a claim is only reclaimed once no run of its job can still be in flight.
    */
    'refresh' => [
        'http_connect_timeout' => 3,
        'http_timeout' => 10,

        // How long a refresh keeps trying, measured from when it was queued, waiting included (EnforceRetryWindow).
        'retry_for' => $retryFor,

        // A job can run until retry_for + one queue retry_after (worker died just before the deadline).
        'claim_ttl' => $retryFor + $queueRetryAfter + 60,

        // Account cooldown after a 429 without Retry-After: a random number of seconds in this range.
        'rate_limit_cooldown' => [
            'min' => (int) env('REFRESH_RATE_LIMIT_COOLDOWN_MIN', 5),
            'max' => (int) env('REFRESH_RATE_LIMIT_COOLDOWN_MAX', 15),
        ],

        // Account cooldown after 401/403 (bad credentials or stale signing rules).
        'auth_cooldown' => (int) env('REFRESH_AUTH_COOLDOWN', 300),

        // Circuit breaker: after `threshold` 5xx/timeouts in a row (each within `window` s of the last),
        // pause the account for `cooldown` s instead of letting every job burn its retries. The window
        // outlasts the cooldown, so the count survives the pause and the first failure after it reopens.
        'outage_breaker' => [
            'threshold' => (int) env('REFRESH_OUTAGE_THRESHOLD', 5),
            'window' => $outageCooldown + $outageWindowMargin,
            'cooldown' => $outageCooldown,
        ],

        // Minimum width of the random window used to spread released jobs of one account.
        'release_spread_min' => 5,

        // Delay before a profile is retried after a refresh gave up: base * 2^(failures - 1), capped.
        'failure_backoff' => [
            'base' => 60,
            'max' => 6 * 3600,
        ],

        // Profiles claimed per scheduler tick (every minute), in total and per account. The per-account
        // cap is max_concurrency × dispatch_claims_per_slot (~1 refresh per slot per second), so one
        // backlogged account cannot take the whole batch.
        'dispatch_batch_size' => (int) env('REFRESH_DISPATCH_BATCH_SIZE', 500),
        'dispatch_claims_per_slot' => 60,
    ],

];
