<?php

namespace App\Services;

use App\DTO\AccountRefreshMetrics;
use App\Models\Account;
use App\Models\Profile;
use App\Models\ProfileRefreshAttempt;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Per-account refresh numbers from the database: attempts by outcome, pending work and the age of
 * the oldest waiting refresh. Horizon cannot give the last one: jobs released for a cooldown sit in
 * Redis' delayed set, and profiles held back while an account is paused are not queued at all.
 */
class RefreshMetrics
{
    /** The window the dashboard and the API report on. */
    public const int WINDOW_MINUTES = 15;

    public function __construct(private readonly AccountCooldowns $cooldowns) {}

    /**
     * @return Collection<int, AccountRefreshMetrics>
     */
    public function forAccounts(CarbonInterface $since, ?string $workloadRun = null): Collection
    {
        $outcomes = ProfileRefreshAttempt::query()
            ->where('started_at', '>=', $since)
            ->whereNotNull('outcome')
            ->when($workloadRun !== null, fn ($query) => $query->where('workload_run', $workloadRun))
            ->groupBy('account_id', 'outcome')
            ->get(['account_id', 'outcome', DB::raw('COUNT(*) AS `attempts`')])
            ->groupBy('account_id');

        // A waiting refresh is either queued (claimed, waiting since queued_at) or due but not yet
        // queued (waiting since next_refresh_at; claiming moves next_refresh_at to the claim expiry).
        $waiting = Profile::query()
            ->where(fn ($query) => $query->whereNotNull('claim_token')->orWhere('next_refresh_at', '<=', now()))
            ->groupBy('account_id')
            ->get([
                'account_id',
                DB::raw('SUM(`claim_token` IS NOT NULL) AS `pending`'),
                DB::raw('MIN(COALESCE(`queued_at`, `next_refresh_at`)) AS `waiting_since`'),
            ])
            ->keyBy('account_id');

        return Account::orderBy('name')->get()->map(function (Account $account) use ($outcomes, $waiting) {
            $waitingSince = $waiting->get($account->id)?->waiting_since;

            return new AccountRefreshMetrics(
                account: $account,
                outcomes: $outcomes->get($account->id, collect())->mapWithKeys(fn ($row) => [$row->outcome->value => (int) $row->attempts])->all(),
                pendingRefreshes: (int) $waiting->get($account->id)?->pending,
                oldestWaitingSeconds: $waitingSince === null ? null : (int) now()->diffInSeconds($waitingSince, absolute: true),
                cooldownSeconds: $this->cooldowns->remainingSeconds($account->id),
                cooldownReason: $this->cooldowns->reason($account->id),
            );
        });
    }
}
