<?php

namespace App\Models;

use App\Enums\RefreshOutcome;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\WithoutTimestamps;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One upstream HTTP call made to refresh a profile.
 */
#[Fillable([
    'profile_id', 'account_id', 'job_uuid', 'job_attempt', 'workload_run', 'outcome', 'http_status',
    'revision', 'duration_ms', 'error', 'started_at', 'finished_at',
])]
#[WithoutTimestamps]
class ProfileRefreshAttempt extends Model
{
    /** Width of the `error` column, and of `profiles.last_failure_message`. */
    public const int ERROR_MAX_LENGTH = 500;

    /**
     * @return BelongsTo<Profile, $this>
     */
    public function profile(): BelongsTo
    {
        return $this->belongsTo(Profile::class);
    }

    protected function casts(): array
    {
        return [
            'outcome' => RefreshOutcome::class,
            'job_attempt' => 'integer',
            'http_status' => 'integer',
            'revision' => 'integer',
            'duration_ms' => 'integer',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }
}
