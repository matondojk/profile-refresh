# AI Usage Log

## Tools Used

- **Gemini**: Problem analysis, architecture design (schema, timeout/retry alignment, isolation strategy, scaling analysis), and technical review.
- **Google Antigravity**: Code generation, Laravel Sail/Horizon setup, migrations, services, jobs, Artisan commands, automated PHPUnit tests, Pint formatting, and documentation drafting.

## What Was Verified Manually

- **Real upstream payload inspection**: Inspected the live JSON response structure of `onlyfans.com/madison420ivy` via browser DevTools to confirm the endpoint shape and required dynamic headers (`app-token`, `sign`, `time`, `x-bc`).
- **Database schema & migration**: Ran `./vendor/bin/sail artisan migrate` and inspected `profiles` via `db:table profiles` to confirm columns, nullability (`likes` nullable with no default), defaults (`revision = 0`, `refresh_pending = 0`), and indexes (`UNIQUE(username)`, `account_id`, `next_refresh_at`, `refresh_pending`).
- **Automated test suites**:
  - `./vendor/bin/sail artisan test --filter=BrokenHandlerReproductionTest` — confirmed 3/3 expected failures demonstrating silent corruption.
  - `./vendor/bin/sail artisan test --filter=ProfileRefreshHandlerTest` — 18 passed (104 assertions).
  - `./vendor/bin/sail artisan test --filter=QueueAndIsolationTest` — 4 passed (41 assertions).
- **Comparative workload simulation**:
  - `./vendor/bin/sail artisan profiles:simulate-workload --broken` — verified 0 real successes and 15/15 profiles corrupted to `likes = 0`.
  - `./vendor/bin/sail artisan profiles:simulate-workload` — verified 15/15 real successes, 0 corruptions, `account-noisy` at 25 attempts (`2.50`/success, `16.01s` max wait), and `account-healthy` at 5 attempts (`1.00`/success, `0.28s` max wait).
- **Real upstream fetch**: Executed `./vendor/bin/sail artisan profiles:fetch-real madison420ivy` and confirmed `http_status: 403`, `result_status: permanent_error`, `likes: null`, `last_refreshed_at: null`, `last_error_code: HTTP_403`, and `peak_memory_mb: 36 MB`.
- **Code style**: Ran Laravel Pint (`pint --format agent`) across all created and modified PHP files.

## Decisions & Adjustments Over AI Suggestions

- **Kept `BIGINT` auto-increment primary key instead of UUID**: At a target scale of 50M jobs/day, sequential `BIGINT` primary keys keep InnoDB clustered and secondary indexes smaller and avoid random page-split overhead.
- **Kept `BrokenProfileRefreshHandler` separate from `ProfileRefreshHandler`**: Preserving the intentionally broken handler alongside `BrokenHandlerReproductionTest` keeps the original silent-corruption incident reproducible instead of overwriting the evidence.
- **Adjusted MySQL JSON assertion in tests**: Changed `assertSame` to `assertEquals` for `raw_payload` comparison in `ProfileRefreshHandlerTest` because MySQL normalizes JSON object key ordering on write.
- **Explicit `$fillable` array**: Used `protected $fillable = [...]` on `Profile` (rather than the Laravel 13 `#[Fillable]` attribute used by the skeleton `User` model) to match the project specification explicitly.
- **In-process default for `profiles:simulate-workload` (with `--async` flag)**: Added an optional `--async` mode so the simulation can either print deterministic metrics immediately without a running Horizon daemon or dispatch directly to Redis/Horizon when workers are active.
- **Applied `Redis::funnel()` inside `RefreshProfileJob::handle()`**: Kept `WithoutOverlapping` in `middleware()` and placed `Redis::funnel(...)->limit(1)->then(..., fn () => $this->release(2))` inside `handle()` to follow Laravel's closure-based concurrency limiter pattern and avoid closure serialization issues.

## What Was Not Verified

- **Production-scale load testing (50M jobs/day)**: No sustained benchmark was run at ~579 jobs/s average or burst peaks (1,700–5,800+ jobs/s) against production-sized MySQL and Redis clusters.
- **Real worker process crashes**: No live `SIGKILL`, OOM kill, or mid-transaction network partition was injected against running Horizon workers; replay safety was verified at the application and database level only.
- **Live authenticated OnlyFans fetches**: Valid dynamically signed cookies/headers were not provisioned in this environment, so authenticated `HTTP 200` responses from the real endpoint were not exercised end-to-end.
- **Multi-node Horizon failover**: Queue recovery, lock expiry, and `retry_after` behavior were verified with a single local Sail/Redis instance rather than a multi-node Redis sentinel/cluster setup.
