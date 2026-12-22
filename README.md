# Profile Refresh Service

A Laravel 13 service (with MySQL, Redis, Horizon, and Laravel Scout) designed to fetch and refresh OnlyFans creator profiles while protecting valid stored data against upstream schema changes, transient HTTP failures, out-of-order responses, and noisy accounts.

---

## Setup & How to Run

### Prerequisites

- Docker / Docker Compose (Laravel Sail)
- Sail containers providing PHP 8.6, Composer 2, MySQL 8.4, and Redis (`compose.yaml`)

### Installation & Migrations

After extracting the archive (no `vendor/` or `.env` yet):

```bash
cp .env.example .env

# Option A: if PHP/Composer are available locally
composer install

# Option B: using Docker (no local PHP/Composer required)
docker run --rm \
    -u "$(id -u):$(id -g)" \
    -v "$(pwd):/var/www/html" \
    -w /var/www/html \
    laravelsail/php84-composer:latest \
    composer install --ignore-platform-reqs

./vendor/bin/sail up -d
./vendor/bin/sail artisan key:generate
./vendor/bin/sail artisan migrate
```

> **Laravel Scout note**: `.env.example` configures `SCOUT_DRIVER=database`, which searches directly against the `profiles` table without requiring an external search service or extra migrations. `phpunit.xml` sets `SCOUT_DRIVER=null` so automated tests remain isolated from external search engines.

To run the Horizon queue worker (uses `redis` connection, `processes: 3`, `tries: 5`, `timeout: 60`):

```bash
./vendor/bin/sail artisan horizon
```

Optional environment variables for live upstream calls (`config/services.php`):

```env
ONLYFANS_FETCHER=simulated # set to "real" to bind OnlyFansProfileFetcher by default
ONLYFANS_COOKIE=
ONLYFANS_USER_AGENT="Mozilla/5.0"
ONLYFANS_X_BC=
ONLYFANS_APP_TOKEN=
ONLYFANS_SIGN=
ONLYFANS_TIME=
ONLYFANS_USER_ID=
SIMULATED_NOISY_FAIL_COUNT=15
```

> Secrets and session headers are read strictly from config/environment and are never logged.

### Running Tests

```bash
# Expected to FAIL (reproduces the original silent data corruption bug)
./vendor/bin/sail artisan test --filter=BrokenHandlerReproductionTest

# Expected to PASS (verifies the hardened ProfileRefreshHandler)
./vendor/bin/sail artisan test --filter=ProfileRefreshHandlerTest

# Expected to PASS (verifies Redis funnel isolation, replay idempotency, and scheduling)
./vendor/bin/sail artisan test --filter=QueueAndIsolationTest
```

### Artisan Commands

```bash
# Fetch a single profile from the real OnlyFans API endpoint and report memory usage
./vendor/bin/sail artisan profiles:fetch-real madison420ivy

# Atomically claim due profiles (refresh_pending = false) and dispatch refresh jobs
./vendor/bin/sail artisan profiles:schedule-due

# Run the mixed-account workload simulation (account-noisy + account-healthy)
./vendor/bin/sail artisan profiles:simulate-workload --broken
./vendor/bin/sail artisan profiles:simulate-workload

# Dispatch simulated jobs directly to the Redis/Horizon queue
./vendor/bin/sail artisan profiles:simulate-workload --async
```

---

## The Incident & Reproduction (Before)

The original refresh flow silently corrupted valid creator data in three ways:

1. **Schema drift (`likes` vs `profile.likes`)**: It only read `$payload['likes'] ?? 0`. When upstream moved the field to `profile.likes`, valid profiles were overwritten with `0`.
2. **Failed responses treated as success**: HTTP `500` with an empty body (or `429`) was not rejected; `$payload['likes'] ?? 0` evaluated to `0`, overwriting valid `likes` and advancing `last_refreshed_at` while clearing `last_error`.
3. **Out-of-order responses (`revision`)**: Responses carrying an older `revision` overwrote newer stored snapshots.

This behavior is preserved in `app/Services/BrokenProfileRefreshHandler.php` as reproducible evidence, backed by JSON fixtures in `tests/Fixtures/upstream/`:

- `old_format_rev10.json` — root `likes: 120000`, `revision: 10`
- `new_format_rev11.json` — nested `profile.likes: 121000`, `revision: 11`
- `missing_likes_rev12.json` — empty `profile: {}`, `revision: 12`
- `zero_likes_rev13.json` — explicit `profile.likes: 0`, `revision: 13`

### Evidence: `BrokenHandlerReproductionTest` (3/3 Failed as Expected)

