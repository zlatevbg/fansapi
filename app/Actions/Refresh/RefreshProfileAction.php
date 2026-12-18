<?php

namespace App\Actions\Refresh;

use App\Enums\ContextKey;
use App\Enums\LogChannel;
use App\Enums\LogEvent;
use App\Enums\RefreshOutcome;
use App\Exceptions\UpstreamException;
use App\Models\Profile;
use App\Models\ProfileRefreshAttempt;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Psr\Log\LogLevel;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * One refresh attempt: one upstream call, recorded as one ProfileRefreshAttempt row.
 */
class RefreshProfileAction
{
    public function __construct(
        private readonly Container $container,
        private readonly ApplyProfileSnapshotAction $applySnapshot,
    ) {}

    /**
     * @throws UpstreamException When the upstream call fails; the attempt is recorded first.
     */
    public function execute(Profile $profile, string $claimToken, ?string $jobUuid, int $jobAttempt): RefreshOutcome
    {
        $attempt = $profile->refreshAttempts()->create([
            'account_id' => $profile->account_id,
            'job_uuid' => $jobUuid,
            'job_attempt' => $jobAttempt,
            'workload_run' => Context::get(ContextKey::WorkloadRun->value),
            'started_at' => now(),
        ]);
        $profile->update(['last_attempted_at' => now()]);
        Context::add(ContextKey::AttemptId->value, $attempt->id);
        Log::channel(LogChannel::Refresh->value)->info(LogEvent::AttemptStarted->value);

        $source = $this->container->make($profile->account->driver->sourceClass());
        $startedAt = hrtime(true);

        try {
            $snapshot = $source->fetch($profile);
            $outcome = $this->applySnapshot->execute($profile->id, $claimToken, $snapshot);
        } catch (UpstreamException $exception) {
            $this->finish($attempt, $exception->outcome, $startedAt, $exception->httpStatus, error: $exception->getMessage());

            throw $exception;
        } catch (Throwable $exception) {
            // A bug or a DB/Redis error: close the attempt so it is counted, then let the job retry.
            $this->finish($attempt, RefreshOutcome::UnexpectedError, $startedAt, null, error: $exception->getMessage());

            throw $exception;
        }

        $this->finish($attempt, $outcome, $startedAt, Response::HTTP_OK, revision: $snapshot->revision);

        return $outcome;
    }

    private function finish(
        ProfileRefreshAttempt $attempt,
        RefreshOutcome $outcome,
        int $startedAt,
        ?int $httpStatus,
        ?int $revision = null,
        ?string $error = null,
    ): void {
        $attempt->update([
            'outcome' => $outcome,
            'http_status' => $httpStatus,
            'revision' => $revision,
            'duration_ms' => intdiv(hrtime(true) - $startedAt, 1_000_000),
            'error' => $error === null ? null : Str::limit($error, ProfileRefreshAttempt::ERROR_MAX_LENGTH - 1, '…'),
            'finished_at' => now(),
        ]);

        $level = $outcome->isSuccessfulRefresh() || $outcome === RefreshOutcome::Stale ? LogLevel::INFO : LogLevel::WARNING;

        Log::channel(LogChannel::Refresh->value)->log($level, LogEvent::AttemptFinished->value, [
            'outcome' => $outcome->value,
            'http_status' => $httpStatus,
            'revision' => $revision,
            'duration_ms' => $attempt->duration_ms,
            'error' => $attempt->error,
        ]);
    }
}
