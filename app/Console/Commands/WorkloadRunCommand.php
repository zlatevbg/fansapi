<?php

namespace App\Console\Commands;

use App\Actions\Refresh\RequestProfileRefreshAction;
use App\DTO\FakeUpstreamScenario;
use App\Enums\ContextKey;
use App\Enums\FakeUpstreamFormat;
use App\Enums\QueueName;
use App\Jobs\FetchProfileJob;
use App\Jobs\LegacyRefreshProfileJob;
use App\Models\Account;
use App\Models\Profile;
use App\Services\AccountCooldowns;
use App\Services\FakeUpstream;
use App\Services\RefreshMetrics;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Symfony\Component\HttpFoundation\Response;

/**
 * Replays the incident on two accounts against the running Horizon workers, then prints metrics.
 * Run it twice, with and without --legacy, to compare the broken handler with the fix:
 *
 *  - alpha: the upstream switches to the profile format, answers every request with a 429 (no
 *    Retry-After) for the first ALPHA_BLOCK_SECONDS, and 10% empty 500s throughout. Every alpha
 *    profile is requested BURST_REQUESTS times, as duplicate triggers would.
 *  - bravo: the profile format with 100 ms latency, otherwise healthy. Each profile requested once.
 *
 * Attempts are counted by the fake upstream itself, so both handlers are measured the same way.
 */
#[Signature('workload:run
    {--legacy : Run the broken handler from the incident instead of the fix}
    {--profiles=20 : Profiles per account, besides incident-creator on alpha}
    {--timeout=180 : Stop waiting after this many seconds}')]
#[Description('Replay the incident workload on two accounts and print before/after metrics')]
class WorkloadRunCommand extends Command
{
    private const string USERNAME_PREFIX = 'workload-';

    private const string INCIDENT_USERNAME = 'incident-creator';

    /** The incident profile's last valid state, and what the new-format upstream now reports. */
    private const int INCIDENT_LIKES = 120_000;

    private const int INCIDENT_REVISION = 10;

    private const int INCIDENT_EXPECTED_LIKES = 121_000;

    private const int INCIDENT_EXPECTED_REVISION = 11;

    /** Seeded "last valid" likes differ from the upstream value by this much (never 0), so a real update is visible. */
    private const int STALE_LIKES_OFFSET = 1_000;

    private const int BURST_REQUESTS = 3;

    private const int ALPHA_BLOCK_SECONDS = 20;

    private const float ALPHA_SERVER_ERROR_RATIO = 0.1;

    private const int ALPHA_LATENCY_MS = 50;

    private const int BRAVO_LATENCY_MS = 100;

    private const int PROGRESS_EVERY_SECONDS = 5;

    public function __construct(
        private readonly FakeUpstream $upstream,
        private readonly AccountCooldowns $cooldowns,
    ) {
        parent::__construct();
    }

    public function handle(RequestProfileRefreshAction $requestRefresh, RefreshMetrics $metrics): int
    {
        $legacy = (bool) $this->option('legacy');
        $accounts = Account::whereIn('name', ['alpha', 'bravo'])->get()->keyBy('name');

        if ($accounts->count() !== 2) {
            $this->error('Accounts alpha and bravo are missing: run php artisan db:seed.');

            return self::FAILURE;
        }

        if (! $this->readyToRun()) {
            return self::FAILURE;
        }

        $run = ($legacy ? 'legacy-' : 'fixed-').now()->format('Ymd-His');
        Context::add(ContextKey::WorkloadRun->value, $run);
        $profiles = $this->resetState($accounts);
        $this->setScenarios($accounts);

        $this->info("Workload {$run}: ".($legacy ? 'LegacyRefreshProfileJob (broken handler)' : 'FetchProfileJob (fix)'));
        $startedAt = CarbonImmutable::now();
        [$requests, $jobs, $incidentClaimToken] = $this->dispatchRequests($profiles, $accounts, $legacy, $requestRefresh);
        $completedAfter = $this->waitUntilDrained($profiles, $startedAt);
        $replay = $this->replayFinishedJob($profiles, $accounts['alpha'], $legacy, $incidentClaimToken);

        $this->report($run, $legacy, $profiles, $accounts, $requests, $jobs, $completedAfter, $startedAt, $replay, $metrics);

        return self::SUCCESS;
    }

