<?php

namespace App\DTO;

use App\Enums\RefreshOutcome;
use App\Models\Account;

/**
 * Refresh health of one account over a window (or one workload run).
 */
final readonly class AccountRefreshMetrics
{
    /**
     * @param  array<string, int>  $outcomes  Attempt count per RefreshOutcome value.
     */
    public function __construct(
        public Account $account,
        public array $outcomes,
        public int $pendingRefreshes,
        public ?int $oldestWaitingSeconds,
        public int $cooldownSeconds,
        public ?RefreshOutcome $cooldownReason,
    ) {}

    /** Upstream calls made (one attempt row each). */
    public function attempts(): int
    {
        return array_sum($this->outcomes);
    }

    /** Attempts that left the profile confirmed current: succeeded or unchanged. */
    public function successfulRefreshes(): int
    {
        return ($this->outcomes[RefreshOutcome::Succeeded->value] ?? 0) + ($this->outcomes[RefreshOutcome::Unchanged->value] ?? 0);
    }

    public function attemptsPerSuccess(): ?float
    {
        $successes = $this->successfulRefreshes();

        return $successes === 0 ? null : round($this->attempts() / $successes, 2);
    }
}
