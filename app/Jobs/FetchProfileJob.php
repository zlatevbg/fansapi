<?php

namespace App\Jobs;

use App\Actions\Refresh\MarkProfileRefreshFailedAction;
use App\Actions\Refresh\RefreshProfileAction;
use App\Enums\LogChannel;
use App\Enums\LogEvent;
use App\Enums\QueueName;
use App\Enums\RefreshOutcome;
use App\Exceptions\UpstreamException;
use App\Jobs\Middleware\AccountGate;
use App\Jobs\Middleware\EnforceRetryWindow;
use App\Models\Account;
use App\Models\Profile;
use App\Services\AccountCooldowns;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\CountCrashesAsExceptions;
use Illuminate\Queue\Attributes\MaxExceptions;
use Illuminate\Queue\Attributes\Queue;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Refresh one profile. The job owns the profile's claim (claimToken) until it succeeds or gives up.
 *
 * Failure handling:
 *  - 429: pause the whole account (AccountCooldowns) and release; bounded by the retry window, not by tries.
 *  - 5xx / timeout / rejected OnlyFans signature: throw, retried with jittered backoff, at most
 *    MaxExceptions times. 5xx and timeouts also feed the account's outage breaker.
 *  - 401/403: pause the account for longer, then fail.
 *  - other 4xx / invalid body: fail now; retrying cannot fix it.
 *  - retry window (fansapi.refresh.retry_for since queued) over: EnforceRetryWindow hands the claim
 *    back if the job only waited, or fails it if its last upstream call failed.
 * Stored profile data is only written from a validated snapshot with a newer revision.
 */
#[Queue(QueueName::Refresh)]
#[Timeout(self::TIMEOUT)]
// Unlimited tries: releases while waiting for the account are not failures. MaxExceptions bounds
// real errors, EnforceRetryWindow bounds the time.
#[Tries(0)]
#[MaxExceptions(3)]
#[CountCrashesAsExceptions]
class FetchProfileJob implements ShouldQueue
{
    use Queueable;

    public const int TIMEOUT = 30;

    public function __construct(
        public int $profileId,
        public int $accountId,
        public string $claimToken,
    ) {}

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [app(EnforceRetryWindow::class), app(AccountGate::class)];
    }

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        // Jittered so jobs that failed together do not retry together.
        return [random_int(2, 6), random_int(8, 16)];
    }

    /**
     * Horizon only auto-tags Eloquent models; this job carries IDs, so tag it to search by account or profile.
     *
     * @return list<string>
     */
    public function tags(): array
    {
        return ["account:{$this->accountId}", "profile:{$this->profileId}"];
    }

    public function handle(RefreshProfileAction $refresh, AccountCooldowns $cooldowns): void
    {
        Context::add($this->logContext());

        $profile = Profile::with('account')->find($this->profileId);

        if ($profile?->claim_token !== $this->claimToken) {
            Log::channel(LogChannel::Refresh->value)->info(LogEvent::JobSuperseded->value, ['stage' => 'start']);

            return;
        }

        try {
            $refresh->execute($profile, $this->claimToken, $this->job?->uuid(), $this->attempts());
            $cooldowns->recordUpstreamResponse($profile->account_id);
        } catch (UpstreamException $exception) {
            $this->handleUpstreamFailure($exception, $profile->account, $cooldowns);
        }
    }

    public function failed(?Throwable $exception): void
    {
        Context::add($this->logContext());
        $message = $exception?->getMessage();

        // TimeoutExceededException extends MaxAttemptsExceededException, so check it first.
        $reason = match (true) {
            $exception instanceof UpstreamException => $exception->outcome,
            $exception instanceof TimeoutExceededException => RefreshOutcome::Timeout,
            $exception instanceof MaxAttemptsExceededException => RefreshOutcome::RetriesExhausted,
            default => RefreshOutcome::UnexpectedError,
        };

        Log::channel(LogChannel::Refresh->value)->error(LogEvent::JobFailed->value, ['reason' => $reason->value, 'error' => $message]);

        app(MarkProfileRefreshFailedAction::class)->execute($this->profileId, $this->claimToken, $reason, $message ?? $reason->value);
    }

    /**
     * @return array<string, mixed>
     */
    public function logContext(): array
    {
        return [
            'account_id' => $this->accountId,
            'profile_id' => $this->profileId,
            'job_uuid' => $this->job?->uuid(),
            'job_attempt' => $this->job === null ? null : $this->attempts(),
        ];
    }

    private function handleUpstreamFailure(UpstreamException $exception, Account $account, AccountCooldowns $cooldowns): void
    {
        if ($exception->outcome->isOutage()) {
            $cooldowns->recordOutageFailure($account->id, $exception->outcome);
        } else {
            $cooldowns->recordUpstreamResponse($account->id);
        }

        match ($exception->outcome) {
            RefreshOutcome::RateLimited => $this->waitForRateLimit($exception, $account, $cooldowns),
            RefreshOutcome::AuthFailed => $this->pauseAccountAndFail($exception, $account, $cooldowns),
            RefreshOutcome::ServerError, RefreshOutcome::Timeout, RefreshOutcome::SignatureRejected => throw $exception,
            default => $this->fail($exception),
        };
    }

    private function waitForRateLimit(UpstreamException $exception, Account $account, AccountCooldowns $cooldowns): void
    {
        $cooldowns->extend($account->id, $exception->retryAfter ?? random_int(
            config('fansapi.refresh.rate_limit_cooldown.min'),
            config('fansapi.refresh.rate_limit_cooldown.max'),
        ), RefreshOutcome::RateLimited);

        $delay = $cooldowns->releaseDelay($account);
        Log::channel(LogChannel::Refresh->value)->info(LogEvent::JobDeferred->value, ['reason' => RefreshOutcome::RateLimited->value, 'delay' => $delay]);
        $this->release($delay);
    }

    private function pauseAccountAndFail(UpstreamException $exception, Account $account, AccountCooldowns $cooldowns): void
    {
        $cooldowns->extend($account->id, config('fansapi.refresh.auth_cooldown'), RefreshOutcome::AuthFailed);
        $this->fail($exception);
    }
}
