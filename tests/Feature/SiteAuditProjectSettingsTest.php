<?php
namespace Tests\Feature;

use App\Http\Controllers\SiteAuditController;
use App\SiteAuditProject;
use App\SiteAuditSchedule;
use App\SiteAuditChecklistLink;
use App\Support\SchemaMemo;
use App\Support\SiteAuditLimits;
use App\User;
use Carbon\Carbon;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\HttpException;

class SiteAuditProjectSettingsTest extends TestCase
{
    private $app;
    private $db;
    private $actor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app = new \Illuminate\Foundation\Application(dirname(__DIR__, 2));
        Container::setInstance($this->app);
        $this->app->instance('config', new Repository(['cabinet-demo-cabinet' => ['enabled' => false],
            'site_audit' => ['speed_presets' => ['normal' => []], 'max_concurrency' => 8]]));
        $capsule = new Capsule($this->app);
        $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $capsule->setAsGlobal();
        $capsule->bootEloquent();
        $this->db = $capsule->getConnection();
        $this->app->instance('db', $capsule->getDatabaseManager());
        $this->app->bind('db.schema', function () { return $this->db->getSchemaBuilder(); });
        $this->app->instance('validator', new Factory(new Translator(new ArrayLoader, 'en'), $this->app));
        $this->actor = new User;
        $this->actor->id = 1;
        $this->app->instance('auth', new class($this->actor) {
            private $user;
            public function __construct($user) { $this->user = $user; }
            public function user() { return $this->user; }
        });
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($this->app);
        foreach (['tables' => [], 'columns' => [], 'tablesWarmed' => false] as $name => $value) {
            $p = new \ReflectionProperty(SchemaMemo::class, $name);
            $p->setAccessible(true);
            $p->setValue(null, $value);
        }
        $p = new \ReflectionProperty(SiteAuditLimits::class, 'settingsByUser');
        $p->setAccessible(true);
        $p->setValue(null, [1 => ['SiteAuditSchedules' => ['value' => 2], 'SiteAudit' => ['value' => 1000],
            'SiteAuditConcurrency' => ['value' => 2]], 2 => ['SiteAuditSchedules' => ['value' => 0]]]);
        $schema = $this->db->getSchemaBuilder();
        $schema->create('users', function ($t) { $t->increments('id'); });
        $this->db->table('users')->insert(['id' => 1]);
        $schema->create('site_audit_projects', function ($t) {
            $t->increments('id'); $t->integer('user_id'); $t->integer('team_id')->nullable(); $t->string('domain'); $t->timestamps();
        });
        $schema->create('seo_checklist_teams', function ($t) {
            $t->increments('id'); $t->integer('user_id'); $t->string('title');
        });
        $schema->create('seo_checklist_team_members', function ($t) {
            $t->increments('id'); $t->integer('user_id'); $t->integer('team_id'); $t->string('role');
        });
        $schema->create('site_audit_schedules', function ($t) {
            $t->increments('id'); $t->integer('user_id'); $t->integer('project_id'); $t->string('domain');
            $t->boolean('enabled'); $t->string('frequency'); $t->text('settings_json');
            $t->dateTime('next_run_at')->nullable(); $t->timestamps();
        });
        $schema->create('seo_checklist_projects', function ($t) {
            $t->increments('id'); $t->integer('user_id'); $t->integer('team_id')->nullable();
            $t->integer('owner_user_id')->nullable(); $t->integer('pm_user_id')->nullable(); $t->string('status');
        });
        $schema->create('site_audit_checklist_links', function ($t) {
            $t->increments('id'); $t->integer('site_audit_project_id'); $t->integer('checklist_project_id');
            $t->boolean('enabled'); $t->text('severities_json'); $t->string('stage_mode');
            $t->string('fallback_stage_key'); $t->string('default_role'); $t->integer('created_by');
            foreach (['critical', 'important', 'other'] as $s) { $t->integer('due_days_' . $s); }
            $t->timestamps();
        });
        SiteAuditProject::create(['user_id' => 1, 'domain' => 'example.test', 'team_id' => 1]);
        $this->db->table('seo_checklist_teams')->insert(['id' => 1, 'user_id' => 1, 'title' => 'Team']);
        Carbon::setTestNow(Carbon::parse('2026-12-02 12:00:00'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
        Container::setInstance(null);
        parent::tearDown();
    }

    private function save(array $data): array
    {
        return (new SiteAuditController)->saveProjectSettings(Request::create('/', 'POST', $data), 1)->getData(true);
    }

    public function test_combined_save_returns_safe_json_and_preserves_omitted_sections(): void
    {
        $result = $this->save(['team' => ['team_id' => 1], 'schedule' => ['enabled' => 1,
            'frequency' => 'weekly', 'weekday' => 1, 'hour' => 4, 'pages_limit' => '1 000']]);
        $this->assertTrue($result['ok']);
        $this->assertSame('Team', $result['team_title']);
        $this->assertTrue($result['schedule_enabled']);
        $this->assertSame('07.12.2026 04:00', $result['next_run_at']);
        $this->assertArrayNotHasKey('user', $result);
        $next = SiteAuditSchedule::first()->next_run_at->format('c');
        $this->save(['team' => ['team_id' => null]]);
        $this->assertSame($next, SiteAuditSchedule::first()->next_run_at->format('c'));
    }

    public function test_unchanged_timing_and_crawl_options_do_not_move_next_run(): void
    {
        $data = ['schedule' => ['enabled' => 1, 'frequency' => 'biweekly', 'weekday' => 1, 'hour' => 4]];
        $this->save($data);
        $next = SiteAuditSchedule::first()->next_run_at->format('c');
        Carbon::setTestNow(Carbon::now()->addWeek());
        $data['schedule']['pages_limit'] = 250;
        $this->save($data);
        $this->assertSame($next, SiteAuditSchedule::first()->next_run_at->format('c'));
    }

    public function test_checklist_denial_rolls_back_team_and_schedule(): void
    {
        $this->db->table('seo_checklist_projects')->insert(['id' => 1, 'user_id' => 99, 'status' => 'active']);
        try {
            $this->save(['team' => ['team_id' => null], 'schedule' => ['enabled' => 1],
                'checklist' => ['checklist_project_id' => 1]]);
            $this->fail('Expected checklist access denial');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('checklist.checklist_project_id', $e->errors());
        }
        $this->assertSame(1, SiteAuditProject::first()->team_id);
        $this->assertSame(0, SiteAuditSchedule::count());
    }

    public function test_pm_and_auditor_use_owner_tariff_and_can_change_checklist(): void
    {
        // Доска той же команды: pm/auditor команды могут привязать автозадачи.
        $this->db->table('seo_checklist_projects')->insert([
            'id' => 1, 'user_id' => 1, 'team_id' => 1, 'status' => 'active',
        ]);
        $this->actor->id = 2;
        foreach (['pm', 'auditor'] as $role) {
            SiteAuditChecklistLink::query()->delete();
            SiteAuditSchedule::query()->delete();
            $this->db->table('seo_checklist_team_members')->delete();
            $this->db->table('seo_checklist_team_members')->insert(['user_id' => 2, 'team_id' => 1, 'role' => $role]);
            $this->assertTrue($this->save(['schedule' => ['enabled' => 1]])['ok']);
            $this->assertSame(1, (int) SiteAuditSchedule::first()->user_id);
            $this->assertTrue($this->save(['checklist' => ['checklist_project_id' => 1, 'enabled' => 1]])['ok']);
            $this->assertSame(1, (int) SiteAuditChecklistLink::first()->checklist_project_id);
            $this->assertTrue($this->save(['checklist' => ['checklist_project_id' => null]])['ok']);
            $this->assertSame(0, SiteAuditChecklistLink::count());
            $this->assertSame(1, SiteAuditProject::first()->team_id);
        }
    }

    public function test_enabled_is_required_and_invalid_section_does_not_save_team(): void
    {
        try {
            $this->save(['team' => ['team_id' => null], 'schedule' => ['hour' => 4]]);
            $this->fail('Missing explicit enabled must fail');
        } catch (ValidationException $e) { $this->assertArrayHasKey('schedule.enabled', $e->errors()); }
        $this->assertSame(1, SiteAuditProject::first()->team_id);
    }

    public function test_owner_can_link_then_unlink_checklist_and_disable_schedule(): void
    {
        $this->db->table('seo_checklist_projects')->insert(['id' => 1, 'user_id' => 1, 'status' => 'active']);
        $this->save(['checklist' => ['checklist_project_id' => 1], 'schedule' => ['enabled' => 1]]);
        $this->assertSame(['critical', 'important'], SiteAuditChecklistLink::first()->severities_json);
        $result = $this->save(['checklist' => ['checklist_project_id' => null], 'schedule' => ['enabled' => 0]]);
        $this->assertFalse($result['schedule_enabled']);
        $this->assertNull($result['next_run_at']);
        $this->assertSame(0, SiteAuditChecklistLink::count());
    }

    public function test_tariff_and_quota_failures_roll_back_team_changes(): void
    {
        $property = new \ReflectionProperty(SiteAuditLimits::class, 'settingsByUser');
        $property->setAccessible(true);
        foreach ([0, 1] as $limit) {
            $property->setValue(null, [1 => ['SiteAuditSchedules' => ['value' => $limit]]]);
            if ($limit === 1) {
                SiteAuditSchedule::create(['user_id' => 1, 'project_id' => 999, 'domain' => 'other.test',
                    'enabled' => true, 'frequency' => 'weekly', 'settings_json' => []]);
            }
            try {
                $this->save(['team' => ['team_id' => null], 'schedule' => ['enabled' => 1]]);
                $this->fail('Tariff/quota must reject the entire save');
            } catch (ValidationException $e) { $this->assertArrayHasKey('schedule.enabled', $e->errors()); }
            $this->assertSame(1, SiteAuditProject::first()->team_id);
            $this->assertSame(0, SiteAuditSchedule::where('project_id', 1)->count());
        }
    }

    public function test_participant_outsider_and_demo_cannot_save_settings(): void
    {
        $this->actor->id = 2;
        foreach ([null, 'participant'] as $role) {
            if ($role) {
                $this->db->table('seo_checklist_team_members')->insert(['user_id' => 2, 'team_id' => 1, 'role' => $role]);
            }
            try {
                $this->save(['team' => ['team_id' => null]]);
                $this->fail('Only settings editors may save');
            } catch (HttpException $e) { $this->assertSame(403, $e->getStatusCode()); }
        }
        $this->actor->id = 1;
        $this->actor->email = 'demo@cabinet.titlo.ru';
        $this->app['config']->set('cabinet-demo-cabinet.enabled', true);
        try {
            $this->save(['team' => ['team_id' => null]]);
            $this->fail('Demo must not save');
        } catch (HttpException $e) { $this->assertSame(403, $e->getStatusCode()); }
        $this->assertSame(1, SiteAuditProject::first()->team_id);
    }

    public function test_shared_editor_can_disconnect_team_and_save_schedule_in_same_request(): void
    {
        $this->actor->id = 2;
        $this->db->table('seo_checklist_team_members')->insert(['user_id' => 2, 'team_id' => 1, 'role' => 'pm']);
        $result = $this->save(['team' => ['team_id' => null], 'schedule' => ['enabled' => 1]]);
        $this->assertTrue($result['ok']);
        $this->assertNull($result['team_title']);
        $this->assertSame(1, (int) SiteAuditSchedule::first()->user_id);
        $this->assertSame(1000, SiteAuditSchedule::first()->settings_json['pages_limit']);
    }

    public function test_invalid_team_and_archived_checklist_are_rejected(): void
    {
        try {
            $this->save(['team' => ['team_id' => 99]]);
            $this->fail('Unknown team must not be assigned');
        } catch (ValidationException $e) { $this->assertArrayHasKey('team.team_id', $e->errors()); }
        $this->db->table('seo_checklist_projects')->insert(['id' => 1, 'user_id' => 1, 'status' => 'archived']);
        try {
            $this->save(['team' => ['team_id' => null], 'checklist' => ['checklist_project_id' => 1]]);
            $this->fail('Archived board must not be linked');
        } catch (ValidationException $e) { $this->assertArrayHasKey('checklist.checklist_project_id', $e->errors()); }
        $this->assertSame(1, SiteAuditProject::first()->team_id);
    }

    public function test_timing_changes_recompute_next_run_but_monthly_weekday_does_not(): void
    {
        $this->save(['schedule' => ['enabled' => 1, 'frequency' => 'monthly', 'month_day' => 15, 'hour' => 4]]);
        $this->assertSame('15.12.2026 04:00', $this->save(['schedule' => ['enabled' => 1, 'weekday' => 6]])['next_run_at']);
        $this->assertSame('16.12.2026 04:00', $this->save(['schedule' => ['enabled' => 1, 'month_day' => 16]])['next_run_at']);
    }

}
