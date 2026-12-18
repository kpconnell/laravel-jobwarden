<?php

declare(strict_types=1);

namespace JobWarden\Tests\Observability;

use Illuminate\Support\Carbon;
use Illuminate\Support\Env;
use JobWarden\Http\Livewire\Overview;
use JobWarden\JobWarden;
use JobWarden\Models\Job;
use JobWarden\Models\JobAttempt;
use JobWarden\Models\Schedule;
use JobWarden\Scheduling\ScheduleEvaluator;
use JobWarden\States\AttemptState;
use JobWarden\States\JobState;
use JobWarden\Support\SqlTime;
use JobWarden\Tests\Concerns\RefreshesJobWardenSchema;
use JobWarden\Tests\TestCase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * max_runtime_sec end to end: how the default resolves, which dispatch paths
 * store it, and which running jobs the `stuck` scope then flags.
 */
final class RuntimeCeilingTest extends TestCase
{
    use RefreshesJobWardenSchema;

    private const ENV = 'JOBWARDEN_MAX_RUNTIME_SEC';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpJobWardenSchema();
    }

    protected function tearDown(): void
    {
        Env::getRepository()->clear(self::ENV);
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return array<string, array{?string, ?int}> */
    public static function envValues(): array
    {
        return [
            'unset' => [null, null],
            'empty' => ['', null],
            'zero' => ['0', null],
            'false' => ['false', null],
            'negative' => ['-5', null],
            'a ceiling' => ['900', 900],
        ];
    }

    #[DataProvider('envValues')]
    public function test_the_shipped_configs_resolve_the_env_var(?string $value, ?int $expected): void
    {
        $env = Env::getRepository();
        $value === null ? $env->clear(self::ENV) : $env->set(self::ENV, $value);

        foreach (['config/jobwarden.php', 'runtime/config/jobwarden.php'] as $file) {
            $config = require dirname(__DIR__, 2).'/'.$file;
            $this->assertSame($expected, $config['stuck']['max_runtime_sec'], $file);
        }
    }

    public function test_every_dispatch_path_stores_the_configured_default(): void
    {
        config(['jobwarden.stuck.max_runtime_sec' => 900]);

        $this->assertSame([900, 900, 900], $this->ceilingsFromEveryPath());
    }

    public function test_a_published_config_that_resolves_to_zero_stores_no_ceiling(): void
    {
        config(['jobwarden.stuck.max_runtime_sec' => 0]);

        $this->assertSame([null, null, null], $this->ceilingsFromEveryPath());
    }

    public function test_a_dispatch_overrides_or_opts_out_of_the_default(): void
    {
        config(['jobwarden.stuck.max_runtime_sec' => 900]);
        $jobwarden = $this->app->make(JobWarden::class);

        $this->assertSame(60, $jobwarden->dispatch('X', [], ['max_runtime_sec' => 60])->max_runtime_sec);
        $this->assertNull($jobwarden->dispatch('X', [], ['max_runtime_sec' => 0])->max_runtime_sec);

        $batch = $jobwarden->batch('b')
            ->add('own', 'X', options: ['max_runtime_sec' => 60])
            ->add('none', 'X', options: ['max_runtime_sec' => 0])
            ->dispatch();
        $this->assertSame(60, Job::inBatch($batch->id)->where('name', 'own')->sole()->max_runtime_sec);
        $this->assertNull(Job::inBatch($batch->id)->where('name', 'none')->sole()->max_runtime_sec);
    }

    public function test_only_a_running_job_past_a_real_ceiling_is_flagged(): void
    {
        $over = $this->running(ceiling: 60, attemptStartedAgo: 300);
        $this->running(ceiling: 600, attemptStartedAgo: 300);  // within it
        $this->running(ceiling: null, attemptStartedAgo: 300); // none set
        $this->running(ceiling: 0, attemptStartedAgo: 300);    // stored by the old config default

        $this->assertSame([$over->id], Job::stuck()->pluck('id')->all());
    }

    public function test_a_retry_is_not_charged_for_earlier_attempts(): void
    {
        // First started an hour ago; the current attempt is 5 seconds old.
        $this->running(ceiling: 60, attemptStartedAgo: 5, jobStartedAgo: 3600);

        $this->assertSame(0, Job::stuck()->count());
    }

    public function test_an_attempt_whose_child_never_reported_in_is_timed_from_its_claim(): void
    {
        $wedged = $this->running(ceiling: 60, attemptStartedAgo: null, claimedAgo: 300);
        $this->running(ceiling: 60, attemptStartedAgo: null, claimedAgo: 5);

        $this->assertSame([$wedged->id], Job::stuck()->pluck('id')->all());
    }

    public function test_the_overview_labels_it_over_runtime(): void
    {
        JobWarden::auth(fn ($request) => true);
        $this->running(ceiling: 60, attemptStartedAgo: 300);

        Livewire::test(Overview::class)
            ->assertSeeHtml('</span>over runtime</span>')
            ->assertSee('past its max_runtime_sec of 60s')
            ->assertDontSee('stuck')
            ->assertViewHas('attention', fn ($attention) => $attention->count() === 1);
    }

    /** @return list<?int> the ceiling stored by a direct, a batch, and a scheduled dispatch */
    private function ceilingsFromEveryPath(): array
    {
        $jobwarden = $this->app->make(JobWarden::class);
        $direct = $jobwarden->dispatch('X');
        $batch = $jobwarden->batch('b')->add('a', 'X')->dispatch();

        Carbon::setTestNow(Carbon::parse('2026-06-30 12:05:00', 'UTC'));
        $schedule = Schedule::create([
            'name' => 'tick', 'job_class' => 'X', 'kind' => 'recurring',
            'cron_expression' => '*/10 * * * *', 'timezone' => 'UTC', 'enabled' => true,
            'missed_policy' => 'run_latest', 'overlap_policy' => 'allow',
            'last_evaluated_at' => Carbon::now()->subMinutes(15),
        ]);
        $this->app->make(ScheduleEvaluator::class)->evaluate($schedule->id);

        return [
            $direct->max_runtime_sec,
            Job::inBatch($batch->id)->sole()->max_runtime_sec,
            Job::where('schedule_id', $schedule->id)->sole()->max_runtime_sec,
        ];
    }

    /** A running job and its current attempt, with every time set on the DB clock. */
    private function running(?int $ceiling, ?int $attemptStartedAgo, ?int $jobStartedAgo = null, ?int $claimedAgo = null): Job
    {
        $job = Job::create(['job_class' => 'X', 'state' => JobState::Running, 'max_runtime_sec' => $ceiling]);
        $attempt = JobAttempt::create([
            'job_id' => $job->id,
            'attempt_number' => 1,
            'fencing_token' => 1,
            'state' => $attemptStartedAgo === null ? AttemptState::Dispatched : AttemptState::Running,
        ]);

        $conn = $job->getConnection();
        $ago = static fn (?int $s) => $s === null ? null : $conn->raw(SqlTime::nowMinus($conn, $s));
        $conn->table($attempt->getTable())->where('id', $attempt->id)->update([
            'started_at' => $ago($attemptStartedAgo),
            'created_at' => $ago($claimedAgo ?? $attemptStartedAgo),
        ]);
        $conn->table($job->getTable())->where('id', $job->id)->update([
            'current_attempt_id' => $attempt->id,
            'started_at' => $ago($jobStartedAgo ?? $claimedAgo ?? $attemptStartedAgo),
        ]);

        return $job->refresh();
    }
}
