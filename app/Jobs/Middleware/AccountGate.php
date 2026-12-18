<?php

namespace App\Jobs\Middleware;

use App\Jobs\FetchProfileJob;
use App\Models\Account;
use App\Services\AccountCooldowns;
use Closure;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;

/**
 * Keeps one account from using up the workers. A job whose account is cooling down, or already has
 * max_concurrency refreshes in flight, is released without calling the upstream or sleeping.
 */
class AccountGate
{
    public function __construct(private readonly AccountCooldowns $cooldowns) {}

    public function handle(FetchProfileJob $job, Closure $next): void
    {
        Context::add($job->logContext());

        $account = Account::find($job->accountId);

        if ($account === null) {
            $next($job);

            return;
        }

        if ($this->cooldowns->remainingSeconds($account->id) > 0) {
            $this->defer($job, $this->cooldowns->releaseDelay($account), $this->cooldowns->reason($account->id)?->value ?? 'cooldown');

            return;
        }

        Redis::funnel("refresh:funnel:account:{$account->id}")
            ->limit($account->max_concurrency)
            // Safety TTL for a slot whose worker died: longer than the job may run.
            ->releaseAfter(FetchProfileJob::TIMEOUT + 30)
            // Never wait for a slot inside the worker.
            ->block(0)
            ->then(
                fn () => $next($job),
                fn () => $this->defer($job, random_int(1, $this->cooldowns->spread($account)), 'concurrency'),
            );
    }

    private function defer(FetchProfileJob $job, int $delay, string $reason): void
    {
        Log::channel('refresh')->info('refresh.job.deferred', ['reason' => $reason, 'delay' => $delay]);

        $job->release($delay);
    }
}