Running `./vendor/bin/sail artisan test --filter=BrokenHandlerReproductionTest` fails all 3 tests with the exact corruption signatures:

| Test | Scenario | Expected | Actual |
| --- | --- | --- | --- |
| `test_new_payload_format_should_update_likes_instead_of_zeroing` | `new_format_rev11.json` (`profile.likes = 121000`) | `121000` | `0` |
| `test_http_500_with_empty_body_should_preserve_likes_and_last_refreshed_at` | HTTP `500` with `null` body | `120000` | `0` |
| `test_older_revision_should_not_overwrite_newer_likes` | `old_format_rev10.json` applied to `revision = 11` | `121000` | `120000` |

---

## The Fix & Data Protection

`app/Services/ProfileRefreshHandler.php` replaces blind writes with strict validation and explicit outcome classification (`updated`, `ignored_stale`, `retryable_error`, `permanent_error`):

- **Supported payload shapes**: Extracts `likes` from `likes`, `profile.likes`, or `favoritedCount`.
- **Strict `likes` validation**:
  - Missing or `null` → `permanent_error` (`INVALID_PAYLOAD`).
  - Negative integers, booleans, floats, or non-numeric strings (e.g. `"abc"`, `"-5"`) → `permanent_error` (`INVALID_PAYLOAD`).
  - Explicit numeric zero (`0`) → **valid** and persisted.
  - Database column `profiles.likes` is `unsignedBigInteger()->nullable()` with **no default value** so missing data can never silently coerce to `0`.
- **Monotonic `revision` guard**: If the payload includes a `revision` that is `<=` the stored `revision` (when stored `revision > 0`), valid data is preserved, `last_attempted_at` is updated, and `ignored_stale` is returned.
- **Transactional locking & uniqueness**: Every handle path runs inside `DB::transaction()` with `lockForUpdate()` on the profile row. `profiles.username` has a database-level `UNIQUE` index so duplicate or concurrent dispatches cannot create duplicate profiles.
- **Separated failure/success timestamps**:
  - `last_attempted_at`: always updated on every attempt (success or failure).
  - `last_refreshed_at`: updated **only** when a valid, non-stale payload is persisted.
  - `last_error` / `last_error_code`: updated on error and cleared only on successful update.
  - Existing `name`, `about`, `avatar`, and `external_id` values are preserved when omitted from an incoming payload.
- **Refresh scheduling**:
  - `Profile::calculateNextRefreshAt(int $likes)` schedules `+24h` when `$likes > 100_000` and `+72h` when `$likes <= 100_000` (exactly `100,000` belongs to the `72h` tier).
  - `refresh_pending` (indexed boolean, default `false`) is claimed atomically by `profiles:schedule-due` (`WHERE refresh_pending = false`) and cleared on completion, `ignored_stale`, `permanent_error`, or `failed()`.
- **Search indexing**: `Profile` uses `Laravel\Scout\Searchable`, indexing `id`, `account_id`, `username`, `name`, and `likes`.

---

## Real Upstream Fetch (`profiles:fetch-real madison420ivy`)

Result recorded from executing `./vendor/bin/sail artisan profiles:fetch-real madison420ivy`:

| Field | Value |
| --- | --- |
| `username` | `madison420ivy` |
| `http_status` | `403` |
| `result_status` | `permanent_error` |
| `likes` | `null` |
| `last_refreshed_at` | `null` |
| `last_error_code` | `HTTP_403` |
| `peak_memory_mb` | `36 MB` |

OnlyFans' internal endpoint (`https://onlyfans.com/api2/v2/users/{username}`) requires dynamically signed per-request headers (`app-token`, `sign`, `time`, `x-bc`). Without valid live signatures/cookies, the upstream returns `HTTP 403`. `ProfileRefreshHandler` classified this as `permanent_error`, recorded `last_error_code = HTTP_403`, left `likes` and `last_refreshed_at` as `null` (avoiding silent corruption to `0`), and kept peak memory usage at `36 MB`.

---

## Queue Recovery, Timeouts & Account Isolation

### Timeout & Retry Alignment

```text
Job Timeout (30s) <= Worker Timeout (60s) < Redis retry_after (120s)
```

- `RefreshProfileJob`: `$timeout = 30`, `$tries = 5`
- `config/horizon.php` (`supervisor-1`): `balance = 'simple'`, `processes = 3`, `tries = 5`, `timeout = 60` (`production`: `balance = 'auto'`, `minProcesses = 2`, `maxProcesses = 10`)
- `config/queue.php` (`redis`): `retry_after = 120`
- Overlap protection: `WithoutOverlapping("profile-refresh:{$this->profileId}")->expireAfter(60)->releaseAfter(5)`

