# AI use

## Tools

- **Claude Code** (Claude Opus) in the terminal, for the whole task: Docker setup, code, tests, the workload, and these documents.
  - I set the plan through an interview at the start and approved each step before it was committed.
  - Separate Claude agents did code reviews and test reviews, and reported findings only.
- **Context7** and the Laravel 13 docs, to check APIs before they were used.
- **The vendor source code** of Laravel 13, Horizon and phpredis, for every claim about framework behaviour. Docs and AI summaries were both wrong at least once (see below).

## What I checked

- **Every behaviour claim in the README is backed by a test, a log or a run** in `docs/evidence/`:
  - the broken handler's results, from a reproduction and failing tests
  - the fix, from 128 Pest tests
  - concurrency, from a 12-worker stress run
  - before/after numbers, from `workload:run`, run twice per mode
- **The tests were reviewed for weakness by mutation.** A review agent changed the production code on purpose and checked that a test failed. Tests that still passed (for example, `spread()` averaging the wrong account's attempts) were rewritten, then mutated again.
- **The timeout order is enforced by a test** (`TimeoutOrderTest`), not only documented.
- **The real OnlyFans fetch for `madison420ivy`** was run live (617,367 likes), and its response was saved as a fixture.

## Incorrect suggestions caught

| Suggestion | What was wrong | Found by |
|---|---|---|
| Set the job timeout equal to `retry_after` (from a blog article) | The Laravel docs require timeout < `retry_after`, otherwise a slow job runs twice | Checking the docs |
| Treat `MaxAttemptsExceededException` in `failed()` as "the job only expired" | `TimeoutExceededException` is a subclass of it, so real timeouts were let off without a failure | Reading the framework source |
| `retryUntil()` as the retry budget | Jobs that only waited for their account showed up in Horizon as failed (87 of 95). Replaced with the `EnforceRetryWindow` middleware | The stress run |
| `balance => false` gives a fixed pool of 4 workers | Horizon still autoscales from `minProcesses` (default 1) | The workload's latency |
| `block(0)` on the account funnel, so a worker never waits | Every put-back cost at least 1 s (the queue's delay granularity). With Horizon's 3 s idle sleep on top, the healthy account was slower than with the broken handler | Measuring the workload, then the log timeline |
| Laravel's `ThrottlesExceptions` for the outage breaker | Its state is invisible to the scheduler and dashboard, and its put-backs bypass `MaxExceptions` | Reading the middleware source |
| Smaller API slips | `Redis::set` facade argument order, `Collection::modelKeys()` (only on Eloquent collections), the Laravel 13 pagination view name, a Pest helper name clash | Running the code |
| Final review: three bugs | A valid response without `name`, `avatar` or `about` erased the stored values. A 300-character name failed the DB write, so valid likes were never stored. A malformed OnlyFans signing-rules file was cached for an hour. The migration's `down()` failed because MySQL had dropped the foreign key's own index | Two independent correctness reviews; each bug reproduced, then fixed with a test that fails without the fix |
| Weak tests | Several tests passed with the logic removed, for example a reset test that only recorded 200s | Mutation review |

## Not verified

- Anything beyond 12 workers and 400 profiles locally. The 50M/day section is reasoning, not a load test.
- Valkey failover or data loss, and MySQL under production load.
- How long the community OnlyFans signing rules stay current.
