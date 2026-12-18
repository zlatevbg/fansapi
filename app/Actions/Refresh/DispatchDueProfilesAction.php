<?php

namespace App\Actions\Refresh;

use App\Enums\LogChannel;
use App\Enums\LogEvent;
use App\Jobs\FetchProfileJob;
use App\Models\Account;
use App\Models\Profile;
use App\Services\AccountCooldowns;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Claim due profiles and dispatch a job for each. Claimed rows are no longer due (see
 * Profile::claimColumns()), so pending work is never queued twice. Accounts in cooldown are skipped,
 * and each account gets at most its own share of the batch, so one backlogged account cannot starve
 * the others.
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
        $remaining = $limit;

        // Random order: when the batch runs out, a different account goes short each tick.
        $accounts = Account::whereNotIn('id', $pausedAccountIds)->inRandomOrder()->get(['id', 'max_concurrency']);

        foreach ($accounts as $account) {
            if ($remaining <= 0) {
                break;
            }

            // One account at a time, so the scan stays inside the (account_id, next_refresh_at) index.
            $remaining -= Profile::where('account_id', $account->id)
                ->due()
                ->orderBy('next_refresh_at')
                ->limit(min($remaining, $account->max_concurrency * config('fansapi.refresh.dispatch_claims_per_slot')))
                // One unique token per row; the batch prefix finds this tick's claims below.
                ->update(Profile::claimColumns(DB::raw("CONCAT('{$batch}', ':', `id`)")));
        }

        $claimed = Profile::where('claim_token', 'like', "{$batch}:%")->get(['id', 'account_id', 'claim_token']);

        foreach ($claimed as $profile) {
            FetchProfileJob::dispatch($profile->id, $profile->account_id, $profile->claim_token);
        }

        Log::channel(LogChannel::Refresh->value)->info(LogEvent::DispatchDue->value, [
            'dispatched' => $claimed->count(),
            'paused_account_ids' => $pausedAccountIds,
        ]);

        return $claimed->count();
    }
}