Keeping `retry_after` strictly above the worker timeout prevents Redis from re-delivering an in-flight job while the worker is still executing it.

### Error Handling & Account Isolation

- **HTTP `429`**: Exponential backoff with jitter (`pow(2, $attempt) + random_int(1, 5)` seconds) via `$this->release($delay)`.
- **HTTP `500` / timeout (`0`) / `408`**: Bounded retry with linear backoff (`2 * $attempt` seconds) up to `$tries = 5`.
- **Permanent errors (`>= 400` excluding `408`/`429`/`>= 500`, empty payload, `INVALID_PAYLOAD`)**: Cleared `refresh_pending = false` and returned cleanly with no retry.
- **Account isolation**: `RefreshProfileJob::handle()` wraps execution in `Redis::funnel("account-concurrency:{$this->accountId}")->limit(1)->then(..., fn () => $this->release(2))`, preventing a noisy/rate-limited account from monopolizing all Horizon worker processes.
- **Structured logging**: Every attempt logs `account_id`, `profile_id`, `username`, `job_id`, `attempt`, `mode`, and `queue_wait_ms` without secret headers.
- **Permanent job failure (`failed()`)**: Resets `refresh_pending = false`, records `last_error_code = 'JOB_FAILED'` and `last_error`, and leaves valid profile data and `last_refreshed_at` untouched.

### What the Local Replay Test Proves vs. Does Not Prove

**Proves**:
- Application-level idempotency when the exact same job/payload is re-executed after the database write already committed (`revision: 11` is preserved, `ignored_stale` is returned, `last_refreshed_at` does not move, and `profiles` still has exactly 1 row due to `UNIQUE(username)`).

**Does not prove**:
- Behavior during a hard worker crash (`SIGKILL` / OOM kill) mid-transaction before MySQL commit.
- Redis disconnect/failover or duplicate delivery caused by `retry_after` expiration during real network partitions.
- Real distributed lock lease expiry under heavy clock skew or multi-node worker contention.
- Full process-level concurrency under sustained Horizon worker restarts.

---

## Before vs. After Results

### Workload Simulation (`profiles:simulate-workload`)

Workload: 10 profiles on `account-noisy` (first 15 upstream calls return HTTP `429` without `Retry-After`, then recover with `new_format_rev11`) and 5 profiles on `account-healthy` (always HTTP `200`). By default, `profiles:simulate-workload` runs an in-process FIFO retry loop using `RefreshProfileJob::executeRefresh()` and `SimulatedUpstreamFetcher` (pass `--async` to dispatch directly to Redis/Horizon).

| Mode | Account | Real Successes | Total Attempts | Attempts/Success | Corrupted (`likes = 0`) | Max Queue Wait |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| `--broken` | `account-noisy` | 0 | 10 | N/A | 10 | 0.18s |
| `--broken` | `account-healthy` | 0 | 5 | N/A | 5 | 0.27s |
| `--broken` | **TOTAL** | **0** | **15** | **N/A** | **15** | **0.27s** |
| Safe | `account-noisy` | 10 | 25 | 2.50 | 0 | 16.01s |
| Safe | `account-healthy` | 5 | 5 | 1.00 | 0 | 0.28s |
| Safe | **TOTAL** | **15** | **30** | **2.00** | **0** | **16.01s** |

In `--broken` mode, all 15 profiles were silently corrupted to `likes = 0` (`account-noisy` from `429` empty bodies, `account-healthy` from reading root `likes` instead of `profile.likes`). In safe mode, all 15 profiles succeeded with `0` corruptions, and `account-healthy` completed with `1.00` attempt/success and `0.28s` max wait.

### Automated Test Suites

- `BrokenHandlerReproductionTest`: **3 failed / 0 passed** (intentional bug reproduction)
- `ProfileRefreshHandlerTest`: **18 passed** (104 assertions)
- `QueueAndIsolationTest`: **4 passed** (41 assertions)

---

## Scaling Analysis (50M Jobs/Day ≈ 579 Jobs/sec Average)

### Why 579 jobs/sec Average Is Misleading

An average of `50,000,000 / 86,400 ≈ 579 jobs/s` hides real capacity requirements:
- Traffic is bursty (cron waves, `next_refresh_at` alignment, account re-syncs) — peak rates can easily be 3x–10x the average (`1,700–5,800 jobs/s`).
- Upstream latency and `429` retry storms multiply active jobs and queue depth non-linearly (e.g., 2.5x attempts/success on a noisy account turns 579/s into ~1,450/s attempts).
- A single average ignores tail latency (`p95`/`p99`) and hot-row lock waits.

### What to Measure Next

