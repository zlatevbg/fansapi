<?php

namespace App\Services;

use App\Enums\LogChannel;
use App\Enums\LogEvent;
use App\Enums\RefreshOutcome;
use App\Models\Account;
use App\Models\Profile;
use App\Models\ProfileRefreshAttempt;
use Illuminate\Contracts\Cache\Repository;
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

    private const string DRAIN_CACHE_KEY_PREFIX = 'refresh:drain:account:';

    private const int BACKLOG_CACHE_SECONDS = 5;

    /** Recent attempts used to estimate how long one refresh of the account takes. */
    private const int DURATION_SAMPLE_SECONDS = 300;

    /** The estimate before the account has any recent attempts. */
    private const float DEFAULT_REFRESH_SECONDS = 1.0;

    /**
     * Start or lengthen a cooldown in one step: set reason and TTL only if no longer cooldown is
     * running. KEYS[1] = cooldown key, ARGV[1] = reason, ARGV[2] = duration in ms. Returns 1 if set.
     */
    private const string EXTEND_SCRIPT = <<<'LUA'
        if redis.call('PTTL', KEYS[1]) >= tonumber(ARGV[2]) then
            return 0
        end
        redis.call('SET', KEYS[1], ARGV[1], 'PX', ARGV[2])
        return 1
        LUA;

    public function __construct(private readonly Repository $cache) {}

    /**
     * Start a cooldown, or extend the current one. Never shortens it: a short Retry-After that
     * arrives after a long one must not let the account back in early.
     */
    public function extend(int $accountId, int $seconds, RefreshOutcome $reason): void
    {
        // Lua: checking the running cooldown and replacing it must be one step, or a cooldown that
        // expires in between is lost (and the reason could be written without the TTL).
        $changed = Redis::eval(self::EXTEND_SCRIPT, 1, $this->key($accountId), $reason->value, max(1, $seconds) * 1000);

        if ($changed === 1) {
            Log::channel(LogChannel::Refresh->value)->warning(LogEvent::AccountCooldown->value, [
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
        // MULTI/EXEC, so a worker dying between the two can't leave a counter that never expires.
        [$failures] = Redis::transaction(function (\Redis $redis) use ($key) {
            $redis->incr($key);
            $redis->expire($key, config('fansapi.refresh.outage_breaker.window'));
        });

        if ($failures >= config('fansapi.refresh.outage_breaker.threshold')) {
            $this->extend($accountId, config('fansapi.refresh.outage_breaker.cooldown'), $outcome);
        }
    }

    /**
     * The upstream answered with something other than a 5xx: the failures are no longer consecutive.
     */
    public function recordUpstreamResponse(int $accountId): void
    {
        Redis::del(self::OUTAGE_KEY_PREFIX.$accountId);
    }

    /**
     * End any cooldown and forget the outage count, e.g. before a repeatable workload run.
     */
    public function reset(int $accountId): void
    {
        Redis::del($this->key($accountId), self::OUTAGE_KEY_PREFIX.$accountId);
    }

    public function remainingSeconds(int $accountId): int
    {
        $milliseconds = Redis::pttl($this->key($accountId));

        return $milliseconds > 0 ? (int) ceil($milliseconds / 1000) : 0;
    }

    public function reason(int $accountId): ?RefreshOutcome
    {
        $reason = Redis::get($this->key($accountId));

        return $reason === null ? null : RefreshOutcome::tryFrom($reason);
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
     * Seconds the account needs to drain its pending refreshes through its concurrency limit, at its
     * recent average refresh duration, and at least release_spread_min. A fast account's jobs come
     * back within a second or two; a slow account's wait longer instead of churning the queue.
     */
    public function spread(Account $account): int
    {
        [$backlog, $averageSeconds] = $this->cache->remember(
            self::DRAIN_CACHE_KEY_PREFIX.$account->id,
            self::BACKLOG_CACHE_SECONDS,
            fn () => [
                Profile::where('account_id', $account->id)->whereNotNull('claim_token')->count(),
                $this->averageRefreshSeconds($account->id),
            ],
        );

        return max(config('fansapi.refresh.release_spread_min'), (int) ceil($backlog * $averageSeconds / max(1, $account->max_concurrency)));
    }

    private function averageRefreshSeconds(int $accountId): float
    {
        $averageMs = ProfileRefreshAttempt::where('account_id', $accountId)
            ->where('started_at', '>=', now()->subSeconds(self::DURATION_SAMPLE_SECONDS))
            ->avg('duration_ms');

        return $averageMs === null ? self::DEFAULT_REFRESH_SECONDS : $averageMs / 1000;
    }

    private function key(int $accountId): string
    {
        return self::KEY_PREFIX.$accountId;
    }
}
