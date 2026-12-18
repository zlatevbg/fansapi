<?php

namespace App\Actions\Refresh;

use App\Enums\RefreshOutcome;
use App\Exceptions\UpstreamException;
use App\Models\Profile;
use App\Models\ProfileRefreshAttempt;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;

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
            'workload_run' => Context::get('workload_run'),
            'started_at' => now(),
        ]);
        $profile->update(['last_attempted_at' => now()]);
        Context::add('attempt_id', $attempt->id);
        Log::channel('refresh')->info('refresh.attempt.started');

        $source = $this->container->make($profile->account->driver->sourceClass());
        $startedAt = hrtime(true);

        try {
            $snapshot = $source->fetch($profile);
        } catch (UpstreamException $exception) {
            $this->finish($attempt, $exception->outcome, $startedAt, $exception->httpStatus, error: $exception->getMessage());

            throw $exception;
        }

        $outcome = $this->applySnapshot->execute($profile->id, $claimToken, $snapshot);
        $this->finish($attempt, $outcome, $startedAt, 200, revision: $snapshot->revision);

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
            'error' => $error === null ? null : mb_strimwidth($error, 0, 490, '…'),
            'finished_at' => now(),
        ]);

        Log::channel('refresh')->log($outcome->isSuccessfulRefresh() || $outcome === RefreshOutcome::Stale ? 'info' : 'warning', 'refresh.attempt.finished', [
            'outcome' => $outcome->value,
            'http_status' => $httpStatus,
            'revision' => $revision,
            'duration_ms' => $attempt->duration_ms,
            'error' => $attempt->error,
        ]);
    }
}
