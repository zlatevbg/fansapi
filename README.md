# FansAPI: OnlyFans profile-fetch service

A small Laravel 13 service (Horizon, Redis/Valkey, MySQL, Scout) that refreshes creator profiles in background jobs.
It reproduces a production incident, then fixes it:

- jobs complete, but profiles end up with 0 or empty data
- one busy account delays the others
- the oldest waiting jobs keep getting older

The repository history tells the story:

| Commit | What |
|---|---|
| `Initial` | Framework and Docker setup only |
| `Reproduce incident` | The broken handler, the fake upstream, and tests written for the correct behaviour that fail ([evidence](docs/evidence/01-baseline-failing-tests.txt)) |
| `Fix refresh` | Validation, revision guard, owned claims, per-account gate, classified retries, OnlyFans client |
| `Add dashboard, search, API v1 and per-account outage breaker` | Optional|
| `Resolve PR comments` | Fixes from two code reviews, plus a 12-worker stress check |
| `Add incident workload…` | `workload:run`, before/after evidence and three latency fixes it exposed |

## Setup

Requirements: Docker with Compose, and `make`.

```bash
make start      # builds, starts MySQL, Valkey, the app (FrankenPHP), Horizon and the scheduler; migrates and seeds
make stop
make restart
```

- **Web:** <http://localhost:8080>. Log in as `test@example.com` / `password` (`TEST_USER_PASSWORD`). The dashboard shows the accounts, the metrics and the profiles, with search and a Refresh button.
- **Horizon:** <http://localhost:8080/horizon>
- **API:** get a token with `docker compose exec app php artisan user:token test@example.com`.
  - `GET /api/v1/profiles?search=`
  - `GET /api/v1/profiles/{username}`
  - `POST /api/v1/profiles/{username}/refresh` (202 when queued, 409 when already pending)