- Arrival rate bursts and scheduler skew (jobs/sec per minute and per account).
- Job duration percentiles (`p50`, `p95`, `p99`), split by upstream HTTP time vs DB write time vs Redis lock wait time.
- Active concurrency per worker pool and Redis memory/ops saturation.
- Retry amplification (`attempts / real_successes`) and dead-letter/permanent error ratios per error code.
- MySQL row lock wait time, InnoDB buffer pool hit rate, write IOPS, and secondary index maintenance overhead.
- Upstream rate-limit headers/quotas and skew from "whale" accounts holding disproportionately large profile sets.

### Likely First Bottleneck & First Architectural Change

- **Likely first bottleneck**: A combination of **MySQL row-level locking/write contention** (transactional `lockForUpdate()` plus updating `raw_payload` JSON and secondary indexes on every refresh, even for `ignored_stale`/no-op attempts) alongside **Redis/upstream contention** on noisy accounts (a single `Redis::funnel` limit of `1` per account serializes whale accounts).
- **First architectural change**: Introduce **partitioned queues/sharding by account or refresh tier** (dedicated Horizon supervisors for high-priority `24h` vs `72h` tiers and noisy/whale accounts) paired with a **per-account circuit breaker** (to pause upstream calls quickly on sustained `429`/`5xx` instead of burning worker slots) and **batched/lean DB writes** (avoid storing full `raw_payload` inline in the hot transactional table and skip locking writes when data has not changed).

---

## Production Incident Plan

### First 15 Minutes (Triage & Immediate Mitigation)

1. Check Horizon dashboard / queue depth, failure rate, and retry amplification grouped by `account_id` and `last_error_code`.
2. Inspect structured logs (`profile_refresh.attempt`) for spikes in `HTTP_429`, `HTTP_500`, `TIMEOUT`, or `INVALID_PAYLOAD`.
3. Detect silent data corruption with a read-only query comparing sudden drops to `likes = 0` or stale `revision` updates where `last_refreshed_at` jumped recently.
4. Immediately throttle or pause the affected `account_id` queue/supervisor (or temporarily increase backoff) to stop burning upstream quota and worker slots.
5. Check whether upstream changed payload shape by inspecting a sanitized sample response (never logging cookies/tokens).

### Rollout

1. Ship parser/handler fixes behind a feature flag (canary mode), routing a small percentage of profiles or one low-risk account first.
2. Verify metrics (0 unexpected `likes = 0` transitions, stable `INVALID_PAYLOAD` rate, normal `attempts/success`, healthy `queue_wait_ms`) before expanding to all accounts.
3. Backfill affected profiles from archived payloads / immutable backups or re-queue only verified stale rows once the parser is validated.

### Rollback Criteria (Objective)

Trigger immediate rollback if any of the following occur during canary/rollout:
- Unexpected `likes` drop to `0` on `> 0.1%` of previously populated profiles (`likes > 0`).
- `INVALID_PAYLOAD` or `permanent_error` rate spikes `> 5x` baseline over 5 minutes.
- Queue wait age (`p95`) exceeds the SLA/timeout window (`> 60s` for `24h` tier) or Horizon memory limits trigger repeated worker restarts.
- `attempts/success` ratio climbs above `3.0` on healthy accounts.

### Verification

- Confirm `last_error_code` counts stabilize and `account-healthy` latency remains unaffected by noisy accounts.
- Validate sample rows across both `> 100,000` (`24h`) and `<= 100,000` (`72h`) tiers to confirm `likes`, `revision`, `last_refreshed_at`, `next_refresh_at`, and `refresh_pending = false`.
- Keep the incident fixture and regression tests in CI so future upstream changes are caught before deploy.

---

## Remaining Limits & Time Spent

### Remaining Limits

- **Live upstream authentication**: OnlyFans' internal API uses Cloudflare and dynamically signed headers (`app-token`, `sign`, `time`, `x-bc`), so unauthenticated live fetches return `HTTP 403`.
- **Small local scale**: Verification ran locally inside Docker/Sail with 15 simulated profiles; it does not benchmark 50M jobs/day throughput, multi-node Redis clusters, or MySQL replication lag.
- **Simulation execution mode**: `profiles:simulate-workload` runs an in-process FIFO retry loop by default so it completes cleanly without requiring a background Horizon daemon; `--async` dispatches to Redis/Horizon for live worker testing.
- **No real `SIGKILL`/OOM fault injection**: Replay protection was verified deterministically at the application/DB level rather than by killing live worker processes mid-transaction.

### Time Spent

Approximately **45 minutes** across schema design, bug reproduction, hardened handler implementation, Horizon/Redis queue setup, simulation commands, automated tests, and documentation.
