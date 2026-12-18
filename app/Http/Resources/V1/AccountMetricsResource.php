<?php

namespace App\Http\Resources\V1;

use App\DTO\AccountRefreshMetrics;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin AccountRefreshMetrics
 */
class AccountMetricsResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'name' => $this->account->name,
            'driver' => $this->account->driver,
            'max_concurrency' => $this->account->max_concurrency,
            'paused_for_seconds' => $this->cooldownSeconds,
            'pause_reason' => $this->cooldownReason,
            'pending_refreshes' => $this->pendingRefreshes,
            'oldest_waiting_seconds' => $this->oldestWaitingSeconds,
            'attempts' => $this->attempts(),
            'successful_refreshes' => $this->successfulRefreshes(),
            'attempts_per_success' => $this->attemptsPerSuccess(),
            'outcomes' => (object) $this->outcomes,
        ];
    }
}