    private function readyToRun(): bool
    {
        if (app(MasterSupervisorRepository::class)->all() === []) {
            $this->error('Horizon is not running: start it with make start.');

            return false;
        }

        $queued = collect(QueueName::cases())->sum(fn (QueueName $queue) => Queue::size($queue->value));

        if ($queued > 0) {
            $this->error("{$queued} jobs are still queued: wait for them to finish first.");

            return false;
        }

        return true;
    }

    /**
     * Recreate the workload profiles and the incident profile in a known state.
     *
     * @param  Collection<string, Account>  $accounts
     * @return EloquentCollection<int, Profile>
     */
    private function resetState(Collection $accounts): EloquentCollection
    {
        Profile::where('username', 'like', self::USERNAME_PREFIX.'%')->delete();

        $incident = Profile::where('username', self::INCIDENT_USERNAME)->firstOrFail();
        $incident->update([
            'account_id' => $accounts['alpha']->id,
            'likes' => self::INCIDENT_LIKES,
            'revision' => self::INCIDENT_REVISION,
            'raw' => null,
            'claim_token' => null,
            'queued_at' => null,
            'last_attempted_at' => null,
            'last_refreshed_at' => now()->subDay(),
            'last_failed_at' => null,
            'last_failure_reason' => null,
            'last_failure_message' => null,
            'consecutive_failures' => 0,
            'next_refresh_at' => now()->addDay(),
        ]);

        $profiles = new EloquentCollection([$incident]);

        foreach ($accounts as $account) {
            foreach (range(1, (int) $this->option('profiles')) as $number) {
                $username = sprintf('%s%s-%02d', self::USERNAME_PREFIX, $account->name, $number);
                $this->upstream->resetRevision($username);
                $profiles->push(Profile::create([
                    'account_id' => $account->id,
                    'username' => $username,
                    'likes' => $this->upstream->generatedLikes($username) + self::STALE_LIKES_OFFSET,
                    'last_refreshed_at' => now()->subDay(),
                    'next_refresh_at' => now()->addDay(),
                ]));
            }

            $this->cooldowns->reset($account->id);
            $this->upstream->resetRequestCounts($account->credentials['token']);
        }

        return $profiles;
    }

    /**
     * @param  Collection<string, Account>  $accounts
     */
    private function setScenarios(Collection $accounts): void
    {
        $this->upstream->saveScenario($accounts['alpha']->credentials['token'], new FakeUpstreamScenario(
            format: FakeUpstreamFormat::Profile,
            blockedUntil: now()->addSeconds(self::ALPHA_BLOCK_SECONDS)->timestamp,
            serverErrorRatio: self::ALPHA_SERVER_ERROR_RATIO,
            latencyMs: self::ALPHA_LATENCY_MS,
        ));
        $this->upstream->saveScenario($accounts['bravo']->credentials['token'], new FakeUpstreamScenario(
            format: FakeUpstreamFormat::Profile,
            latencyMs: self::BRAVO_LATENCY_MS,
        ));
    }

    /**
     * The alpha burst first (every profile BURST_REQUESTS times), then bravo once each.
     *
     * @param  Collection<int, Profile>  $profiles
     * @param  Collection<string, Account>  $accounts
     * @return array{0: array<int, int>, 1: array<int, int>, 2: ?string} Requests and jobs per account id, and the incident job's claim token.
     */
    private function dispatchRequests(Collection $profiles, Collection $accounts, bool $legacy, RequestProfileRefreshAction $requestRefresh): array
    {
        $requests = [];
        $jobs = [];
        $incidentClaimToken = null;
        $alphaId = $accounts['alpha']->id;

        $burst = collect(range(1, self::BURST_REQUESTS))->flatMap(fn () => $profiles->where('account_id', $alphaId));
        $ordered = $burst->concat($profiles->where('account_id', $accounts['bravo']->id));

        foreach ($ordered as $profile) {
            $requests[$profile->account_id] = ($requests[$profile->account_id] ?? 0) + 1;

            if ($legacy) {
                LegacyRefreshProfileJob::dispatch($profile->id);
                $queued = true;
            } else {
                $queued = $requestRefresh->execute($profile);
            }

            $jobs[$profile->account_id] = ($jobs[$profile->account_id] ?? 0) + (int) $queued;

            // Kept to replay the incident job later. alpha answers 429 for the first seconds, so its
            // job cannot have finished between the claim and this read.
            if (! $legacy && $queued && $profile->username === self::INCIDENT_USERNAME) {
                $incidentClaimToken = $profile->fresh()->claim_token;
            }
        }

        return [$requests, $jobs, $incidentClaimToken];
    }

