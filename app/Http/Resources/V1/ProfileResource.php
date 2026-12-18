<?php

namespace App\Http\Resources\V1;

use App\Models\Profile;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Profile
 */
class ProfileResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'username' => $this->username,
            'name' => $this->name,
            'avatar_url' => $this->avatar_url,
            'about' => $this->about,
            'upstream_id' => $this->upstream_id,
            'likes' => $this->likes,
            'revision' => $this->revision,
            'account' => $this->whenLoaded('account', fn () => $this->account->name),
            'refresh' => [
                'pending' => $this->claim_token !== null,
                'queued_at' => $this->queued_at,
                'last_attempted_at' => $this->last_attempted_at,
                'last_succeeded_at' => $this->last_refreshed_at,
                'last_failed_at' => $this->last_failed_at,
                'last_failure_reason' => $this->last_failure_reason,
                'last_failure_message' => $this->last_failure_message,
                'consecutive_failures' => $this->consecutive_failures,
                'next_refresh_at' => $this->next_refresh_at,
            ],
            'attempts' => ProfileRefreshAttemptResource::collection($this->whenLoaded('refreshAttempts')),
        ];
    }
}
