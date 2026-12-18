# Configuring JobWarden

Every knob lives in **`config/jobwarden.php`** and is driven by an environment
variable with a sensible default. This page explains **how to set values** (the part
that trips people up) and lists **every option**. For laying processes out on
infrastructure see [HOSTING.md](HOSTING.md); for the HTTP surface see [API.md](API.md).

> `config/jobwarden.php` is the authoritative, inline-documented source. This page
> groups and explains it — if the two ever disagree, the config file wins.

## How configuration works

The service provider **merges the package config in automatically**
(`mergeConfigFrom`), so the config is active the moment you install the package — you
do **not** need to publish anything. Each value is `env('JOBWARDEN_…', default)`, so:

**Just set the environment variable.** In `.env`:

```dotenv
JOBWARDEN_CAPACITY=10
JOBWARDEN_POLL_INTERVAL_MS=250
JOBWARDEN_EXECUTION_MODE=prefork
```

…or as real environment variables on the process (this is what the container image and
its `docker-compose.yml` do — one `JOBWARDEN_*` block for the whole fleet), or in a
systemd unit's `Environment=`. The package's `config/jobwarden.php` reads them directly.

### Publishing the config is optional — and has a sharp edge

`php artisan jobwarden:install` (or `vendor:publish --tag=jobwarden-config`) copies the
file to your app's `config/jobwarden.php`. Only do this to change a value that **isn't**
env-driven. Be aware of two things:

- **Publishing pins a snapshot.** `mergeConfigFrom` is a *shallow, top-level* merge, so
  your published `supervisor` (or any) block **replaces** the package's entirely. Keys
  the package adds in a later release won't exist in your copy and fall back to the
  in-code default. **If you publish, re-run `vendor:publish --tag=jobwarden-config
  --force` after upgrading** — or simply don't publish and drive everything by env.
- **`config:cache` freezes `env()`.** In production, `php artisan config:cache` reads
  env **once**, at cache time. Set your vars *before* caching and re-cache after
  changing them. (The JobWarden container image clears its baked config cache on
  startup precisely so runtime `JOBWARDEN_*` overrides still apply — see HOSTING.)

### The one thing that is NOT config: the auth gate

The API/dashboard authorization gate is set in code, not env — it defaults to
local-environment-only (like Horizon):

```php
use JobWarden\JobWarden;

JobWarden::auth(fn ($request) => $request->user()?->can('viewJobWarden') ?? false);
```

---

## Reference

### Connection & schema

| Env var | Default | Effect |
|---|---|---|
| `JOBWARDEN_CONNECTION` | `jobwarden` | The dedicated DB connection the whole engine resolves its handle from. Give it its own connection/user (see HOSTING → connection isolation). |
| `JOBWARDEN_TABLE_PREFIX` | `jobwarden_` | Prefix for all engine tables. |
| `JOBWARDEN_ID_STRATEGY` | `uuid7` | Primary-key strategy: `uuid7` (sortable, distributed). `snowflake` is deferred. |

### Claiming

| Env var | Default | Effect |
|---|---|---|
| `JOBWARDEN_CLAIM_DRIVER` | `auto` | `auto` = SKIP LOCKED where the engine supports it, else the optimistic guarded-UPDATE fallback. Force with `skip_locked` / `optimistic`. |
| `JOBWARDEN_CLAIM_BATCH_SIZE` | `1` | Rows a single claim query locks (advanced; the supervisor claims up to its free slots). |

### Concurrency & the adaptive poll cadence

