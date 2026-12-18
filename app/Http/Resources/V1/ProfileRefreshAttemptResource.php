<?php

namespace App\Http\Resources\V1;

use App\Models\ProfileRefreshAttempt;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin ProfileRefreshAttempt
 */
class ProfileRefreshAttemptResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'outcome' => $this->outcome,
            'http_status' => $this->http_status,
            'revision' => $this->revision,
            'duration_ms' => $this->duration_ms,
            'job_uuid' => $this->job_uuid,
            'job_attempt' => $this->job_attempt,
            'error' => $this->error,
            'started_at' => $this->started_at,
            'finished_at' => $this->finished_at,
        ];
    }
}
