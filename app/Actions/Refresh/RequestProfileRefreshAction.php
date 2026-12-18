<?php

namespace App\Actions\Refresh;

use App\Enums\LogChannel;
use App\Enums\LogEvent;
use App\Jobs\FetchProfileJob;
use App\Models\Profile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Queue a refresh unless one is already pending. The claim is an atomic conditional UPDATE, so
 * concurrent requests (button, API, scheduler, workload) dispatch at most one job per profile.
 */
class RequestProfileRefreshAction
{
    /**
     * @return bool Whether a job was dispatched (false: a refresh is already pending).
     */
    public function execute(Profile $profile): bool
    {
        $claimToken = (string) Str::uuid();

        $claimed = Profile::whereKey($profile->id)
            ->claimable()
            ->update(Profile::claimColumns($claimToken));

        if ($claimed === 0) {
            return false;
        }

        FetchProfileJob::dispatch($profile->id, $profile->account_id, $claimToken);

        Log::channel(LogChannel::Refresh->value)->info(LogEvent::Requested->value, ['account_id' => $profile->account_id, 'profile_id' => $profile->id]);

        return true;
    }
}
