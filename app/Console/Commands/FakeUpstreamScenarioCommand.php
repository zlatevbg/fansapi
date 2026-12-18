<?php

namespace App\Console\Commands;

use App\DTO\FakeUpstreamScenario;
use App\Enums\FakeUpstreamFormat;
use App\Models\Account;
use App\Services\FakeUpstream;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('fake-upstream:scenario
    {account : Account name}
    {--format= : Response format: legacy or profile}
    {--rate-limit= : Max requests per second before 429, 0 = no limit}
    {--block-for= : Answer every request with 429 for this many seconds, 0 = stop}
    {--retry-after= : Retry-After seconds sent with 429s, 0 = omit the header}
    {--server-errors= : Share of requests answered with an empty 500, 0-1}
    {--latency= : Delay before every response, in ms}
    {--reset : Start from the defaults instead of the current scenario}')]
#[Description('Change how the fake upstream answers one account')]
class FakeUpstreamScenarioCommand extends Command
{
    public function handle(FakeUpstream $upstream): int
    {
        $account = Account::where('name', $this->argument('account'))->firstOrFail();
        $token = $account->credentials['token'];

        $current = $this->option('reset') ? new FakeUpstreamScenario : $upstream->scenario($token);
        $scenario = new FakeUpstreamScenario(
            format: $this->option('format') === null ? $current->format : FakeUpstreamFormat::from($this->option('format')),
            rateLimitPerSecond: $this->positiveOrNull('rate-limit', $current->rateLimitPerSecond),
            blockedUntil: $this->blockedUntil($current->blockedUntil),
            retryAfter: $this->positiveOrNull('retry-after', $current->retryAfter),
            serverErrorRatio: $this->option('server-errors') === null ? $current->serverErrorRatio : (float) $this->option('server-errors'),
            latencyMs: $this->option('latency') === null ? $current->latencyMs : (int) $this->option('latency'),
        );
        $upstream->saveScenario($token, $scenario);

        $this->table(['Setting', 'Value'], collect($scenario->toArray())->map(fn ($value, $key) => [$key, json_encode($value)]));

        return self::SUCCESS;
    }

    private function blockedUntil(?int $current): ?int
    {
        if ($this->option('block-for') === null) {
            return $current;
        }

        $seconds = $this->positiveOrNull('block-for', null);

        return $seconds === null ? null : now()->addSeconds($seconds)->timestamp;
    }

    private function positiveOrNull(string $option, ?int $current): ?int
    {
        if ($this->option($option) === null) {
            return $current;
        }

        $value = (int) $this->option($option);

        return $value > 0 ? $value : null;
    }
}
