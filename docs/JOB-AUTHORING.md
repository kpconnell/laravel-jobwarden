# Job Authoring Guide

How to write a JobWarden job handler: the contract, constructor param binding,
services in `handle()`, dispatching (including `JobClass::dispatch(...)`), and
the runtime facilities (`JobContext`, logging, artifacts, graceful stop)
available inside a run.

The one design fact everything below follows from: **a job's params are a plain
JSON column** (`jobs.params`), not a serialized object graph. That is what makes
params inspectable in the dashboard, dispatchable over the HTTP API, editable by
an operator before a re-dispatch, and deterministic when a retry lands on
another host. Handlers are rehydrated *from data*, never unserialized.

The authoring rule, in one sentence: **the constructor carries data, `handle()`
receives services.** The constructor is a literal mirror of the params JSON;
the container method-injects anything class-typed into `handle()` per-run.

## The contract

```php
use JobWarden\Contracts\JobWardenJob;
use JobWarden\Runner\JobContext;

final class ImportCatalog implements JobWardenJob
{
    public function handle(JobContext $context): void
    {
        // returning normally = success · throwing = failure
    }

    public function idempotent(): bool
    {
        return true; // safe to re-run a lost/failed attempt
    }
}
```

Every job runs in a dedicated child process with fencing-token verification,
`/proc` liveness stamps, and reaper recovery — none of which the handler has to
think about.

## Constructor param binding: data only

The handler is resolved from the container in the child process, and the job's
stored params are **matched to constructor parameters by exact name**.
Constructors are **data-only**: every parameter is scalar / array / backed-enum
/ date-time, and must appear in the params JSON or declare a default. A
service-typed constructor parameter is refused loudly — services belong in
`handle()` (next section).

```php
final class ImportCatalog implements JobWardenJob
{
    public function __construct(
        private readonly string $storeId,                // required param
        private readonly ImportMode $mode,               // backed enum, from "full"
        private readonly int $limit = 100,               // optional param
        private readonly ?CarbonImmutable $asOf = null,  // optional date-time
    ) {
    }

    public function handle(JobContext $context, ?CatalogClient $client = null): void
    {
        // $client is container-injected per-run — see "Services in handle()"
    }
    // ...
}
```

```php
ImportCatalog::dispatch(storeId: 'store-42', mode: ImportMode::Full, asOf: now()->toImmutable());
// or, without the trait:
app(JobWarden::class)->dispatch(ImportCatalog::class, [
    'storeId' => 'store-42',
    'mode'    => 'full',
    'asOf'    => '2026-07-01T09:00:00Z',
], ['idempotent' => true, 'max_attempts' => 3]);
```

Notes:

- **Matching is by exact PHP parameter name.** `store_id` will never bind to
  `$storeId`. Use the parameter name as the params key.
- **Params keys that match no constructor parameter are ignored by binding** —
  schedule/API metadata can ride along in the JSON. (Trait dispatch is stricter:
  `JobClass::dispatch(...)` refuses an unknown arg, because there a stray key is
  a typo, not metadata.)
- **Scalars coerce weakly.** HTTP-sourced params arrive loosely typed; `"42"`
  binds to an `int` parameter. `"banana"` into `int` is a TypeError → the
  attempt fails loud.

## Services in handle()

`handle()` is invoked **through the container**, so class-typed parameters
beyond `JobContext` are method-injected per-run:

```php
public function handle(JobContext $context, ?Mailer $mailer = null, ?CatalogClient $client = null): void
{
    // $mailer / $client resolve from the container — never null in practice
}
```

Because the `JobWardenJob` interface pins `handle(JobContext $context)`, PHP
requires added parameters to be **optional** — declare them nullable with a
`null` default. The container still resolves them (the default is only a
fallback if resolution fails). This is the same convention as Laravel's queue:
data in the constructor, services at execution time.

A handler is therefore trivially unit-testable with no container at all:

```php
(new ImportCatalog(storeId: 's-1', mode: ImportMode::Full))
    ->handle($context, client: $fakeClient);
```

### Supported param types

