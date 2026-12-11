<?php

namespace Tests\Unit;

use App\SeoChecklist\SeoChecklistItem;
use App\SeoChecklist\SeoChecklistProject;
use App\Services\SeoChecklist\SeoChecklistService;
use Carbon\Carbon;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;

class SeoChecklistRepeatHoldTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $app = new Container;
        Container::setInstance($app);
        $app->instance('config', new \Illuminate\Config\Repository([
            'app' => ['timezone' => 'Europe/Moscow'],
        ]));
        $app->instance('translator', new class implements \Illuminate\Contracts\Translation\Translator {
            public function get($key, array $replace = [], $locale = null)
            {
                return $key;
            }

            public function choice($key, $number, array $replace = [], $locale = null)
            {
                return $key;
            }

            public function getLocale()
            {
                return 'ru';
            }

            public function setLocale($locale)
            {
            }
        });
        $capsule = new Capsule($app);
        $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $capsule->setAsGlobal();
        $capsule->bootEloquent();
        $app->instance('db', $capsule->getDatabaseManager());
        $app->instance('db.schema', $capsule->getConnection()->getSchemaBuilder());
        $app->singleton('date', function () {
            return new \Illuminate\Support\DateFactory;
        });
        $app->instance(\Illuminate\Contracts\Debug\ExceptionHandler::class, new class implements \Illuminate\Contracts\Debug\ExceptionHandler {
            public function report($e)
            {
                throw new \RuntimeException($e->getMessage(), 0, $e);
            }

            public function shouldReport($e)
            {
                return false;
            }

            public function render($request, $e)
            {
                throw $e;
            }

            public function renderForConsole($output, $e)
            {
                throw $e;
            }
        });
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);

        $schema = $capsule->schema();
        $schema->create('users', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name')->nullable();
            $table->string('last_name')->nullable();
            $table->string('email')->nullable();
        });
        $schema->create('seo_checklist_projects', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('user_id')->nullable();
            $table->string('status')->default('active');
            $table->boolean('skip_weekends')->default(false);
            $table->integer('progress_done')->default(0);
            $table->integer('progress_total')->default(0);
            $table->timestamp('last_activity_at')->nullable();
            $table->timestamps();
        });
        $schema->create('seo_checklist_items', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('project_id');
            $table->unsignedInteger('parent_id')->nullable();
            $table->string('code')->nullable();
            $table->string('stage_key')->nullable();
            $table->integer('stage_sort')->default(0);
            $table->integer('sort')->default(0);
            $table->string('title');
            $table->text('help')->nullable();
            $table->string('role')->nullable();
            $table->boolean('is_important')->default(false);
            $table->boolean('include_in_report')->default(false);
            $table->boolean('allows_subtasks')->default(false);
            $table->string('repeat_rule')->nullable();
            $table->text('repeat_hold_statuses')->nullable();
            $table->integer('due_days_from_start')->nullable();
            $table->timestamp('due_at')->nullable();
            $table->text('links_json')->nullable();
            $table->string('status')->default('todo');
            $table->unsignedInteger('assignee_user_id')->nullable();
            $table->timestamp('done_at')->nullable();
            $table->unsignedInteger('done_by')->nullable();
            $table->unsignedInteger('created_by')->nullable();
            $table->integer('time_spent_seconds')->default(0);
            $table->timestamps();
        });

        Carbon::setTestNow(Carbon::parse('2026-12-11 01:20:00', 'Europe/Moscow'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
        Container::setInstance(null);
        parent::tearDown();
    }

    public function testDailyDoneTaskReopensWhenNoCardIsInAHoldStatus(): void
    {
        $project = $this->project();
        $item = $this->item($project, [
            'code' => 'bids',
            'title' => 'Ставки',
            'repeat_rule' => 'every_1',
            'status' => 'done',
            'done_at' => '2026-12-08 12:00:00',
        ]);

        (new SeoChecklistService)->resetRecurringDue();

        $item = $item->fresh();
        $this->assertSame('todo', $item->status);
        $this->assertNull($item->done_at);
    }

    public function testDailyTaskDoesNotReopenWhileAnyCardIsInACheckedStatus(): void
    {
        $project = $this->project();
        $done = $this->item($project, [
            'code' => 'bids',
            'title' => 'Ставки',
            'repeat_rule' => 'every_1',
            'status' => 'done',
            'done_at' => '2026-12-08 12:00:00',
            'repeat_hold_statuses' => ['clarify', 'review'],
        ]);
        $this->item($project, [
            'code' => 'bids__rev_9',
            'title' => 'Ставки',
            'repeat_rule' => null,
            'status' => 'review',
        ]);

        (new SeoChecklistService)->resetRecurringDue();

        $this->assertSame('done', $done->fresh()->status);
        $this->assertSame(2, SeoChecklistItem::query()->count());
    }

    public function testDoingDoesNotBlockWhenItIsNotChecked(): void
    {
        $project = $this->project();
        $done = $this->item($project, [
            'code' => 'bids',
            'title' => 'Ставки',
            'repeat_rule' => 'every_1',
            'status' => 'done',
            'done_at' => '2026-12-08 12:00:00',
            'repeat_hold_statuses' => ['clarify', 'review'],
        ]);
        $this->item($project, [
            'code' => 'bids__rev_9',
            'title' => 'Ставки',
            'status' => 'doing',
        ]);

        (new SeoChecklistService)->resetRecurringDue();

        $this->assertSame('todo', $done->fresh()->status);
    }

    public function testReviewCardDoesNotSpawnWhileReviewIsChecked(): void
    {
        $project = $this->project();
        $item = $this->item($project, [
            'code' => 'bids',
            'title' => 'Ставки',
            'repeat_rule' => 'every_1',
            'status' => 'review',
            'updated_at' => '2026-12-08 12:00:00',
            'due_at' => '2026-12-08 12:00:00',
        ]);

        (new SeoChecklistService)->resetRecurringDue();

        $this->assertSame(1, SeoChecklistItem::query()->count());
        $this->assertSame('review', $item->fresh()->status);
        $this->assertSame('every_1', $item->fresh()->repeat_rule);
    }

    public function testReviewSpawnsWhenReviewIsNotAHoldStatus(): void
    {
        $project = $this->project();
        $item = $this->item($project, [
            'code' => 'bids',
            'title' => 'Ставки',
            'repeat_rule' => 'every_1',
            'status' => 'review',
            'repeat_hold_statuses' => [],
            'updated_at' => '2026-12-08 12:00:00',
            'due_at' => '2026-12-08 12:00:00',
        ]);

        (new SeoChecklistService)->resetRecurringDue();

        $this->assertSame(2, SeoChecklistItem::query()->count());
        $fresh = $item->fresh();
        $this->assertNull($fresh->repeat_rule);
        $spawned = SeoChecklistItem::query()->where('code', 'bids')->first();
        $this->assertNotNull($spawned);
        $this->assertSame('todo', $spawned->status);
        $this->assertSame('every_1', $spawned->repeat_rule);
        $this->assertSame([], $spawned->repeat_hold_statuses);
    }

    private function project(): SeoChecklistProject
    {
        return SeoChecklistProject::query()->create([
            'user_id' => 4,
            'status' => 'active',
            'skip_weekends' => false,
        ]);
    }

    private function item(SeoChecklistProject $project, array $extra): SeoChecklistItem
    {
        return SeoChecklistItem::query()->create(array_merge([
            'project_id' => $project->id,
            'parent_id' => null,
            'stage_key' => 'run',
            'stage_sort' => 1,
            'sort' => 10,
            'title' => 'Задача',
            'role' => 'owner',
            'status' => 'todo',
        ], $extra));
    }
}
