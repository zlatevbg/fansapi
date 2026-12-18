<?php

namespace App\Actions\Refresh;

use App\Models\Profile;

/**
 * Give a claim back without recording a failure: the job ran out of time before it could call the
 * upstream (queue lag, account pause, concurrency limit), which says nothing about the profile.
 * The profile is due again at once, so the scheduler queues it when its account has capacity.
 */
class ReleaseProfileClaimAction
{
    public function execute(int $profileId, string $claimToken): void
    {
        Profile::whereKey($profileId)
            ->where('claim_token', $claimToken)
            ->update(['claim_token' => null, 'queued_at' => null, 'next_refresh_at' => now()]);
    }
}
