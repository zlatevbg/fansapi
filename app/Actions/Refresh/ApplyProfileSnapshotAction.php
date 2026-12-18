<?php

namespace App\Actions\Refresh;

use App\DTO\ProfileSnapshot;
use App\Enums\RefreshOutcome;
use App\Enums\RefreshTier;
use App\Models\Profile;
use Illuminate\Support\Facades\DB;

/**
 * Store a validated snapshot unless the profile already holds the same or a newer revision.
 * The row lock serialises concurrent writers; the revision decides who wins, not arrival order.
 */
class ApplyProfileSnapshotAction
{
    /** Rerun the transaction on a deadlock instead of losing the fetched data. */
    public const int DEADLOCK_ATTEMPTS = 3;

    public function execute(int $profileId, string $claimToken, ProfileSnapshot $snapshot): RefreshOutcome
    {
        return DB::transaction(function () use ($profileId, $claimToken, $snapshot): RefreshOutcome {
            $profile = Profile::whereKey($profileId)->lockForUpdate()->firstOrFail();

            $outcome = match (true) {
                $profile->revision === null, $snapshot->revision > $profile->revision => RefreshOutcome::Succeeded,
                $snapshot->revision === $profile->revision => RefreshOutcome::Unchanged,
                default => RefreshOutcome::Stale,
            };

            $changes = match ($outcome) {
                // A display field the response left out keeps its last known value.
                RefreshOutcome::Succeeded => array_filter([
                    'upstream_id' => $snapshot->upstreamId,
                    'name' => $snapshot->name,
                    'avatar_url' => $snapshot->avatarUrl,
                    'about' => $snapshot->about,
                ], fn (?string $value) => $value !== null) + [
                    'likes' => $snapshot->likes,
                    'revision' => $snapshot->revision,
                    'raw' => $snapshot->raw,
                    'last_refreshed_at' => now(),
                    'consecutive_failures' => 0,
                ],
                RefreshOutcome::Unchanged => ['last_refreshed_at' => now(), 'consecutive_failures' => 0],
                default => [],
            };

            // Only the job that owns the claim ends it. A job whose claim was reclaimed may still
            // store newer data, but scheduling belongs to the current owner.
            if ($profile->claim_token === $claimToken) {
                $likes = $changes['likes'] ?? $profile->likes ?? 0;
                $changes += Profile::releaseColumns(now()->addHours(RefreshTier::fromLikes($likes)->intervalHours()));
            }

            $profile->update($changes);

            return $outcome;
        }, attempts: self::DEADLOCK_ATTEMPTS);
    }
}
