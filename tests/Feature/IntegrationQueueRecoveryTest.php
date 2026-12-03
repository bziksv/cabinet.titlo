<?php

namespace Tests\Feature;

use App\IntegrationAnalysis;
use App\Services\Integration\IntegrationAnalysisDispatcher;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Config\Repository;
use Illuminate\Queue\QueueManager;
use Illuminate\Queue\Connectors\DatabaseConnector;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

class IntegrationQueueRecoveryTest extends TestCase
{
    private $app;
    private $db;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app = new Container;
        Container::setInstance($this->app);
        $this->app->instance('config', new Repository([
            'queue' => ['default' => 'database', 'connections' => ['database' => [
                'driver' => 'database', 'table' => 'jobs', 'queue' => 'default', 'retry_after' => 1001,
            ]]],
        ]));
        $capsule = new Capsule($this->app);
        $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $capsule->setEventDispatcher(new Dispatcher($this->app));
        $capsule->setAsGlobal();
        $capsule->bootEloquent();
        $this->db = $capsule->getConnection();
        $this->app->instance('db', $capsule->getDatabaseManager());
        $this->app->instance('events', new Dispatcher($this->app));
        $queue = new QueueManager($this->app);
        $queue->addConnector('database', function () use ($capsule) {
            return new DatabaseConnector($capsule->getDatabaseManager());
        });
        $this->app->instance('queue', $queue);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($this->app);
        $this->db->getSchemaBuilder()->create('integration_analyses', function ($t) {
            $t->bigIncrements('id');
            foreach (['public_id', 'progress_hash', 'status', 'url', 'phrase'] as $name) {
                $t->string($name)->nullable();
            }
            $t->unsignedBigInteger('user_id');
            $t->text('request_payload')->nullable();
            $t->text('error')->nullable();
            $t->timestamps();
        });
        $this->assertFileExists(__DIR__.'/../../database/migrations/2026_12_01_140000_track_integration_analysis_queue_jobs.php', 'Queue tracking migration is required');
        require_once __DIR__.'/../../database/migrations/2026_12_01_140000_track_integration_analysis_queue_jobs.php';
        (new \TrackIntegrationAnalysisQueueJobs)->up();
        $this->db->getSchemaBuilder()->create('jobs', function ($t) {
            $t->bigIncrements('id');
            $t->string('queue');
            $t->longText('payload');
            $t->unsignedInteger('attempts');
            $t->unsignedInteger('reserved_at')->nullable();
            $t->unsignedInteger('available_at');
            $t->unsignedInteger('created_at');
        });
        $this->db->getSchemaBuilder()->create('relevance_progress', function ($t) {
            $t->increments('id'); $t->string('hash'); $t->integer('progress'); $t->integer('error')->default(0);
        });
    }

    private function analysis(array $payload = null): IntegrationAnalysis
    {
        $analysis = IntegrationAnalysis::create([
            'user_id' => 1, 'progress_hash' => uniqid('hash'), 'status' => 'queued',
            'request_payload' => $payload ?? ['hash' => 'request-hash', 'type' => 'phrase'],
        ]);
        $analysis->forceFill(['created_at' => now()->subHour()])->save();
        return $analysis;
    }

    private function runRecovery(int $limit = 20): string
    {
        $command = new \App\Console\Commands\RequeueStuckIntegrationAnalyses;
        $command->setLaravel($this->app);
        $out = new BufferedOutput;
        $command->run(new ArrayInput(['--limit' => $limit]), $out);
        return $out->fetch();
    }

    public function testDispatchStoresRealQueueIdAndIsIdempotent(): void
    {
        $a = $this->analysis();
        $dispatcher = new IntegrationAnalysisDispatcher;
        $dispatcher->dispatch($a);
        $dispatcher->dispatch($a->fresh());
        $this->assertSame(1, DB::table('jobs')->count());
        $this->assertSame((int) DB::table('jobs')->value('id'), (int) $a->fresh()->queue_job_id);
        $this->assertNotEmpty($a->fresh()->queue_dispatch_token);
        $this->assertSame('relevance_normal_priority', DB::table('jobs')->value('queue'));
    }

    public function testDispatchAndTrackingRollBackTogether(): void
    {
        $a = $this->analysis();
        IntegrationAnalysis::updating(function () { throw new \RuntimeException('save failed'); });
        try {
            (new IntegrationAnalysisDispatcher)->dispatch($a);
            $this->fail('Expected failure');
        } catch (\RuntimeException $e) {
            $this->assertSame('save failed', $e->getMessage());
        } finally {
            IntegrationAnalysis::flushEventListeners();
        }
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertNull($a->fresh()->queue_job_id);
    }

    public function testRecoveryChecksOnlyIdsAndNeverRequeuesLegacy(): void
    {
        $legacy = $this->analysis();
        $a = $this->analysis();
        (new IntegrationAnalysisDispatcher)->dispatch($a);
        $this->db->enableQueryLog();
        $out = $this->runRecovery();
        $this->assertContains('legacy=1', $out);
        $this->assertSame(1, DB::table('jobs')->count());
        $this->assertNull($legacy->fresh()->queue_job_id);
        foreach ($this->db->getQueryLog() as $query) {
            if (strpos($query['query'], '"jobs"') !== false) {
                $this->assertNotContains('payload', strtolower($query['query']));
                $this->assertNotContains('like', strtolower($query['query']));
            }
        }
    }

    public function testMissingJobRequeuesOnceWithNewTokenAndGracePeriod(): void
    {
        $a = $this->analysis();
        $dispatcher = new IntegrationAnalysisDispatcher;
        $dispatcher->dispatch($a);
        $old = $a->fresh();
        DB::table('jobs')->delete();
        $a->fresh()->update(['queue_enqueued_at' => now()->subHour()]);
        $this->runRecovery();
        $new = $a->fresh();
        $this->assertSame(1, DB::table('jobs')->count());
        $this->assertNotSame($old->queue_dispatch_token, $new->queue_dispatch_token);
        $this->assertSame(1, $new->request_payload['queue_retries']);
        $this->assertSame('relevance_normal_priority', DB::table('jobs')->where('id', $new->queue_job_id)->value('queue'));
        $this->runRecovery();
        $this->assertSame(1, DB::table('jobs')->count());
        $this->assertFalse($dispatcher->markRunning($a->id, $old->queue_dispatch_token));
        $this->assertTrue($dispatcher->markRunning($a->id, $new->queue_dispatch_token));
        $this->assertSame('running', $a->fresh()->status);
        DB::table('jobs')->delete();
        $this->runRecovery();
        $this->assertSame(0, DB::table('jobs')->count());
    }

    public function testExaminedLimitIsClampedAndFairAcrossPasses(): void
    {
        for ($i = 0; $i < 25; $i++) { $this->analysis(); }
        $this->runRecovery(200);
        $this->assertSame(20, IntegrationAnalysis::where('queue_checked_at', '>', '2000-01-01 00:00:00')->count());
        $this->runRecovery(200);
        $this->assertSame(25, IntegrationAnalysis::where('queue_checked_at', '>', '2000-01-01 00:00:00')->count());
    }

    public function testManualInvocationCannotOverlap(): void
    {
        $file = fopen(sys_get_temp_dir().'/titlo-integration-recovery.lock', 'c');
        flock($file, LOCK_EX);
        try {
            $this->assertContains('already running', $this->runRecovery());
        } finally {
            flock($file, LOCK_UN); fclose($file);
        }
    }

    public function testReservedJobIsNotRequeued(): void
    {
        $a = $this->analysis();
        (new IntegrationAnalysisDispatcher)->dispatch($a);
        $a->fresh()->update(['queue_enqueued_at' => now()->subHour()]);
        DB::table('jobs')->update(['reserved_at' => time()]);
        $this->assertContains('requeued=0', $this->runRecovery());
        $this->assertSame(1, DB::table('jobs')->count());
    }

    public function testRetryCapFailsWithoutDispatch(): void
    {
        $a = $this->analysis(['hash' => 'retry-hash', 'queue_retries' => 2]);
        (new IntegrationAnalysisDispatcher)->dispatch($a);
        $a->fresh()->update(['queue_enqueued_at' => now()->subHour()]);
        DB::table('jobs')->delete();
        $this->assertContains('failed=1', $this->runRecovery());
        $this->assertSame('failed', $a->fresh()->status);
        $this->assertSame(0, DB::table('jobs')->count());
    }

    public function testJobMarksRunningBeforeAnyRelevanceWork(): void
    {
        $a = $this->analysis();
        (new IntegrationAnalysisDispatcher)->dispatch($a);
        $job = unserialize(json_decode(DB::table('jobs')->value('payload'), true)['data']['command']);
        try {
            $job->handle();
        } catch (\Throwable $e) {
            // Deliberately incomplete request fails in Relevance construction, after status transition.
        }
        $this->assertSame('running', $a->fresh()->status);
    }

    public function testOldFailureCannotFailReplacement(): void
    {
        $a = $this->analysis();
        (new IntegrationAnalysisDispatcher)->dispatch($a);
        $job = unserialize(json_decode(DB::table('jobs')->value('payload'), true)['data']['command']);
        $a->fresh()->update(['queue_enqueued_at' => now()->subHour()]);
        DB::table('jobs')->delete();
        $this->runRecovery();
        $job->failed(new \RuntimeException('old failure'));
        $this->assertSame('queued', $a->fresh()->status);
    }

    public function testFinishHandoffIsAtomicAndCannotRestartFirstStage(): void
    {
        $a = $this->analysis();
        $d = new IntegrationAnalysisDispatcher;
        $d->dispatch($a);
        $a = $a->fresh();
        $this->assertTrue($d->markRunning($a->id, $a->queue_dispatch_token));
        $job = new \App\Jobs\Relevance\RunRelevanceAnalyseQueue((new \ReflectionClass(\App\Relevance::class))->newInstanceWithoutConstructor());
        $d->dispatchFinish($a->id, $a->queue_dispatch_token, $job, 'relevance_normal_priority');
        $d->dispatchFinish($a->id, $a->queue_dispatch_token, $job, 'relevance_normal_priority');
        $this->assertSame(2, DB::table('jobs')->count());
        $this->assertSame('finish', $a->fresh()->queue_stage);
        $this->assertFalse($d->markRunning($a->id, $a->queue_dispatch_token));
    }
}
