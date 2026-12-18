# Before / after: the incident workload

`php artisan workload:run --legacy` (the broken handler, `LegacyRefreshProfileJob`) and `php artisan workload:run`
(the fix, `FetchProfileJob`) were each run twice, alternating, on the local Docker stack. Both used the same
4 Horizon worker processes, the same accounts and the same upstream behaviour. Full output:
[05-workload-legacy.txt](05-workload-legacy.txt), [06-workload-fixed.txt](06-workload-fixed.txt).

## Workload

| Account | Profiles | Upstream behaviour | Refresh requests |
|---|---|---|---|
| alpha | 20 + `incident-creator` (last valid 120,000 / rev 10) | New `profile` format; 429 without Retry-After on every request for the first 20 s; 10% empty 500s; 50 ms latency | Each profile 3× (a burst of duplicates), 63 in all |
| bravo | 20 | New `profile` format; 100 ms latency; healthy | Each profile once, 20 in all |

- **Starting state:** every profile starts on a known last valid value. For the generated profiles that's the upstream value + 1,000, so a correct refresh visibly changes it.
- **Attempts:** counted by the fake upstream per account and status, so the legacy handler (which records nothing) and the fix are measured the same way.
- **Waits:** a refresh counts as done once the profile was refreshed, or given up on, after the start. The waits are measured from the start: the median and the worst, which is the oldest waiting refresh at its peak.

## Results (range over the two runs)

| Metric | alpha, legacy | alpha, fix | bravo, legacy | bravo, fix |
|---|---|---|---|---|
| Jobs queued for the requests | 63 | **21** (duplicates collapsed) | 20 | 20 |
| Reported as refreshed | 63 | 21 | 20 | 20 |
| **Profiles with correct data** | **0 / 21** | **21 / 21** | **0 / 20** | **20 / 20** |
| Profiles with lost data (likes overwritten with 0) | 21 | 0 | 20 | 0 |
| Upstream requests (200 / 429 / 500) | 106–108 (48 / 55 / 3–5) | **28–31** (21 / 6 / 1–4) | 20 (20 / 0 / 0) | 20 (20 / 0 / 0) |
| Upstream requests per correct profile | — (none correct) | 1.33–1.48 | — (none correct) | 1.00 |
| Wait until refreshed, median (s) | 13 | 27–31 | 24 | **1–2** |
| Wait until refreshed, worst = oldest waiting (s) | 21–22 | 39–46 | 24–25 | **3–4** |

| Data check | Legacy | Fix |
|---|---|---|
| `incident-creator` likes / revision | **0** / 10 | **121,000 / 11** |
| Profiles with likes 0 | 41 | 0 |
| Replay of a finished `incident-creator` job after its DB write | 1–2 more upstream requests; the profile is written again | **0** upstream requests; nothing written (`refresh.job.superseded`) |

## Reading the results

- **Data:**
  - The legacy handler reports all 83 jobs as successful and ends with 0 likes on all 41 profiles.
  - The fix stores the correct value on every profile, including `incident-creator` at 121,000 / rev 11.
  - Nothing invalid is ever written: 429s and 500s leave the last valid data in place until a valid response arrives.
- **Healthy account (isolation):**
  - In the legacy run, bravo's 20 jobs sit behind alpha's 63 in the shared queue. Every alpha job that gets a 429 or 500 holds a worker for about 4 s, because the handler sleeps between retries. So bravo waits 24–25 s.
  - With the fix, alpha is paused, not retried in a loop, and bravo finishes in 3–4 s.
- **Rate-limited account:**
  - alpha cannot finish before its upstream stops answering 429 at 20 s.
  - The legacy handler "finishes" alpha sooner only because it writes 0 into every profile.
  - The fix sends 6 requests during those 20 s, against 55 from the legacy handler. After the upstream recovers, alpha's paused jobs come back spread out over about 20 s: an account cooldown of 5–15 s, then a random spread, so the jobs don't all hit the upstream at once.
- **Requests per correct profile:** 1.33–1.48 for alpha (the 429 probes plus 500 retries) and 1.00 for bravo.

## Logs of one fixed run

All `refresh` channel lines carry the run id, account, profile, job uuid, job attempt and attempt id (Laravel `Context`):
`grep '"workload_run":"fixed-20261218-112807"' storage/logs/refresh.log`

```
    5 refresh.account.cooldown/rate_limited
    6 refresh.attempt.finished/rate_limited
    1 refresh.attempt.finished/server_error
   41 refresh.attempt.finished/succeeded
   48 refresh.attempt.started
    4 refresh.job.deferred/concurrency
   63 refresh.job.deferred/rate_limited
    1 refresh.job.superseded            <- the replay
   41 refresh.requested                 <- 63 + 20 requests, 41 jobs
```

```json
{"message":"refresh.attempt.finished","context":{"outcome":"rate_limited","http_status":429,"revision":null,"duration_ms":63,"error":"Upstream answered HTTP 429"},"level_name":"WARNING","extra":{"workload_run":"fixed-20261218-112807","account_id":1,"profile_id":1,"job_uuid":"d9f56afa-c799-4f67-9963-9f53321776b3","job_attempt":1,"attempt_id":1152}}
```

## What the replay proves and what it doesn't

The replay runs the same job class with the same arguments (the same payload) after the first run's DB write,
as Redis would deliver it again if the worker had died before acknowledging the job. It proves the handler is
idempotent: the claim was cleared together with the write, so the second run stops before calling the upstream.

It does not kill a real worker. Redis redelivery after `retry_after`, a worker dying halfway through a DB write
(a transaction rolls that back), and a lost reservation are covered by the design and by the 12-worker stress run in
[04-multi-worker-stress.md](04-multi-worker-stress.md), not by this workload.

## Changes made while running it

The first fixed runs gave bravo a median wait of 11–16 s and a worst of 25–33 s, worse than the legacy handler.
Three causes, all fixed:

1. **Horizon's pool wasn't fixed.** `balance => false` still autoscales one pool between `minProcesses` (default 1) and `maxProcesses`. `minProcesses` is now pinned to `maxProcesses`.
2. **Idle workers slept 3 s** (Horizon's default `sleep`). A job put back for 1 s sits in the delayed set, so the queue looks empty and a worker sleeps the full 3 s before it looks again. `sleep` is now 1 s.
3. **The account gate put a job back on the queue as soon as the account's slots were full.** The queue's delay granularity is 1 s, so every short wait for a slot cost at least 1 s. The gate now waits up to 1 s for a slot (polling every 50 ms) before it puts the job back. When it does put a job back, the delay is now estimated from the account's measured refresh duration instead of an assumed 1 s.
