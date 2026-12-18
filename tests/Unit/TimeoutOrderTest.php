<?php

use App\Jobs\FetchProfileJob;

// The refresh path depends on this order; see config/fansapi.php.
it('keeps every timeout shorter than the one that would hand the work to someone else', function () {
    $httpTimeout = config('fansapi.refresh.http_connect_timeout') + config('fansapi.refresh.http_timeout');
    $horizonTimeout = config('horizon.defaults.supervisor-1.timeout');
    $retryAfter = config('queue.connections.redis.retry_after');

    expect($httpTimeout)->toBeLessThan(FetchProfileJob::TIMEOUT)
        ->and(FetchProfileJob::TIMEOUT)->toBeLessThanOrEqual($horizonTimeout)
        ->and($horizonTimeout)->toBeLessThan($retryAfter)
        ->and(config('fansapi.refresh.retry_for') + $retryAfter)->toBeLessThan(config('fansapi.refresh.claim_ttl'));
});
