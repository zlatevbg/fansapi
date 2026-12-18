<?php

namespace App\Models;

use App\Enums\RefreshOutcome;
use Database\Factories\ProfileFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Laravel\Scout\Searchable;

#[Fillable([
    'account_id', 'username', 'upstream_id', 'name', 'avatar_url', 'about', 'likes', 'revision', 'raw',
    'next_refresh_at', 'queued_at', 'claim_token', 'last_attempted_at', 'last_refreshed_at',
    'last_failed_at', 'last_failure_reason', 'last_failure_message', 'consecutive_failures',
])]
class Profile extends Model
{
    /** @use HasFactory<ProfileFactory> */
    use HasFactory, Searchable;

    /**
     * @return BelongsTo<Account, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /**
     * @return HasMany<ProfileRefreshAttempt, $this>
     */
    public function refreshAttempts(): HasMany
    {
        return $this->hasMany(ProfileRefreshAttempt::class);
    }

    /**
     * Searched with the Scout database engine (LIKE on these columns).
     *
     * @return array<string, mixed>
     */
    public function toSearchableArray(): array
    {
        return [
            'username' => $this->username,
            'name' => $this->name,
        ];
    }

    /**
     * Not claimed by a pending refresh, or claimed so long ago that no run of that job can still be in flight.
     */
    #[Scope]
    protected function claimable(Builder $query): void
    {
        $query->where(fn (Builder $query) => $query
            ->whereNull('claim_token')
            ->orWhere('queued_at', '<', now()->subSeconds(config('fansapi.refresh.claim_ttl'))));
    }

    #[Scope]
    protected function due(Builder $query): void
    {
        $query->where('next_refresh_at', '<=', now());
    }

    protected function casts(): array
    {
        return [
            'likes' => 'integer',
            'revision' => 'integer',
            'raw' => 'array',
            'next_refresh_at' => 'datetime',
            'queued_at' => 'datetime',
            'last_attempted_at' => 'datetime',
            'last_refreshed_at' => 'datetime',
            'last_failed_at' => 'datetime',
            'last_failure_reason' => RefreshOutcome::class,
            'consecutive_failures' => 'integer',
        ];
    }
}