    /**
     * Poll once a second until every profile was refreshed (or given up on) after the start and the
     * queues are empty.
     *
     * @param  Collection<int, Profile>  $profiles
     * @return array<int, int> Seconds from the start until each profile was done, by profile id.
     */
    private function waitUntilDrained(Collection $profiles, CarbonImmutable $startedAt): array
    {
        $completedAfter = [];
        $since = $startedAt->startOfSecond();

        while (true) {
            $elapsed = (int) $startedAt->diffInSeconds(now());
            $current = Profile::whereKey($profiles->modelKeys())->get(['id', 'account_id', 'claim_token', 'last_refreshed_at', 'last_failed_at']);

            foreach ($current as $profile) {
                $done = $profile->last_refreshed_at?->gte($since) || $profile->last_failed_at?->gte($since);

                if ($done && ! isset($completedAfter[$profile->id])) {
                    $completedAfter[$profile->id] = $elapsed;
                }
            }

            $queued = collect(QueueName::cases())->sum(fn (QueueName $queue) => Queue::size($queue->value));
            $claimed = $current->whereNotNull('claim_token')->count();

            if (count($completedAfter) === $current->count() && $queued === 0 && $claimed === 0) {
                return $completedAfter;
            }

            if ($elapsed >= (int) $this->option('timeout')) {
                $this->warn("Timed out after {$elapsed} s with {$queued} jobs queued.");

                return $completedAfter;
            }

            if ($elapsed % self::PROGRESS_EVERY_SECONDS === 0) {
                $waiting = $current->count() - count($completedAfter);
                $this->line(sprintf('  %3d s: %d profiles waiting, %d jobs queued', $elapsed, $waiting, $queued));
            }

            Sleep::for(1)->second();
        }
    }

    /**
     * Run a finished incident job again after its DB write, as Redis would redeliver it if the worker
     * had died before acknowledging it. Same class, same arguments, so the same payload.
     *
     * @return array{requests: int, likes_before: ?int, likes_after: ?int, rewritten: bool}
     */
    private function replayFinishedJob(Collection $profiles, Account $alpha, bool $legacy, ?string $incidentClaimToken): array
    {
        $incident = $profiles->firstWhere('username', self::INCIDENT_USERNAME)->fresh();
        $requestsBefore = array_sum($this->upstream->requestCounts($alpha->credentials['token']));

        // A cooldown left over from the run would make the gate release the sync job unrun,
        // and the replay would "pass" without testing anything.
        $this->cooldowns->reset($alpha->id);

        if ($legacy) {
            dispatch_sync(new LegacyRefreshProfileJob($incident->id));
        } elseif ($incidentClaimToken !== null) {
            dispatch_sync(new FetchProfileJob($incident->id, $alpha->id, $incidentClaimToken));
        }

        $after = $incident->fresh();

        return [
            'requests' => array_sum($this->upstream->requestCounts($alpha->credentials['token'])) - $requestsBefore,
            'likes_before' => $incident->likes,
            'likes_after' => $after->likes,
            'rewritten' => ! $after->last_refreshed_at?->equalTo($incident->last_refreshed_at) || $after->raw !== $incident->raw,
        ];
    }

