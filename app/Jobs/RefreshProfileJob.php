<?php

namespace App\Jobs;

use App\Actions\Refresh\RequestProfileRefreshAction;
use App\Models\Profile;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Rollout shim, kept for one release: jobs queued by the old code are stored as
 * RefreshProfileJob(int $profileId) and still sit on the `default` queue after the deploy.
 * Instead of running the old logic, each one requests a refresh the new way (claim + FetchProfileJob).
 *
 * Remove once no RefreshProfileJob payloads remain on any queue (Horizon: search the class name).
 */
class RefreshProfileJob implements ShouldQueue
{
    use Queueable;

    public function __construct(public int $profileId) {}

    public function handle(RequestProfileRefreshAction $requestRefresh): void
    {
        $profile = Profile::find($this->profileId);

        if ($profile !== null) {
            $requestRefresh->execute($profile);
        }
    }
}