| Declared type | Params JSON | Behavior |
| --- | --- | --- |
| `string` / `int` / `float` / `bool` | scalar | bound verbatim (weak coercion) |
| `array` | array / object | bound verbatim |
| backed enum (`ImportMode`) | its backing value (`"full"`, `3`) | coerced via `::from()`; an invalid value fails listing the valid cases |
| `CarbonImmutable`, `Carbon`, `DateTimeImmutable`, `DateTime` | ISO-8601 string | parsed as the declared class |
| `DateTimeInterface` / `CarbonInterface` | ISO-8601 string | parsed as `CarbonImmutable` |
| nullable / defaulted any-of-the-above | `null` or omitted | `null` passes through; an omitted key uses the declared default |

Date-time strings should carry an **explicit offset** (`2026-07-01T09:00:00Z`);
an offsetless string is parsed in the app's default timezone, which makes the
instant deployment-dependent.

### Deliberately unsupported: Eloquent models

A model-typed constructor parameter is **refused** — even with a matching params
key. Pass the key, fetch in `handle()`:

```php
public function __construct(private readonly string $storeId) {}

public function handle(JobContext $context): void
{
    $store = Store::findOrFail($this->storeId);
    // ...
}
```

This is the same behavior Laravel's `SerializesModels` gives you (it stores
class + id and refetches on wake) minus the magic — and here it is load-bearing:
a retry may run minutes later **on another host**, so the handler must decide
what a missing/changed row means (fail? park? skip?), and the dashboard's params
column stays meaningful (`{"storeId": "store-42"}`).

Rich param sets that want structure can hydrate a DTO explicitly at the top of
`handle()` from the constructor-bound values. Keep constructor binding flat.

### Failure modes are loud, by design

| Mistake | What happens |
| --- | --- |
| required param missing from params | refused; attempt fails with the message recorded on `job_attempts.error` / `jobs.last_error` — and `JobClass::dispatch(...)` refuses it **at the dispatch site**, before any row exists |
| invalid enum value | fails, listing the valid cases |
| unparseable / non-string date value | fails, naming the param |
| service-typed constructor param | **refused** — constructors are data-only; receive it in `handle()` |
| `Model`-typed constructor param | **refused** — pass the key, fetch in `handle()` |
| class doesn't implement `JobWardenJob` | rejected before the constructor runs |

The handler never starts in any of these cases, so a binding failure can never
half-execute a non-idempotent job. Whether the failure then retries or parks is
the normal recovery decision: `idempotent → retry within budget, else park`.

## JobContext

`JobContext` is the per-attempt capability handle — think of it as a
CancellationToken with identity and attempt-scoped operations attached. It
carries no job data (that's the constructor's job):

- `$context->jobId`, `$context->attemptId`, `$context->attemptNumber` — identity,
  useful for idempotency keys and logging.
- `$context->stopRequested()` — has the supervisor asked this run to stop?
  (see Graceful stop).
- `$context->artifact(type, name, opts)` — attach a support-case artifact
  (request/response pair, file on a disk, dump) to this attempt; bundled by
  `jobwarden:logs --export`.
- `$context->result([...])` — store the job's completion payload (see Results).
- `$context->batchId`, `$context->batch()` — for a batch member, the batch id and
  a live read of the batch around it: its state, failure policy, progress counts
  (including `skipped`), and the members that did not succeed (with each one's
  error message or cancel reason; a member an operator skipped is listed as
  `skipped` with the error the verdict overrode). `null` for a standalone job. This is what a finalizer reacts to — see
  Batches in the README. Always the job's **own** batch: batches the job is
  merely *gated on* (cross-batch dependencies) are not exposed here — pass their
  ids in params if the handler needs them (see Gating a job on other batches).

## Results

A handler that produces a completion payload stores it with:

```php
public function handle(JobContext $context): void
{
    // ... do the work ...
    $context->result(['imported' => $count, 'report_artifact_id' => $artifactId]);
}
```

