<?php

namespace App\Exceptions;

use App\Enums\RefreshOutcome;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use RuntimeException;

/**
 * A failed upstream call, classified so the job can decide between retry, cooldown and giving up.
 * Messages never include request headers or credentials.
 */
class UpstreamException extends RuntimeException
{
    public function __construct(
        public readonly RefreshOutcome $outcome,
        string $message,
        public readonly ?int $httpStatus = null,
        public readonly ?int $retryAfter = null,
    ) {
        parent::__construct($message);
    }

    public static function fromResponse(Response $response): self
    {
        $status = $response->status();

        $outcome = match (true) {
            $status === 429 => RefreshOutcome::RateLimited,
            $status === 401, $status === 403 => RefreshOutcome::AuthFailed,
            $status >= 500 => RefreshOutcome::ServerError,
            default => RefreshOutcome::PermanentFailure,
        };

        return new self($outcome, "Upstream answered HTTP {$status}", $status, self::retryAfterSeconds($response));
    }

    public static function connection(ConnectionException $exception): self
    {
        return new self(RefreshOutcome::Timeout, 'Upstream connection failed: '.$exception->getMessage());
    }

    public static function invalid(string $reason, ?int $httpStatus = 200): self
    {
        return new self(RefreshOutcome::InvalidResponse, "Invalid upstream response: {$reason}", $httpStatus);
    }

    private static function retryAfterSeconds(Response $response): ?int
    {
        $header = $response->header('Retry-After');

        if ($header === '') {
            return null;
        }

        if (ctype_digit($header)) {
            return (int) $header;
        }

        $timestamp = strtotime($header);

        return $timestamp === false ? null : max(0, $timestamp - now()->timestamp);
    }
}
