# Multi-worker stress run

Run locally after the code review fixes, to check that several workers never run the same refresh twice
and never break the per-account limits.

## Setup

- 3 Horizon containers × 4 worker processes = 12 workers on the `refresh` queue.
- 400 due profiles: 200 on `alpha`, 200 on `bravo`, both `max_concurrency` 2.
- Fake upstream, set with `fake-upstream:scenario`:
  - `alpha`: profile format, 300 ms latency, 3 requests/s before 429 (no Retry-After), 10% empty 500s.
  - `bravo`: legacy format, 200 ms latency, 5% empty 500s.
- Two rounds, 20 s apart. Each round ran 4 `profiles:dispatch-due` and 4 `profiles:refresh` (the same 30 usernames) in parallel. The scheduler container kept ticking as well.

## Results

| Check | Result |
|---|---|
| Concurrent schedulers per round | One claimed (240, then 157), the other three claimed 0. No deadlocks or errors. |
| Duplicate manual requests | 232 of 240 answered "Already pending"; 8 queued |
| Same job run twice (job uuid + attempt seen twice) | 0 |
| Overlapping upstream calls on one profile | 0 |
| Jobs that ran without owning the claim (`refresh.job.superseded`) | 0 |
| Peak concurrent upstream calls per account | 2 and 2 (`max_concurrency` 2) |
| Attempts left without an outcome | 0 |
| Stored revision ≠ highest revision received | 0 |
| Profiles refreshed / claims released at the end | 400 / 400 |

Attempts: 482 (405 succeeded, 44 rate limited, 33 server errors) for 400 profiles, so 1.19 attempts per successful refresh.

Log events (`storage/logs/refresh.log`) during the run:

```
      39 refresh.account.cooldown/rate_limited
     482 refresh.attempt.finished
     482 refresh.attempt.started
      17 refresh.dispatch.due
     884 refresh.job.deferred/concurrency
    1070 refresh.job.deferred/rate_limited
      87 refresh.job.expired
       8 refresh.job.failed/retries_exhausted
       8 refresh.requested
```

- **87 expired:** `alpha` jobs whose 300 s retry window ran out while they waited behind the rate limit. They never got a failed upstream answer, so the claim went back with no failure recorded and the scheduler queued the profile again. All 87 profiles were refreshed later.
- **8 retries_exhausted:** the last upstream call was a 500 when the window ran out. These were recorded as failures with backoff, and were also refreshed later.
- **Horizon showed 95 failed jobs** (87 + 8). Laravel's worker marks a job past `retryUntil` as failed before `failed()` can hand the claim back, so the 87 also appeared on Horizon's failed list. Fixed below.
- **1,954 deferrals for 482 upstream calls:** a job of a paused or full account is popped, put back on the queue, and popped again later. That's the cost of one shared queue with a per-account gate.

## Second run: after replacing `retryUntil` with `EnforceRetryWindow`

`FetchProfileJob` now has `#[Tries(0)]` and no `retryUntil`. The `EnforceRetryWindow` middleware runs before the account gate:

- **Retry window over, and the job only waited** (no failed upstream call): it hands the claim back and **deletes** the job.
- **Retry window over after a failed upstream call:** it **fails** the job, so Horizon lists it.

Same setup and load as above.

| Check | Result |
|---|---|
| Same job run twice | 0 |
| Overlapping upstream calls on one profile | 0 |
| Jobs that ran without owning the claim | 0 |
| Peak concurrent upstream calls per account | 2 and 2 |
| Attempts left without an outcome | 0 |
| Revision mismatch | 0 |
| Profiles refreshed / claims released | 400 / 400 |
| Attempts | 470 (406 succeeded, 35 rate limited, 29 server errors): 1.16 per successful refresh |
| `refresh.job.expired` (handed back, deleted, not a failure) | 105 |
| `refresh.job.failed/retries_exhausted` | 3 |
| **Horizon failed jobs** | **3**: all `Retry window passed; last attempt: server_error` |
