<?php

namespace App\Services;

use App\Enums\RefreshOutcome;
use App\Models\Account;
use App\Models\Profile;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Redis\Connections\Connection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;

/**
 * Per-account pause shared by every job and worker: after a 429, an auth failure or an outage
 * (too many 5xx/timeouts in a row), no job of the account calls the upstream until the cooldown
 * ends. A Redis key whose expiry is the end time.
 *
 * The outage counter makes this a circuit breaker: open = cooldown running, half-open = the
 * cooldown ended and the counter is still above the threshold, so one more failure reopens it.
 */
class AccountCooldowns
{
    private const string KEY_PREFIX = 'refresh:cooldown:account:';

    private const string OUTAGE_KEY_PREFIX = 'refresh:outage:account:';

    private const int BACKLOG_CACHE_SECONDS = 5;

    public function __construct(private readonly Repository $cache) {}

    /**
     * Start a cooldown, or extend the current one. Never shortens it: a short Retry-After that
     * arrives after a long one must not let the account back in early.
     */
    public function extend(int $accountId, int $seconds, RefreshOutcome $reason): void
    {
        $key = $this->key($accountId);
        $until = now()->addSeconds(max(1, $seconds))->getTimestampMs();
        $redis = $this->redis();

        $started = $redis->set($key, $reason->value, ['NX', 'PXAT' => $until]);
        $extended = ! $started && $redis->pexpireAt($key, $until, 'GT');

        if ($extended) {
            $redis->set($key, $reason->value, ['XX', 'KEEPTTL']);
        }

        if ($started || $extended) {
            Log::channel('refresh')->warning('refresh.account.cooldown', [
                'account_id' => $accountId,
                'reason' => $reason->value,
                'seconds' => $seconds,
            ]);
        }
    }

    /**
     * Count a 5xx or timeout. Failures more than outage_breaker.window seconds apart don't add up.
     */
    public function recordOutageFailure(int $accountId, RefreshOutcome $outcome): void
    {
        $key = self::OUTAGE_KEY_PREFIX.$accountId;
        $redis = $this->redis();
        $failures = $redis->incr($key);
        $redis->expire($key, config('fansapi.refresh.outage_breaker.window'));

        if ($failures >= config('fansapi.refresh.outage_breaker.threshold')) {
            $this->extend($accountId, config('fansapi.refresh.outage_breaker.cooldown'), $outcome);
        }
    }

    /**
     * The upstream answered with something other than a 5xx: the failures are no longer consecutive.
     */
    public function recordUpstreamResponse(int $accountId): void
    {
        $this->redis()->del(self::OUTAGE_KEY_PREFIX.$accountId);
    }

    public function remainingSeconds(int $accountId): int
    {
        $milliseconds = $this->redis()->pttl($this->key($accountId));

        return $milliseconds > 0 ? (int) ceil($milliseconds / 1000) : 0;
    }

    public function reason(int $accountId): ?RefreshOutcome
    {
        $reason = $this->redis()->get($this->key($accountId));

        return $reason === false ? null : RefreshOutcome::tryFrom($reason);
    }

    /**
     * @param  iterable<int>  $accountIds
     * @return list<int>
     */
    public function accountsInCooldown(iterable $accountIds): array
    {
        // ponytail: one PTTL per account; a sorted set of cooldown end times scales past ~10k accounts.
        return collect($accountIds)->filter(fn (int $id) => $this->remainingSeconds($id) > 0)->values()->all();
    }

    /**
     * How long to park a job of this account: the rest of the cooldown plus a random spread, so the
     * account's backlog wakes up over a window instead of all at once when the cooldown ends.
     */
    public function releaseDelay(Account $account): int
    {
        return $this->remainingSeconds($account->id) + random_int(0, $this->spread($account));
    }

    /**
     * Seconds needed to drain the account's pending refreshes through its concurrency limit,
     * assuming ~1 s per refresh, and at least release_spread_min.
     */
    public function spread(Account $account): int
    {
        $backlog = $this->cache->remember(
            "refresh:backlog:account:{$account->id}",
            self::BACKLOG_CACHE_SECONDS,
            fn () => Profile::where('account_id', $account->id)->whereNotNull('claim_token')->count(),
        );

        return max(config('fansapi.refresh.release_spread_min'), (int) ceil($backlog / max(1, $account->max_concurrency)));
    }

    private function key(int $accountId): string
    {
        return self::KEY_PREFIX.$accountId;
    }

    /**
     * The raw phpredis client: SET … PXAT and PEXPIREAT … GT need its option syntax. It still applies the key prefix.
     */
    private function redis(): \Redis
    {
        /** @var Connection $connection */
        $connection = Redis::connection();

        return $connection->client();
    }
}