- **Tests:** `docker compose exec app php artisan test` runs 128 Pest tests against MySQL and Valkey ([output](docs/evidence/03-fixed-tests.txt)).
- **Workload:** `docker compose exec app php artisan workload:run [--legacy]`, described [below](#before-and-after).
- **Real profile:** `docker compose exec app php artisan profiles:refresh madison420ivy` fetches the real OnlyFans profile. The last run returned 617,367 likes, about 4 KB, in 531 ms.

Fixtures:
- `resources/fixtures/upstream/incident-creator.{legacy,profile}.json`: the two incident formats
- `resources/fixtures/onlyfans/madison420ivy.json`: a real response
- `resources/fixtures/onlyfans/dynamic-rules.json`: the signing rules

## The failure

The broken handler (kept as `App\Jobs\LegacyRefreshProfileJob` so the workload can run it):

```php
$response = Http::retry(3, 2000, throw: false)->get(...);   // sleeps in the worker
$data = $response->json() ?? [];
$profile->update(['likes' => $data['likes'] ?? 0, 'raw' => $data, 'last_refreshed_at' => now()]);
```

[Reproduced](docs/evidence/02-baseline-reproduction.md) against the fake upstream, on a profile whose last valid likes value is 120,000:

| Upstream answer | Stored likes | Counted as success | Worker time |
|---|---|---|---|
| old format `likes: 120000`, rev 10 | 120,000 | yes | 0.08 s |
| new format `profile: {likes: 121000}`, rev 11 | **0** | yes | 0.07 s |
| 429 without Retry-After | **0**, `raw = []` | yes | **4.1 s** |
| 500 with empty body | **0**, `raw = []` | yes | **4.1 s** |
| rev 11, then a late rev 10 | the older data wins | yes | — |

**Why every symptom appears with no deployment:**
- **0 or empty data:** the upstream changed its response format. The handler reads a key that no longer exists, defaults it to 0, and treats every response, errors included, as a successful refresh. Horizon shows `completed` and the log says `Profile refreshed`, so nothing alerts.
- **One busy account delays the others:** when one account is rate-limited, each of its jobs holds a worker for about 4 s while `Http::retry` sleeps. There is no per-account limit, so its jobs take all the workers.
- **The oldest waiting jobs keep getting older:** jobs are dispatched faster than the blocked workers finish them, so the queue grows.

## The fix

### Protecting the data

- **One parser for both formats.** `ProfileResponseParser` reads likes from `profile.likes` or the top-level `likes`. The value must be a JSON integer ≥ 0, and an explicit 0 is valid.
  - Rejected: a missing value, `null`, a negative number, a float, a numeric string, a missing or invalid revision, and a mismatched username.
  - A rejected body never reaches the database. The attempt is recorded as `invalid_response`, and the last valid data stays.
  - The display fields (name, avatar, about) are optional. If one is missing, isn't a string or doesn't fit its column, the profile keeps its last known value. Such a field never blocks valid likes from being stored.
- **Every HTTP outcome is classified,** and only a valid 2xx changes data. The job makes one HTTP call per attempt, with no `Http::retry` sleeping in the worker.

  | Upstream answer | Outcome | Handling |
  |---|---|---|
  | valid 2xx, newer revision | `succeeded` | Data written, next refresh scheduled |
  | valid 2xx, same revision | `unchanged` | Counts as a successful check; data untouched |
  | valid 2xx, older revision | `stale` | Ignored; data and last success untouched |
  | 429 (with or without Retry-After) | `rate_limited` | Pauses the whole account until Retry-After, or for a random 5–15 s. The pause only ever extends. The job goes back on the queue. It is not an error and doesn't use up retries. |
  | 5xx, including an empty 500; connect or read timeout | `server_error` / `timeout` | Retried with jittered backoff, at most 3 errors (`MaxExceptions`). Five in a row pause the account for 30 s (outage breaker). |
  | 401/403 | `auth_failed` | Pauses the account for 5 min; the job fails |
  | OnlyFans "refresh the page" (stale signing rules) | `signature_rejected` | Rules re-fetched, retried like a 5xx |
  | other 4xx, invalid body | `permanent_failure` / `invalid_response` | Fails at once, without retrying |

- **Revisions.** The snapshot is applied inside a transaction with `SELECT … FOR UPDATE` on the profile, and is compared with the stored revision first. A late rev 10 can't overwrite rev 11, whatever order the responses arrive in.
- **Separate last attempt, last success and failure details.** Each row of `profiles` keeps:
  - `last_attempted_at` and `last_refreshed_at` (the last success; the column kept its deployed name)
  - `last_failed_at`, `last_failure_reason` and `last_failure_message`
  - `consecutive_failures`

  Every upstream call also adds a row to `profile_refresh_attempts` with the outcome, status, revision, duration and error. A failed refresh never moves `last_refreshed_at`.
- **No duplicate refreshes, no duplicate profiles:**
  - **One unique key.** `profiles.username` is unique, so concurrent jobs can't insert the same profile twice.
  - **An owned claim.** A refresh is requested by the scheduler, the dashboard, the API or the workload. Each one takes an atomic claim (`claim_token`, `queued_at`) before it dispatches, so a second request for a profile that is still pending does nothing. The workload's 63 alpha requests became 21 jobs.
  - **Writes check the claim.** Every write that ends a job's work is `WHERE claim_token = ?`. A job whose claim was taken over can't touch its successor's state; it logs `refresh.job.superseded` and stops.
  - **A replay is a no-op.** The claim is cleared in the same transaction as the data write. If a worker dies after the write but before acknowledging the job, the redelivered job stops before calling the upstream.
- **Refresh tiers.** `RefreshTier`: likes > 100,000 refresh every 24 h. Everything else, including exactly 100,000, refreshes every 72 h.
- **No re-scheduling of pending work.**
  - Taking a claim also moves `next_refresh_at` to the claim's expiry. So `profiles:dispatch-due` (every minute) never picks up a pending profile again.
  - A claim whose job was lost becomes due again after `claim_ttl` (450 s).
  - After a refresh gives up, the next try is backed off: 60 s × 2^(failures−1), at most 6 h.

### Keeping the queue moving

- **Account isolation** happens in the `AccountGate` job middleware, before any upstream call:
  - **Paused account:** if the account is paused (Redis TTL key, reason = rate limit, auth or outage), the job goes back on the queue straight away. It doesn't sleep and doesn't call the upstream.
  - **Concurrency cap:** a `Redis::funnel` holds each account to `max_concurrency` calls in flight. A job waits at most 1 s for a slot, then goes back on the queue.
  - **Spread-out return:** the delay is the rest of the pause plus a random spread. The spread is sized to the account's backlog × its measured average call time ÷ its concurrency, so a paused account's jobs come back spread out instead of all at once.
  - **The dispatcher** skips paused accounts, visits accounts in random order, and caps each account's share of a batch.
- **Retry limits:** a refresh keeps trying for at most `retry_for` (300 s) from when it was queued (the `EnforceRetryWindow` middleware). Within that window it allows at most 3 errors (`MaxExceptions`), and worker crashes count as errors (`CountCrashesAsExceptions`).
  - **Only waited, never answered:** if the window runs out while the job was only waiting for its account, or only got 429s, the claim is handed back with no failure recorded.
  - **Last call failed:** if the window runs out after a failed call, the refresh fails as `retries_exhausted`. Horizon's failed list shows only real failures.

**How the timeouts relate.** Each limit has to fire before the next one:

```
HTTP connect 3 s + read 10 s  <  job timeout 30 s  ≤  Horizon supervisor timeout 45 s  <  Redis retry_after 90 s
retry_for 300 s + retry_after 90 s  <  claim_ttl 450 s
```

`TimeoutOrderTest` enforces this order. Why it matters:
1. **HTTP timeout:** a stalled upstream is cut off by the HTTP client and recorded as `timeout`. The worker itself never hangs.
2. **Job timeout:** if the job still hangs, the worker kills it at 30 s. That is well before Redis would assume the job lost (`retry_after`) and hand it to a second worker. If `retry_after` were ≤ the job timeout, a slow job would run twice at once.
3. **Claim TTL:** a claim only expires once no run of its job can still be going, so a reclaimed profile never has two live jobs.

**Avoiding two workers on the same long attempt.** Four mechanisms together, verified with 12 workers and 4 concurrent schedulers in [04-multi-worker-stress.md](docs/evidence/04-multi-worker-stress.md), which found 0 double runs and 0 overlapping calls:
- the timeout order above
- the owned claim, so a superseded job can't write
- the row lock with the revision check, so even an overlap can't store older data
- the per-account funnel

`WithoutOverlapping` per profile was considered and rejected. It would add a second lock with its own TTL and add nothing these four don't already cover.

### Observability

**Logs.** All lines go to the `refresh` channel as JSON. Laravel `Context` adds the account, profile, job uuid, job attempt, attempt id and workload run to every line, so one `grep` follows a profile or a job through failure and recovery.
- **Events:** `refresh.requested`, `attempt.started`/`finished` (outcome, status, revision, duration), `account.cooldown`, `job.deferred` (reason, delay), `job.superseded`, `job.failed`, `dispatch.due`.
- **No secrets:** credentials are encrypted at rest and never logged, and the request headers aren't logged either.

**Metrics** (`RefreshMetrics`, on the dashboard):
- **Per account over the last 15 min:** attempts by outcome, and attempts per successful refresh.
- **Pending refreshes**, and the **oldest waiting refresh**: `now − MIN(COALESCE(queued_at, next_refresh_at))` over claimed or due profiles.

The oldest wait comes from the database, not Horizon. Jobs put back on the queue sit in Redis's delayed set, and a paused account's due profiles are never queued, so Horizon can't see either.

## Before and after

`php artisan workload:run [--legacy]` gives both handlers the same load, on the same 4 workers:
- **alpha:** 20 profiles plus `incident-creator`, each requested 3×. The upstream answers 429 without Retry-After for 20 s, returns 10% empty 500s, and takes 50 ms per call.
- **bravo:** 20 profiles, healthy, 100 ms per call.

Both use the new response format. Each mode was run twice, and the table shows the range. Full output and analysis are in [07-before-after.md](docs/evidence/07-before-after.md).

| | Broken | Fixed |
|---|---|---|
| Profiles with correct data | **0 / 41** (all overwritten with 0) | **41 / 41** |
| `incident-creator` | 0 likes, rev 10 | **121,000, rev 11** |
| Jobs for 63 alpha requests | 63 | 21 |
| alpha upstream calls (of which 429) | 106–108 (55) | 28–31 (6) |
| Upstream calls per successful refresh | — (no successful refresh) | 1.33–1.48 alpha, 1.00 bravo |
| bravo, median / worst wait (worst = oldest waiting job) | 24 / 24–25 s | **1–2 / 3–4 s** |
| alpha, median / worst wait | 13 / 21–22 s | 27–31 / 39–46 s |
| Replay of a finished job after its DB write | 1–2 more calls, profile rewritten | **0 calls, nothing written** |

- **alpha waits longer with the fix, and that's expected.** It can't succeed before its upstream stops sending 429s at 20 s. The broken handler only "finishes" sooner because it writes 0 into every profile.
- **bravo, the healthy account, now finishes in 3–4 s.** Before, it sat behind alpha's sleeping workers.

**What the replay does and doesn't prove.** It runs the same job, with the same payload, after its database write, exactly as Redis would redeliver it if the worker died before acknowledging. That proves the handler is idempotent. It doesn't kill a real worker, so it doesn't exercise:
- Redis redelivery after `retry_after`
- a death in the middle of a write, where the transaction rolls back
- a lost reservation

Those rely on the timeout order and the claim TTL. They are covered by tests and by the stress run, not by a real crash.

**The workload also exposed three latency problems, now fixed.** Before these fixes, bravo was *slower* with the fix than without it:
1. **Horizon's pool wasn't fixed.** With `balance => false`, Horizon still autoscales from 1 process up to the maximum. `minProcesses` is now set equal to `maxProcesses`.
2. **Idle workers slept 3 s.** A queue holding only delayed jobs looks empty, so workers slept the full 3 s. Now they sleep 1 s.
3. **A full account put its jobs straight back on the queue.** The queue's minimum delay is 1 s. The gate now waits up to 1 s for a slot.

## Remaining limits

- **Real OnlyFans is best effort:**
  - It signs requests with a community-maintained rules file (`DATAHOARDERS/dynamic-rules`). If the rules go stale, the OnlyFans call fails until the file is updated. That surfaces as `signature_rejected` and is retried.
  - OnlyFans has no revision field, so the revision is the worker's clock in ms. That protects against out-of-order writes only as far as worker clocks agree.
- **No growing 429 backoff.** Each 429 pauses the account for a random 5–15 s, and the pause can only be extended. A long rate limit costs one probe call per pause; the outage breaker covers 5xx.
- **Put-back churn.** While an account is paused or full, its jobs are popped, checked and put back: about 4 put-backs per upstream call under rate limits. That's the cost of one shared queue.
- **The claim commits before the Redis push.** If Redis is down at dispatch, the profile stays claimed until `claim_ttl` (450 s) and then becomes due again by itself.
- **On first deploy, every profile is due at once** (`next_refresh_at` defaults to now). That's useful for repairing zeroed profiles, but it's a thundering herd at scale; see the [rollout](#roll-out-the-fix).
- **The fake upstream is unauthenticated and its Redis keys have no TTL.** It's a local test double and must stay disabled (`FAKE_UPSTREAM_ENABLED=false`) anywhere public.
- **The Horizon dashboard is open to any logged-in user.** That's fine with one test user; a real deployment needs an allowlist or a role.
- **Responses aren't size-capped.** A real profile is about 4 KB, and workers sit at about 72 MB RSS against Horizon's 128 MB recycle limit. A size check before parsing would bound memory against a hostile or broken upstream.
- **Local evidence only.** At most 12 workers and 400 profiles, with timings from one laptop. No PHPStan or Rector.

## Scaling to 50M jobs/day

50M a day is 579 jobs/s on average. What I would measure next, and how:

| What | Where it comes from now | Why |
|---|---|---|
| Peak arrivals per second, per account | `refresh.requested` rate and `dispatch.due` counts | The daily average hides peaks: the 24 h tier, deploys, the scheduler tick |
| Job duration, p50/p99 | `profile_refresh_attempts.duration_ms` | Workers needed ≈ peak rate × duration. At 0.5 s per real call, 579/s needs about 300 busy workers |
| Concurrent work per account | funnel slots, `max_concurrency` | The real ceiling is the sum of the accounts' upstream limits |
| Retry amplification | calls per success, deferrals per call | 1.33 calls per success and about 4 put-backs per call under rate limits multiply Redis and DB load |
| Database pressure | writes per refresh: claim, attempt insert and update, locked profile update | About 4 writes per job (2,300+/s on average), plus 50M attempt rows a day |
| Redis pressure | queue operations plus Horizon's per-job metadata | Horizon writes several keys per job, on top of the put-backs |
| Upstream limits and the largest accounts | 429 rate and cooldowns per account | One huge account can't go faster than its own limit, however many workers there are |

**The likely bottleneck, in order:**
1. **The dispatcher is a hard cap.** `profiles:dispatch-due` claims at most 500 profiles a minute, which is about 720k jobs/day, far below 50M.
2. **MySQL writes and the attempts table:** row locks on the profile plus four writes per job, and 50M attempt rows a day.
3. **Put-back churn** for rate-limited accounts.

**The evidence I'd collect:** a load test with production-like account sizes, recording:
- the dispatch lag, `MIN(next_refresh_at)` versus now
- MySQL write latency and lock waits
- Redis ops/s and memory
- put-backs per upstream call
- p99 job duration

**The first change:** make dispatch keep up. Run one dispatcher per shard of accounts (or a loop instead of a once-a-minute tick), pace each account at its known upstream rate so jobs aren't queued faster than the account can run them (which also removes most put-backs), and spread the first-deploy due dates. Next:
- partition the attempts table by day and prune it, or sample attempts into metrics
- move Horizon's job metadata off the hot path, or run plain `queue:work` for the refresh queue
- consider async HTTP (`Http::pool`) so one PHP worker can wait on many upstream calls

## Production plan

### First 15 minutes

1. **Confirm the symptoms, and scope them by account.** Compare the oldest waiting job against Horizon's completed count. Count profiles with `likes = 0` and recent `last_refreshed_at`. Check the 429/5xx rates per account in the logs.
2. **Stop the data loss.** `php artisan horizon:pause`, or pause only the refresh supervisor, so the broken handler stops writing zeros. Stale data is better than zeroed data. Leave the scheduler running; it only queues.
3. **Find what changed upstream.** Send one manual request for a known profile and diff it against a saved response. That shows the `profile.likes` move and the 429s without Retry-After.
4. **Scope the damage.** Get the IDs of profiles zeroed since the incident started (`likes = 0 AND last_refreshed_at >= <start>`). Decide between restoring from a backup or binlog and simply re-fetching. A re-fetch is enough when the upstream is the source of truth.

### Roll out the fix

- **The migration is additive.** No renames, so the old handler still works against the new schema and the migration can run before the code.
- **Deploy order:** run the migration, deploy the code, then `horizon:terminate`, so workers restart and load the new code.
- **Old jobs still queued:** `RefreshProfileJob` keeps its old name and signature for one release. It now only forwards to the claiming path, so nothing queued is lost. Remove it once its queue is empty.
- **Re-fetch the zeroed profiles first,** with `profiles:refresh` from the list in step 4, then resume Horizon.
- **Limit the deploy herd:** lower `REFRESH_DISPATCH_BATCH_SIZE` at first, so the new `next_refresh_at` (all due on deploy) doesn't flood the upstream. Raise it as the oldest wait shrinks.

### Roll back when

Within about 30 minutes, any of these:
- the share of `invalid_response` keeps growing (the parser may be rejecting a valid format we didn't foresee)
- successful refreshes per minute fall below the pre-incident baseline
- worker errors or crashes appear (`job.failed`)
- MySQL lock waits rise

How to roll back:
- Roll back the code and leave the additive migration in place.
- Do **not** resume the old handler while the upstream still sends the new format, because it would write zeros again. Keep Horizon paused, so the data stays stale but correct, until a hotfix is ready.

### Verify recovery

- **Data:**
  - no new `likes = 0` written since the deploy
  - the profiles zeroed in step 4 restored, with a correct value and a higher revision
  - spot-check `incident-creator` (or a real equivalent) against the upstream
- **Queue:**
  - the oldest waiting refresh trends down to under one scheduler interval for healthy accounts
  - calls per successful refresh near 1 for healthy accounts
  - rate-limited accounts paused (`account.cooldown`) rather than retrying in a loop
- **Horizon:** the failed list holds only real failures, and wait times stay flat.

## Time spent

About 2 h 30 min in total:

| Work | Time | Minutes |
|---|---|---|
| Read the task and requirements, investigate, write the initial prompt, interview, read and approve the plan | 10:20–10:50 | 30 |
| Implement the plan, write tests, review the tests | 10:50–11:50 | 60 |
| External review, fixes, stress tests | 11:50–12:00 and 12:40–13:15 | 45 |
| Run the workload; write the reports, README and AI.md | 13:15–13:30 | 15 |