The payload lands in `jobs.result` (JSON) and is returned by `GET /jobs/{id}` —
the caller dispatches, holds the job id, polls for a terminal `state`, and reads
`result` when it's `succeeded`. Semantics:

- **Committed atomically with the succeeded transition.** A poller can never see
  `state = succeeded` without the result; a fenced-out child (reaped while
  finishing) never lands one. Nothing persists unless the run succeeds — the
  result is the success-mirror of `last_error`.
- **Last call wins.** Calling `result()` repeatedly just replaces the buffer.
- **Bounded.** Payloads over `jobwarden.results.max_bytes` (default 64 KB) — or
  payloads that aren't JSON-encodable — throw at the call site and fail the run
  loudly.

Generally speaking, **results are not freight**. The result is a completion
summary the poller can act on — counts, ids, statuses, pointers. If the job
produces actual output data (an export, a generated file, a big report), ship
it where bulk data belongs — an S3/filesystem-disk upload, recorded with
`$context->artifact(...)` — and put the location or artifact id in the result.
The size cap exists to enforce exactly this: the hot `jobs` table is not a
blob store.

For **progress** during a run, use logging (below), not `result()` — the result
is a completion payload, invisible until the job succeeds.

## Idempotency

`idempotent(): bool` declares whether a lost or failed run may be automatically
re-executed. The guard is strictly binary: **idempotent → retry** (a fresh
attempt, possibly on another host), **non-idempotent → park** for an operator —
there is no third category.

The engine's recovery decision reads the **`jobs.idempotent` column** (a reaper
deciding about a lost job on a dead host cannot run job code). Dispatching with
`JobClass::dispatch(...)` stamps that column **from the class declaration** —
the method is the single source of truth, never repeated at the dispatch site.
Only the raw `app(JobWarden::class)->dispatch(...)` / HTTP-API path still takes
`['idempotent' => true]` as an option; keep it consistent with the class.

## Logging

Every `Log::` facade call made during a run is captured into `job_logs`, scoped
to the attempt — viewable live in the dashboard and via `jobwarden:logs`. Write
progress markers; they are the timeline an operator sees next to the recorded
error when something parks.

### Never use the `STDOUT` / `STDERR` constants in a handler

