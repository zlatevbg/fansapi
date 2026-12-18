<?php

namespace App\DTO;

use App\Enums\FakeUpstreamFormat;

/**
 * How the fake upstream answers requests made with one account's token.
 */
final readonly class FakeUpstreamScenario
{
    public function __construct(
        public FakeUpstreamFormat $format = FakeUpstreamFormat::Legacy,
        public ?int $rateLimitPerSecond = null,
        public ?int $blockedUntil = null,
        public ?int $retryAfter = null,
        public float $serverErrorRatio = 0.0,
        public int $latencyMs = 0,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes
     */
    public static function fromArray(array $attributes): self
    {
        return new self(
            format: FakeUpstreamFormat::from($attributes['format']),
            rateLimitPerSecond: $attributes['rate_limit_per_second'],
            blockedUntil: $attributes['blocked_until'],
            retryAfter: $attributes['retry_after'],
            serverErrorRatio: $attributes['server_error_ratio'],
            latencyMs: $attributes['latency_ms'],
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'format' => $this->format->value,
            'rate_limit_per_second' => $this->rateLimitPerSecond,
            'blocked_until' => $this->blockedUntil,
            'retry_after' => $this->retryAfter,
            'server_error_ratio' => $this->serverErrorRatio,
            'latency_ms' => $this->latencyMs,
        ];
    }
}
