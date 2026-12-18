<?php

namespace App\Jobs\Middleware;

use App\Actions\Refresh\ReleaseProfileClaimAction;
use App\Enums\LogChannel;
use App\Enums\LogEvent;
use App\Enums\RefreshOutcome;
use App\Jobs\FetchProfileJob;
use App\Models\Profile;
use App\Models\ProfileRefreshAttempt;
use Closure;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Support\Facades\Log;

/**
 * Ends a refresh once fansapi.refresh.retry_for has passed since it was queued. Runs before
 * AccountGate, because a job waiting for its account keeps being released and never reaches handle().
 *
 * In place of Laravel's retryUntil: there the worker fails an expired job before any of our code
 * runs, so jobs that only waited (queue lag, account pause, concurrency limit) would show up as
 * failed in Horizon and hide the real failures.
 */
class EnforceRetryWindow
{
    public function __construct(private readonly ReleaseProfileClaimAction $releaseClaim) {}

    public function handle(FetchProfileJob $job, Closure $next): void
    {
        $profile = Profile::find($job->profileId, ['id', 'claim_token', 'queued_at']);

        // Not this job's claim (any more): handle() logs it as superseded and stops.
        if ($profile?->claim_token !== $job->claimToken || $profile->queued_at->addSeconds(config('fansapi.refresh.retry_for'))->isFuture()) {
            $next($job);

            return;
        }

        $lastOutcome = $this->lastAttemptOutcome($job);

        // Only waited, or only rate limited: that says nothing about the profile. Not a failure.
        if ($lastOutcome === null || $lastOutcome === RefreshOutcome::RateLimited) {
            Log::channel(LogChannel::Refresh->value)->warning(LogEvent::JobExpired->value, ['last_outcome' => $lastOutcome?->value]);
            $this->releaseClaim->execute($job->profileId, $job->claimToken);
            $job->delete();

            return;
        }

        $job->fail(new MaxAttemptsExceededException("Retry window passed; last attempt: {$lastOutcome->value}"));
    }

    private function lastAttemptOutcome(FetchProfileJob $job): ?RefreshOutcome
    {
        $jobUuid = $job->job?->uuid();

        if ($jobUuid === null) {
            return null;
        }

        $lastAttempt = ProfileRefreshAttempt::where('job_uuid', $jobUuid)->latest('id')->first();

        // An attempt without an outcome was cut short: the worker was killed mid-request.
        return $lastAttempt === null ? null : ($lastAttempt->outcome ?? RefreshOutcome::Timeout);
    }
}