Under the prefork execution model, the child closes those constants to reclaim
file descriptors 1/2 into the per-attempt log (that's how a fatal's "dying
words" get captured). The constants then reference **closed** streams, and
`fwrite(STDERR, …)` throws `supplied resource is not a valid stream resource`
— failing the attempt. `Log::` is the first-class channel; if you genuinely
need a raw byte stream (output a supervising process must capture even through
a crash), open the descriptor fresh:

```php
file_put_contents('php://stderr', "raw dying words\n"); // fd 2 → the attempt log under prefork
```

This works identically in both execution modes: under `exec` it's the real
stderr pipe, under `prefork` it lands in the attempt log and is drained into
`job_logs` on reap.

### Connections in a prefork handler

Under `prefork` your handler runs in a fork of the already-booted master, and
what it may safely touch follows one rule: **never reuse a connection that was
opened before the fork.** JobWarden already gives you fresh copies of everything
it can name — its own DB connection, plus the framework's connection-holding
services on the `prefork_forget` config list (the redis, cache, queue, mail and
log managers — exact keys in [CONFIGURATION.md](CONFIGURATION.md)) are reset in
the child, facade access included, so `Cache::get()` or `app('redis')` in a
handler builds fresh connections. Two things that reset can't reach are yours:
an app singleton holding its own socket (an SDK client with keep-alive, a gRPC
channel, a stream a service provider opened), and any object of yours that
*captured* one of those framework managers before the fork — constructor
injection keeps pointing at the master's instance no matter what the container
forgets. Recreate both kinds in a `JobWarden\Events\PreforkChildStarting`
listener (registered once in a service provider; it fires inside every child
before your handler). See
[HOSTING → Fork safety](HOSTING.md#fork-safety-what-jobwarden-resets-and-what-your-app-must).

## Long-running jobs and graceful stop

On deploy/scale-down the supervisor sends SIGTERM and escalates to SIGKILL after
the grace window. A long-running handler cooperates by polling
`$context->stopRequested()` inside its loop:

```php
public function handle(JobContext $context): void
{
    foreach ($this->chunks() as $chunk) {
        if ($context->stopRequested()) {
            return; // checkpoint reached — exit cleanly within the grace window
        }
        $this->process($chunk);
    }
}
```

Cooperation is an optimization, never a requirement: a handler that ignores the
flag is SIGKILLed after the grace period and recorded `stopped`, and recovery
proceeds from the idempotency guard as usual. Correctness never depends on the
handler checking it. Set `max_runtime_sec` so a run that outlives its
expected time is flagged **over runtime** for an operator; it is never killed for
it, so stop the job yourself if it really is hung.

## Events

JobWarden emits three plain Laravel events. Registration is ordinary Laravel —
there is no JobWarden-specific hook to install:

```php
use Illuminate\Support\Facades\Event;
use JobWarden\Events\BatchStateChanged;

Event::listen(BatchStateChanged::class, function (BatchStateChanged $event): void {
    if ($event->to->isTerminal()) {
        Slack::notify("batch {$event->batch->name} finished {$event->to->value}");
    }
});
```

A listener class registered in your `EventServiceProvider` works the same way.
The package itself consumes `JobStateChanged` exactly like this — see
`JobWardenServiceProvider`, which registers `BatchCoordinator::onJobStateChanged`.

| Event | Payload |
| --- | --- |
| `JobWarden\Events\JobStateChanged` | `$job` (Job), `$from`, `$to` (JobState), `$context` (TransitionContext: `actorType`, `actorId`, `reason`), `$eventId` (the `job_events` row id) |
| `JobWarden\Events\AttemptStateChanged` | `$attempt` (JobAttempt), `$from`, `$to` (AttemptState), `$context`, `$eventId` |
| `JobWarden\Events\BatchStateChanged` | `$batch` (Batch), `$from`, `$to` (BatchState), `$reason` (nullable string) |

**They fire after commit.** The state machine dispatches through the connection's
`afterCommit` hook, so a listener never observes a transition that later rolls
back. It also means the listener runs **inline on the committing process**,
synchronously — a slow listener slows the worker that made the transition, and a
listener that throws propagates into that process. Queue your own work
(`ShouldQueue`, or dispatch a JobWarden job) rather than doing anything expensive
in the handler body.

**An event can be lost.** A process that dies between the commit and the listener
never delivers it, and nothing replays it. Everything JobWarden itself derives
from these events is also re-derivable from durable state by the reaper's
reconcile sweep — that is why the sweep exists. Your listener has no such
backstop, so treat it as best-effort: metrics, notifications, cache busting. Do
not put anything load-bearing behind one.

> **Prefer a batch member over a listener.** If the work is "run something when
> this batch finishes", express it in the graph with `dependsOnCompletion` (see
> Batches in the README) rather than in a `BatchStateChanged` listener. To run a
> whole *batch* (or a standalone job) after another batch settles, chain them
> with `dependsOnBatches` / `dependsOnBatchCompletion` — same idea, one level up.
> A member gets retries, attempt tracking, artifacts, cancellation, and reaper
> reconciliation; a listener gets none of them and is dropped on process death.

## Dispatching reference

### `JobClass::dispatch(...)` — the Dispatchable trait

Add `use JobWarden\Dispatch\Dispatchable;` to a job class and dispatch with
constructor arguments — positional (constructor order), named, or both:

```php
use JobWarden\Dispatch\Dispatchable;

final class ImportCatalog implements JobWardenJob
{
    use Dispatchable;
    // ...
}

ImportCatalog::dispatch('store-42', ImportMode::Full);
ImportCatalog::dispatch(storeId: 'store-42', mode: ImportMode::Full);

// options chain first; dispatch() is always the terminal call and returns the Job
$job = ImportCatalog::inLane('reports')
    ->delay(300)                       // seconds (DB clock) — or a DateTimeInterface
    ->priority(5)
    ->maxAttempts(3)
    ->dispatch(storeId: 'store-42', mode: ImportMode::Full);

$job->id; // the row exists — created synchronously, in a transaction
```

What the trait does for you:

- **Args become the params JSON.** Backed enums store their backing value,
  date-times store ISO-8601 with an explicit offset. Models and other objects
  are refused at the dispatch site.
- **The binding is validated before the row is created.** The params round-trip
  through the same factory the worker uses, so a dispatch that would fail to
  bind in the child fails here instead — a typo'd or missing arg never creates
  a job.
- **`idempotent()` stamps the row.** The class declaration is the single source
  of truth; you never repeat `['idempotent' => true]`.
- **No destructor commit.** Unlike Laravel's `PendingDispatch`, an unfinished
  builder chain dispatches nothing — only `dispatch()` creates the row.

Builder options: `inLane`, `delay`, `availableAt`, `priority`, `maxAttempts`,
`maxRuntime`, `named`, `idempotencyKey`, `tags`, `backoff`, `createdBy`,
`dependsOnBatches`, `dependsOnBatchCompletion` (see Gating a job on other
batches, below).

Coexistence: nothing global is intercepted — Laravel's Bus/Queue `dispatch()`
behaves as ever (spec §0). A class using this trait can't also use
`Illuminate\Foundation\Bus\Dispatchable` (same method name), and
`Bus::fake()`/`Queue::fake()` don't see these dispatches — assert on the jobs
table instead.

### The service API

```php
$jw = app(JobWarden::class);

// one-off (params by key; options array — the API/schedule path)
$jw->dispatch(ImportCatalog::class, ['storeId' => 'store-42'], ['idempotent' => true]);

// recurring / one-time schedule (params stored on the schedule row, copied to each run)
$jw->schedule('catalog-nightly', '0 2 * * *', ImportCatalog::class, ['storeId' => 'store-42'], ['idempotent' => true]);
$jw->scheduleOnce('backfill', now()->addHour(), ImportCatalog::class, ['storeId' => 'store-42']);

// batch member
$jw->batch('nightly-sync')
    ->add('import', ImportCatalog::class, ['storeId' => 'store-42'])
    ->dispatch();
```

```jsonc
// HTTP API — same key rule; job_class is validated against the contract
POST /jobwarden/api/jobs
{"job_class": "App\\Jobs\\ImportCatalog", "params": {"storeId": "store-42"}, "idempotent": true}
```

### Gating a job on other batches

Both PHP dispatch surfaces can gate a standalone job on **already-dispatched**
batches — the single-job form of cross-batch chaining (a whole batch gates the
same way via `BatchBuilder::dependsOnBatches`; full semantics under Chaining
batches in the README). The HTTP API does not take these options.

```php
// fluent — batch models or ids
$job = RefreshCache::dependsOnBatches([$etlA, $etlB])->dispatch();

// options array
$jw->dispatch(RefreshCache::class, [], ['depends_on_batches' => [$etlA->id, $etlB->id]]);
$jw->dispatch(NotifyOutcome::class, ['batchId' => $etlA->id], ['depends_on_batch_completion' => [$etlA->id]]);
```

- **`depends_on_batches`** — every upstream must reach `succeeded`, strictly:
  `partial` counts as failure. An upstream ending any other way cancels the job
  as unreachable; if that batch is later repaired and reopens, the job is
  revived automatically and waits again.
- **`depends_on_batch_completion`** — the job runs once the upstream has merely
  **finished**: any terminal verdict, and quiescent (an eagerly-failed batch's
  spared finalizers have drained first). The verdict never dooms it.

The job is born `pending` and promoted by the admit pass — even when every
upstream already succeeded at dispatch time, expect one admit tick of latency.
Referencing a batch that does not exist throws at the dispatch site.

**Reading the upstream outcome.** `JobContext::batch()` is the job's *own*
batch — upstream batches are not in the context. A completion-gated job that
reacts to the upstream verdict (the `NotifyOutcome` shape above) should take
the upstream batch id as a constructor param and read the batch — model or
`GET /batches/{id}` — in `handle()`.
