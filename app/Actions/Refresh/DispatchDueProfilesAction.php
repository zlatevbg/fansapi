<?php

namespace App\Actions\Refresh;

use App\Jobs\FetchProfileJob;
use App\Models\Account;
use App\Models\Profile;
use App\Services\AccountCooldowns;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Claim due profiles in one UPDATE and dispatch a job for each. Profiles with a pending refresh
 * and accounts in cooldown are skipped in SQL, so pending work is never queued twice.
 */
class DispatchDueProfilesAction
{
    public function __construct(private readonly AccountCooldowns $cooldowns) {}

    /**
     * @return int The number of jobs dispatched.
     */
    public function execute(int $limit): int
    {
        $batch = (string) Str::uuid();
        $pausedAccountIds = $this->cooldowns->accountsInCooldown(Account::pluck('id'));

        Profile::query()
            ->due()
            ->claimable()
            ->whereNotIn('account_id', $pausedAccountIds)
            ->orderBy('next_refresh_at')
            ->limit($limit)
            ->update([
                // One unique token per row; the batch prefix finds this tick's claims below.
                'claim_token' => DB::raw("CONCAT('{$batch}', ':', `id`)"),
                'queued_at' => now(),
            ]);

        $claimed = Profile::where('claim_token', 'like', "{$batch}:%")->get(['id', 'account_id', 'claim_token']);

        foreach ($claimed as $profile) {
            FetchProfileJob::dispatch($profile->id, $profile->account_id, $profile->claim_token);
        }

        Log::channel('refresh')->info('refresh.dispatch.due', [
            'dispatched' => $claimed->count(),
            'paused_account_ids' => $pausedAccountIds,
        ]);

        return $claimed->count();
    }
}
