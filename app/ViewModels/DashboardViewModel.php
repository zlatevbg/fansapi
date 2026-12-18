<?php

namespace App\ViewModels;

use App\DTO\AccountRefreshMetrics;
use App\DTO\FakeUpstreamScenario;
use App\Enums\AccountDriver;
use App\Enums\QueueName;
use App\Models\Profile;
use App\Services\FakeUpstream;
use App\Services\RefreshMetrics;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Queue;

class DashboardViewModel
{
    public const int METRICS_WINDOW_MINUTES = 15;

    private const int PROFILES_PER_PAGE = 50;

    public function __construct(
        private readonly RefreshMetrics $metrics,
        private readonly FakeUpstream $fakeUpstream,
    ) {}

    /**
     * @return Collection<int, AccountRefreshMetrics>
     */
    public function accounts(): Collection
    {
        return $this->metrics->forAccounts(now()->subMinutes(self::METRICS_WINDOW_MINUTES));
    }

    /**
     * The fake upstream's current behaviour for each fake account, keyed by account id.
     *
     * @param  Collection<int, AccountRefreshMetrics>  $accounts
     * @return array<int, FakeUpstreamScenario>
     */
    public function scenarios(Collection $accounts): array
    {
        return $accounts
            ->filter(fn (AccountRefreshMetrics $metrics) => $metrics->account->driver === AccountDriver::Fake)
            ->mapWithKeys(fn (AccountRefreshMetrics $metrics) => [
                $metrics->account->id => $this->fakeUpstream->scenario($metrics->account->credentials['token']),
            ])
            ->all();
    }

    /**
     * Jobs on each queue: ready, delayed (released or backing off) and reserved.
     *
     * @return array<string, int>
     */
    public function queueSizes(): array
    {
        return collect(QueueName::cases())
            ->mapWithKeys(fn (QueueName $queue) => [$queue->value => Queue::connection('redis')->size($queue->value)])
            ->all();
    }

    /**
     * @return LengthAwarePaginator<int, Profile>
     */
    public function profiles(string $search): LengthAwarePaginator
    {
        return Profile::search($search)
            ->query(fn ($query) => $query->with('account'))
            ->orderBy('username')
            ->paginate(self::PROFILES_PER_PAGE)
            ->withQueryString();
    }
}
