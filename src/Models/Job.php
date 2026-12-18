<?php

declare(strict_types=1);

namespace JobWarden\Models;

use JobWarden\Models\Concerns\HasUuidv7;
use JobWarden\Models\Concerns\StateGuarded;
use JobWarden\States\JobState;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * The Job (Run): durable intent and verdict that outlive any single execution.
 */
class Job extends JobWardenModel
{
    use HasUuidv7;
    use StateGuarded;

    protected string $baseTable = 'jobs';

    protected $guarded = [];

    /** @var list<string> */
    protected array $displayTimes = ['created_at', 'started_at', 'finished_at'];

    const CREATED_AT = 'created_at';
    const UPDATED_AT = 'updated_at';

    protected function casts(): array
    {
        return [
            'state' => JobState::class,
            'params' => 'array',
            'idempotent' => 'boolean',
            'priority' => 'integer',
            'max_attempts' => 'integer',
            'attempt_count' => 'integer',
            'max_runtime_sec' => 'integer',
            'cancel_requested' => 'boolean',
            'last_error' => 'array',
            'result' => 'array',
            'available_at' => 'datetime',
            'cancel_requested_at' => 'datetime',
            'created_at' => 'datetime',
            'queued_at' => 'datetime',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(Batch::class, 'batch_id');
    }

    public function schedule(): BelongsTo
    {
        return $this->belongsTo(Schedule::class, 'schedule_id');
    }

    public function attempts(): HasMany
    {
        return $this->hasMany(JobAttempt::class, 'job_id');
    }

    public function currentAttempt(): BelongsTo
    {
        return $this->belongsTo(JobAttempt::class, 'current_attempt_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(JobEvent::class, 'job_id');
    }

    public function logs(): HasMany
    {
        return $this->hasMany(JobLog::class, 'job_id');
    }

    public function artifacts(): HasMany
    {
        return $this->hasMany(JobArtifact::class, 'job_id');
    }

    public function tags(): HasMany
    {
        return $this->hasMany(JobTag::class, 'job_id');
    }

    public function dependencies(): HasMany
    {
        return $this->hasMany(JobDependency::class, 'job_id');
    }

    // -- observability read-model scopes (spec §9.1) ----------------------

    public function scopeRunning($query)
    {
        return $query->where('state', JobState::Running->value);
    }

    /** pending | queued | retrying — work that is waiting, not executing. */
    public function scopeWaiting($query)
    {
        return $query->whereIn('state', [JobState::Pending->value, JobState::Queued->value, JobState::Retrying->value]);
    }

    public function scopeFailed($query)
    {
        return $query->where('state', JobState::Failed->value);
    }

    public function scopeOrphaned($query)
    {
        return $query->where('state', JobState::Orphaned->value);
    }

    public function scopeInBatch($query, string $batchId)
    {
        return $query->where('batch_id', $batchId);
    }

    /**
     * Jobs carrying tag `name`: with the given value, a `prefix*` value (prefix
     * match), or any value when $value is ''. All shapes are served by the
     * job_tags (name, value) index; matched job_ids come back straight off it.
     */
    public function scopeWhereTag($query, string $name, string $value = '')
    {
        $tags = JobTag::query()->select('job_id')->where('name', $name);

        if (str_ends_with($value, '*')) {
            $tags->where('value', 'like', addcslashes(substr($value, 0, -1), '%_\\').'%');
        } elseif ($value !== '') {
            $tags->where('value', $value);
        }

        return $query->whereIn('id', $tags);
    }

    /**
     * Free-text operator search. Whitespace-separated tokens AND together:
     * `name:value` tokens hit the tag index (trailing `*` = prefix match, bare
     * `name:` = "has this tag"); anything else matches the class or job name.
     * e.g. `store:AMAZ date:2025-01* Backfill`
     */
    public function scopeSearch($query, string $q)
    {
        foreach (preg_split('/\s+/', trim($q), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $token) {
            $colon = strpos($token, ':');
            if ($colon > 0) {
                $query->whereTag(substr($token, 0, $colon), substr($token, $colon + 1));

                continue;
            }

            $like = '%'.addcslashes($token, '%_\\').'%';
            $query->where(fn ($x) => $x->where('job_class', 'like', $like)->orWhere('name', 'like', $like));
        }

        return $query;
    }

    /**
     * The runtime ceiling a new job is created with: the dispatch's own value,
     * else the configured default. Anything not positive means "no ceiling" —
     * so an explicit 0 opts one job out of the default, and an app still holding
     * a published config that resolves an unset env var to 0 stores null.
     * Every path that creates a job resolves it here.
     */
    public static function runtimeCeiling(mixed $maxRuntimeSec = null): ?int
    {
        $ceiling = (int) ($maxRuntimeSec ?? config('jobwarden.stuck.max_runtime_sec'));

        return $ceiling > 0 ? $ceiling : null;
    }

    /**
     * Running, but past its runtime ceiling — surfaced to an operator as "over
     * runtime", never auto-reaped (spec §5.4). Purely elapsed time: it says
     * nothing about whether the job is advancing.
     *
     * The clock is the CURRENT attempt's, not the job's: jobs.started_at keeps
     * the first start across retries, so it would charge a fresh attempt for
     * earlier attempts and their backoff. An attempt whose child has not reported
     * in yet has no started_at; its claim time stands in, so a child wedged
     * during boot is still caught.
     */
    public function scopeStuck($query)
    {
        $conn = $query->getConnection();
        $grammar = $conn->getQueryGrammar();
        $ceiling = $grammar->wrap($this->qualifyColumn('max_runtime_sec'));
        $attempt = new JobAttempt;
        $started = 'coalesce('.$grammar->wrap($attempt->qualifyColumn('started_at'))
            .', '.$grammar->wrap($attempt->qualifyColumn('created_at')).')';

        $overdue = match ($conn->getDriverName()) {
            'pgsql' => "{$started} < CURRENT_TIMESTAMP - ({$ceiling} * interval '1 second')",
            'sqlite' => "{$started} < datetime('now', '-' || {$ceiling} || ' seconds')",
            'mysql', 'mariadb' => "{$started} < DATE_SUB(CURRENT_TIMESTAMP, INTERVAL {$ceiling} SECOND)",
            default => '1=0',
        };

        return $query->where('state', JobState::Running->value)
            // > 0, not just NOT NULL: older rows may hold a 0 that meant "unset".
            ->where('max_runtime_sec', '>', 0)
            ->whereHas('currentAttempt', fn ($q) => $q->whereRaw($overdue));
    }
}
