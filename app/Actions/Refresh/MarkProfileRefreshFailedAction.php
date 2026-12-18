<?php

namespace App\Actions\Refresh;

use App\Enums\LogChannel;
use App\Enums\LogEvent;
use App\Enums\RefreshOutcome;
use App\Models\Profile;
use App\Models\ProfileRefreshAttempt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Record that a refresh gave up. Stored profile data is never touched; the next attempt is pushed
 * out with exponential backoff so a broken profile is not retried every scheduler tick.
 */
class MarkProfileRefreshFailedAction
{
    public function execute(int $profileId, string $claimToken, RefreshOutcome $reason, string $message): void
    {
        DB::transaction(function () use ($profileId, $claimToken, $reason, $message): void {
            $profile = Profile::whereKey($profileId)->lockForUpdate()->first();

            if ($profile?->claim_token !== $claimToken) {
                Log::channel(LogChannel::Refresh->value)->info(LogEvent::JobSuperseded->value, ['profile_id' => $profileId, 'stage' => 'failed']);

                return;
            }

            $failures = $profile->consecutive_failures + 1;
            $backoff = min(
                config('fansapi.refresh.failure_backoff.base') * 2 ** ($failures - 1),
                config('fansapi.refresh.failure_backoff.max'),
            );

            $profile->update(Profile::releaseColumns(now()->addSeconds($backoff)) + [
                'last_failed_at' => now(),
                'last_failure_reason' => $reason,
                'last_failure_message' => Str::limit($message, ProfileRefreshAttempt::ERROR_MAX_LENGTH - 1, '…'),
                'consecutive_failures' => $failures,
            ]);
        }, attempts: ApplyProfileSnapshotAction::DEADLOCK_ATTEMPTS);
    }
}
