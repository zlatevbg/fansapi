<?php

namespace App\Actions\Refresh;

use App\Enums\LogChannel;
use App\Enums\RefreshOutcome;
use App\Models\Profile;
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
                Log::channel(LogChannel::Refresh->value)->info('refresh.job.superseded', ['profile_id' => $profileId, 'stage' => 'failed']);

                return;
            }

            $failures = $profile->consecutive_failures + 1;
            $backoff = min(
                config('fansapi.refresh.failure_backoff.base') * 2 ** ($failures - 1),
                config('fansapi.refresh.failure_backoff.max'),
            );

            $profile->update([
                'last_failed_at' => now(),
                'last_failure_reason' => $reason,
                'last_failure_message' => Str::limit($message, 490),
                'consecutive_failures' => $failures,
                'next_refresh_at' => now()->addSeconds($backoff),
                'claim_token' => null,
                'queued_at' => null,
            ]);
        }, attempts: ApplyProfileSnapshotAction::DEADLOCK_ATTEMPTS);
    }
}