| Env var | Default | Effect |
|---|---|---|
| `JOBWARDEN_CAPACITY` | `5` | Concurrent jobs per supervisor (default lane). *(The container image's launcher defaults this to 6 when unset.)* |
| `JOBWARDEN_EXECUTION_MODE` | `child` | `child` = a fresh `php` process per job (full isolation, ~144ms boot each). `prefork` = fork the already-booted supervisor per job (same isolation, no boot; needs `pcntl`). See [HOSTING → Execution model](HOSTING.md#execution-model-child-vs-prefork). |
| `JOBWARDEN_PREFORK_RECYCLE_AFTER` | `50000` | `prefork` only — forks after which the master wants a fresh copy-on-write baseline. `0` disables. Crossing it does **not** stop claiming: a drain idles every slot until the longest in-flight job ends, so the master keeps working and recycles at the first moment it has nothing in flight. |
| `JOBWARDEN_PREFORK_RECYCLE_GRACE` | `0` | How long a wanted recycle waits for that idle moment before force-draining anyway. `0` (default) = never force — recycle only at a truly idle tick, so a busy lane is never stalled; a lane that never idles then never rebaselines (deferral logged every minute). A positive grace opts into the forced drain, which claims nothing until the last in-flight fork exits — any job longer than the grace wedges its lane for that job's remaining runtime, at every recycle. A recycle drain ignores `JOBWARDEN_DRAIN_TIMEOUT` — housekeeping must never abandon healthy children to the reaper's `SIGKILL`. |
| `jobwarden.supervisor.prefork_forget` *(config-only — publish to override; a list doesn't belong in an env string)* | `ForkExecutor::DEFAULT_FORGET` = `redis`, `cache`, `cache.store`, `cache.psr6`, `Illuminate\Cache\RateLimiter::class`, `queue`, `queue.connection`, `filesystem`, `mail.manager`, `log` | `prefork` only — container services a fork must not inherit. Right after the fork the child drops each listed binding (alias-normalized; only shared bindings with a concrete that the master actually resolved — `$app->instance()` registrations are skipped, there is nothing to rebuild them from) and clears **every** facade's static cache, so first use inside the handler (facade or container) rebuilds a fresh instance with its own sockets instead of sharing the master's. Class-name keys and container aliases are fine. A published config that predates this key falls back to the shipped list. Forgetting a key does **not** fix references captured before the fork (a manager constructor-injected into an app singleton stays the master's) — reset those, and anything the container can't name, in a `JobWarden\Events\PreforkChildStarting` listener. Never list `events`. Persistent connections (`PDO::ATTR_PERSISTENT`, phpredis `persistent`) are incompatible with prefork; a PDO-persistent `jobwarden` connection makes the supervisor fall back to `child` mode with a warning. See [HOSTING → Fork safety](HOSTING.md#fork-safety-what-jobwarden-resets-and-what-your-app-must). |
| `JOBWARDEN_GRACEFUL_TIMEOUT` | `10` | Seconds a stop waits (SIGTERM → SIGKILL) for a cancelled child before force-killing it. |
| `JOBWARDEN_DRAIN_TIMEOUT` | `0` | Seconds a supervisor waits for in-flight children on SIGTERM. `0` = wait indefinitely (recommended when the orchestrator protects busy tasks). A child that outlives this timeout is **abandoned, not killed** — the supervisor stops claiming new work and exits without it, and the abandoned attempt is picked up by the Tier-3 global reaper on the normal heartbeat budget (see below), not immediately. Set this only as long as your longest expected job, or leave it `0` and rely on orchestrator task-protection instead. |
| `JOBWARDEN_BUNDLE_REAPER` | `true` | Whether `jobwarden:work` bundles its own Tier-2 local reaper. `false` only for advanced splits that run `jobwarden:reap:local` separately. |

**Poll cadence is adaptive.** The supervisor senses demand from each claim's *fill
ratio* (how many of its free slots it actually filled) and adjusts the loop sleep, so it
stays responsive under load without hammering the DB when idle:

| Env var | Default | Rung |
|---|---|---|
| `JOBWARDEN_POLL_MIN_MS` | `50` | **Floor** — all slots busy, or two consecutive full-capacity claims (sustained demand). |
| `JOBWARDEN_POLL_INTERVAL_MS` | `500` | One full-capacity claim; also the base/"active" rung. *(The partial-fill rung is derived as half the idle ceiling.)* |
| `JOBWARDEN_POLL_IDLE_MS` | `5000` | **Ceiling** — a claim returned nothing (dry queue); back off so an idle fleet is quiet. |

Setting `JOBWARDEN_POLL_INTERVAL_MS` alone still works — it moves the middle rung; the
floor/ceiling bound the ramp.

### Retry, backoff & idempotency

| Env var | Default | Effect |
|---|---|---|
| `JOBWARDEN_MAX_ATTEMPTS` | `4` | Default attempts before a job is terminal (per-job `max_attempts` overrides). Only idempotent jobs ever spend the budget — non-idempotent jobs never retry. |
| `JOBWARDEN_BACKOFF_STRATEGY` | `exponential` | Retry backoff shape (`exponential` / `fixed`). |
| `JOBWARDEN_BACKOFF_BASE` | `5` | Base backoff seconds. |
| `JOBWARDEN_BACKOFF_CAP` | `300` | Max backoff seconds. |
| `JOBWARDEN_NONIDEMPOTENT_ORPHAN` | `park` | What to do with a **non-idempotent** orphan: `park` (recommended — hold for an operator) or `auto_fail`. Idempotent orphans always auto-recover. |

### Recovery: host lease & reapers

Recovery latency ≈ `HEARTBEAT_INTERVAL × MISSED_BEATS` (default ~30s) — the only timeout
in the system.

| Env var | Default | Effect |
|---|---|---|
| `JOBWARDEN_HEARTBEAT_INTERVAL` | `10` | Seconds between worker lease heartbeats. |
| `JOBWARDEN_MISSED_BEATS` | `3` | Missed beats before a worker is declared dead (`interval × beats` = detection budget). |
| `JOBWARDEN_LOCAL_SCAN_INTERVAL` | `5` | Tier-2 local reaper scan cadence (seconds). |
| `JOBWARDEN_LOCAL_LEASE_TTL` | `15` | Per-host lease TTL electing the single active local reaper (seconds). |
| `JOBWARDEN_SELF_FENCE_TTL` | `25` | When a local reaper kills its own children on lost DB connectivity (seconds). |
| `JOBWARDEN_GLOBAL_LEASE_TTL` | `15` | Tier-3 global-reaper leader-lease TTL = failover time (seconds). |
| `JOBWARDEN_GLOBAL_SCAN_INTERVAL` | `5` | Tier-3 scan cadence (seconds). |
| `JOBWARDEN_RECONCILE_GRACE` | `30` | Leader-only backstop: heal a job stuck in `running` whose attempt already settled, only after this many seconds (so a healthy worker mid-completion is never raced). |

A supervisor that abandons a child via `JOBWARDEN_DRAIN_TIMEOUT` marks its own
worker row `stopped`, exactly like a normal clean exit — it is not treated as
`dead`. The global reaper scans `stopped` rows the same as `dead` ones, so the
abandoned attempt is still recovered once that worker's heartbeat goes stale
(after the budget above), just not instantly.

### Runtime ceiling

| Env var | Default | Effect |
|---|---|---|
| `JOBWARDEN_MAX_RUNTIME_SEC` | *(unset)* | Default `max_runtime_sec` for every new job, including batch members and scheduled runs. A running job whose current attempt outlives it is shown as **over runtime** on the dashboard overview. Unset, empty, or `0` = no ceiling. |

This is elapsed time only: it does not check whether the job is advancing, and it
never kills, retries, or orphans anything — the job stays `running`. The clock
restarts with each attempt. A dispatch can set its own `max_runtime_sec`, or pass
`0` to opt out of the default. Changing the default affects new jobs only.

### Scheduler

| Env var | Default | Effect |
|---|---|---|
| `JOBWARDEN_TICK_INTERVAL` | `5` | Scheduler tick cadence (seconds). |
| `JOBWARDEN_MISSED_POLICY` | `run_latest` | On catch-up after downtime: `run_latest` vs run each missed occurrence. |
| `JOBWARDEN_OVERLAP_POLICY` | `skip` | If the prior run of a schedule is still going: `skip` the new one (vs allow overlap). |

### Logs & retention

| Env var | Default | Effect |
|---|---|---|
| `JOBWARDEN_LOG_SINK` | `database` | Where per-job log bodies go (`database` — pluggable `LogBodySink`). |
| `JOBWARDEN_LOG_RETENTION_DAYS` | `30` | Days to keep job logs. |
| `JOBWARDEN_LOG_BUFFER_SIZE` | `50` | In-child log buffer before flush. |
| `JOBWARDEN_RETENTION_JOBS_DAYS` | `30` | `jobwarden:prune` — delete terminal jobs (+ their attempts/events/logs/artifacts) older than this. |
| `JOBWARDEN_RETENTION_WORKERS_DAYS` | `7` | Prune dead/stopped worker rows older than this. |
| `JOBWARDEN_RETENTION_SCHEDULE_RUNS_DAYS` | `90` | Prune schedule-run history older than this. |

### Search (job tags)

Jobs are searchable by **tags** — name → value string pairs (values ≤ 200 chars)
kept in an indexed side table, so tag lookups are B-tree reads, never JSON
scans. Dispatchers pass tags explicitly (`->tags(['store' => 'AMAZ'])`, the
`tags` dispatch option, or the API body); `promoted_params` additionally
promotes opted-in constructor params automatically.

| Env var | Default | Effect |
|---|---|---|
| `JOBWARDEN_PROMOTED_PARAMS` | *(empty)* | Comma-separated constructor param names to promote to tags at dispatch (tag name = param name). Only string values promote; anything else is silently skipped — promotion never fails a dispatch. An explicit tag with the same name wins. |

After adding names to the list, run `jobwarden:retag` to promote params on
**existing** jobs (idempotent; never overwrites an existing tag).

### Process & runtime

| Env var | Default | Effect |
|---|---|---|
| `JOBWARDEN_PROBE` | `auto` | Liveness probe: `auto` (detect OS) / `linux` (`/proc` + machine-id) / `fake` (tests). Production is Linux. |
| `JOBWARDEN_RUNTIME_PATH` | `storage_path('jobwarden')` | Where pidfiles and per-attempt logs live. |

### Operator API & dashboard

Both mount automatically and sit behind the same `JobWarden::auth()` gate (see above).
**Never expose the ungated dashboard publicly.**

| Env var | Default | Effect |
|---|---|---|
| `JOBWARDEN_API_ENABLED` | `true` | Mount the JSON operator API. |
| `JOBWARDEN_API_PREFIX` | `jobwarden/api` | API route prefix. |
| `JOBWARDEN_API_PER_PAGE` | `50` | API pagination size. |
| `JOBWARDEN_DASHBOARD_ENABLED` | `true` | Mount the Livewire dashboard. |
| `JOBWARDEN_DASHBOARD_PREFIX` | `jobwarden` | Dashboard route prefix. |
| `JOBWARDEN_DASHBOARD_POLL` | `5s` | Dashboard live-refresh interval. |

### Redis (optional — never required for correctness)

| Env var | Default | Effect |
|---|---|---|
| `JOBWARDEN_REDIS_ENABLED` | `false` | Enable optional Redis signaling (a latency optimization; the DB remains the source of truth). |
| `JOBWARDEN_REDIS_CONNECTION` | `default` | Which Redis connection to use when enabled. |
