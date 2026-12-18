<?php

namespace App\Jobs\Middleware;

use App\Enums\LogChannel;
use App\Enums\LogEvent;
use App\Jobs\FetchProfileJob;
use App\Models\Account;
use App\Services\AccountCooldowns;
use Closure;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;

/**
 * Keeps one account from using up the workers. A job whose account is cooling down is released at
 * once. One whose account already has max_concurrency refreshes in flight waits up to
 * SLOT_WAIT_SECONDS for a slot (a fast account frees one within milliseconds), then is released
 * without calling the upstream.
 */
class AccountGate
{
    /** A funnel slot outlives the longest job run by this much, then frees itself if the worker died. */
    private const int SLOT_TTL_MARGIN = 30;

    /**
     * The longest a worker waits for a slot, so one full account costs others at most this per pop.
     * Releasing at once instead would add at least 1 s (the queue's delay granularity) to every wait.
     */
    private const int SLOT_WAIT_SECONDS = 1;

    private const int SLOT_POLL_MS = 50;

    private const string FUNNEL_KEY_PREFIX = 'refresh:funnel:account:';

    private const string DEFER_COOLDOWN = 'cooldown';

    private const string DEFER_CONCURRENCY = 'concurrency';

    public function __construct(private readonly AccountCooldowns $cooldowns) {}

    public function handle(FetchProfileJob $job, Closure $next): void
    {
        Context::add($job->logContext());

        $account = Account::find($job->accountId);

        // Deleted account: its profiles went with it (cascade), so handle() ends the job as superseded.
        if ($account === null) {
            $next($job);

            return;
        }

        if ($this->cooldowns->remainingSeconds($account->id) > 0) {
            $this->defer($job, $this->cooldowns->releaseDelay($account), $this->cooldowns->reason($account->id)?->value ?? self::DEFER_COOLDOWN);

            return;
        }

        Redis::funnel(self::FUNNEL_KEY_PREFIX.$account->id)
            ->limit($account->max_concurrency)
            ->releaseAfter(FetchProfileJob::TIMEOUT + self::SLOT_TTL_MARGIN)
            ->block(self::SLOT_WAIT_SECONDS)
            ->sleep(self::SLOT_POLL_MS)
            ->then(
                fn () => $next($job),
                fn () => $this->defer($job, random_int(1, $this->cooldowns->spread($account)), self::DEFER_CONCURRENCY),
            );
    }

    private function defer(FetchProfileJob $job, int $delay, string $reason): void
    {
        Log::channel(LogChannel::Refresh->value)->info(LogEvent::JobDeferred->value, ['reason' => $reason, 'delay' => $delay]);

        $job->release($delay);
    }
}