    /**
     * @param  Collection<int, Profile>  $profiles
     * @param  Collection<string, Account>  $accounts
     * @param  array<int, int>  $requests
     * @param  array<int, int>  $jobs
     * @param  array<int, int>  $completedAfter
     * @param  array{requests: int, likes_before: ?int, likes_after: ?int, rewritten: bool}  $replay
     */
    private function report(
        string $run,
        bool $legacy,
        Collection $profiles,
        Collection $accounts,
        array $requests,
        array $jobs,
        array $completedAfter,
        CarbonImmutable $startedAt,
        array $replay,
        RefreshMetrics $metrics,
    ): void {
        $final = Profile::whereKey($profiles->modelKeys())->get()->keyBy('id');
        $runMetrics = $metrics->forAccounts($startedAt, $run)->keyBy(fn ($accountMetrics) => $accountMetrics->account->id);
        $rows = [];

        foreach ($accounts as $account) {
            $accountProfiles = $final->where('account_id', $account->id);
            $counts = $this->upstream->requestCounts($account->credentials['token']);
            $upstreamRequests = array_sum($counts);
            $correct = $accountProfiles->filter(fn (Profile $profile) => $this->dataIsCorrect($profile))->count();
            $kept = $accountProfiles->filter(fn (Profile $profile) => $this->keptLastValid($profile))->count();
            $waits = collect($completedAfter)->only($accountProfiles->keys())->sort()->values();

            $rows[$account->name] = [
                'Profiles' => $accountProfiles->count(),
                'Refresh requests (with duplicates)' => $requests[$account->id] ?? 0,
                'Jobs queued' => $jobs[$account->id] ?? 0,
                'Reported as refreshed' => $legacy ? ($jobs[$account->id] ?? 0) : $runMetrics[$account->id]->successfulRefreshes(),
                'Upstream requests (200 / 429 / 500)' => sprintf(
                    '%d (%d / %d / %d)',
                    $upstreamRequests,
                    $counts[Response::HTTP_OK],
                    $counts[Response::HTTP_TOO_MANY_REQUESTS],
                    $counts[Response::HTTP_INTERNAL_SERVER_ERROR],
                ),
                'Profiles with correct data' => $correct,
                'Profiles still on last valid data' => $kept,
                'Profiles with lost data' => $accountProfiles->count() - $correct - $kept,
                'Upstream requests per correct profile' => $correct === 0 ? '—' : round($upstreamRequests / $correct, 2),
                'Wait until refreshed: median / worst (s)' => $waits->isEmpty() ? '—' : $waits->median().' / '.$waits->last(),
            ];
        }

        $this->newLine();
        $this->table(['Metric', ...array_keys($rows)], collect(array_keys($rows['alpha']))
            ->map(fn (string $metric) => [$metric, ...array_column($rows, $metric)]));

        $incident = $final->firstWhere('username', self::INCIDENT_USERNAME);
        $this->table(['Data check', 'Result'], [
            ['incident-creator likes / revision', number_format($incident->likes ?? 0).' / '.($incident->revision ?? '—').' (expected '.number_format(self::INCIDENT_EXPECTED_LIKES).' / '.self::INCIDENT_EXPECTED_REVISION.')'],
            ['Profiles with likes 0 or empty', $final->filter(fn (Profile $profile) => in_array($profile->likes, [0, null], true))->count()],
            ['Profiles whose stored payload was wiped (raw = [])', $final->filter(fn (Profile $profile) => $profile->raw === [])->count()],
            ['Replay of a finished incident job: extra upstream requests', $replay['requests']],
            ['Replay: incident likes before → after', number_format($replay['likes_before'] ?? 0).' → '.number_format($replay['likes_after'] ?? 0)],
            ['Replay: profile written again', $replay['rewritten'] ? 'yes' : 'no'],
            ['Total time until drained (s)', collect($completedAfter)->max() ?? '—'],
        ]);

        if (! $legacy) {
            $this->line('Attempt outcomes: '.$runMetrics->map(fn ($accountMetrics) => $accountMetrics->account->name.' '.json_encode($accountMetrics->outcomes))->filter()->implode(', '));
            $this->line("Logs: grep '\"workload_run\":\"{$run}\"' storage/logs/refresh.log");
        }
    }

    private function dataIsCorrect(Profile $profile): bool
    {
        if ($profile->username === self::INCIDENT_USERNAME) {
            return $profile->likes === self::INCIDENT_EXPECTED_LIKES;
        }

        return $profile->likes === $this->upstream->generatedLikes($profile->username);
    }

    private function keptLastValid(Profile $profile): bool
    {
        if ($profile->username === self::INCIDENT_USERNAME) {
            return $profile->likes === self::INCIDENT_LIKES;
        }

        return $profile->likes === $this->upstream->generatedLikes($profile->username) + self::STALE_LIKES_OFFSET;
    }
}
