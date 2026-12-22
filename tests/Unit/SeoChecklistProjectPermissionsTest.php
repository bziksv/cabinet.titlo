<?php

namespace Tests\Unit;

use App\SeoChecklist\SeoChecklistProject;
use App\Services\SeoChecklist\SeoChecklistService;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;

class SeoChecklistProjectPermissionsTest extends TestCase
{
    /** @var SeoChecklistService */
    private $service;

    protected function setUp(): void
    {
        parent::setUp();
        $app = new Container;
        Container::setInstance($app);
        $app->instance('config', new \Illuminate\Config\Repository([
            'app' => ['timezone' => 'Europe/Moscow'],
        ]));
        $capsule = new Capsule($app);
        $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $capsule->setAsGlobal();
        $capsule->bootEloquent();
        $app->instance('db', $capsule->getDatabaseManager());
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);

        $schema = $capsule->schema();
        $schema->create('seo_checklist_projects', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('user_id');
            $table->unsignedInteger('owner_user_id')->nullable();
            $table->unsignedInteger('pm_user_id')->nullable();
            $table->unsignedInteger('team_id')->nullable();
            $table->string('status')->default('active');
            $table->timestamps();
        });
        $schema->create('seo_checklist_teams', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('user_id');
            $table->string('title')->nullable();
            $table->timestamps();
        });
        $schema->create('seo_checklist_team_members', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('team_id');
            $table->unsignedInteger('user_id');
            $table->string('role')->default('participant');
            $table->timestamps();
        });

        $this->service = new SeoChecklistService;
    }

    protected function tearDown(): void
    {
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
        Container::setInstance(null);
        parent::tearDown();
    }

    public function testCreatorCanAdministerAndManage(): void
    {
        $project = $this->project(['user_id' => 10, 'owner_user_id' => 20, 'pm_user_id' => 30]);

        $this->assertTrue($this->service->canAdministerProject($project, 10));
        $this->assertTrue($this->service->canManageProject($project, 10));
        $this->assertTrue($this->service->canWorkProject($project, 10));
    }

    public function testResponsibleAndPmCanManageTasksButNotAdminister(): void
    {
        $project = $this->project(['user_id' => 10, 'owner_user_id' => 20, 'pm_user_id' => 30]);

        $this->assertFalse($this->service->canAdministerProject($project, 20));
        $this->assertTrue($this->service->canManageProject($project, 20));
        $this->assertTrue($this->service->canWorkProject($project, 20));

        $this->assertFalse($this->service->canAdministerProject($project, 30));
        $this->assertTrue($this->service->canManageProject($project, 30));
        $this->assertTrue($this->service->canWorkProject($project, 30));
    }

    public function testTeamMemberCanWorkButNotManageTasks(): void
    {
        $project = $this->project([
            'user_id' => 10,
            'owner_user_id' => 20,
            'pm_user_id' => 30,
            'team_id' => 1,
        ]);
        Capsule::table('seo_checklist_teams')->insert([
            'id' => 1,
            'user_id' => 10,
            'title' => 'Team',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        Capsule::table('seo_checklist_team_members')->insert([
            'team_id' => 1,
            'user_id' => 40,
            'role' => 'participant',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertFalse($this->service->canAdministerProject($project, 40));
        $this->assertFalse($this->service->canManageProject($project, 40));
        $this->assertTrue($this->service->canWorkProject($project, 40));
    }

    public function testTeamAuditorPmAndOwnerCanManageTasks(): void
    {
        $project = $this->project([
            'user_id' => 10,
            'owner_user_id' => 20,
            'pm_user_id' => 30,
            'team_id' => 1,
        ]);
        Capsule::table('seo_checklist_teams')->insert([
            'id' => 1,
            'user_id' => 10,
            'title' => 'Team',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        foreach ([
            40 => 'auditor',
            41 => 'pm',
            42 => 'owner',
        ] as $userId => $role) {
            Capsule::table('seo_checklist_team_members')->insert([
                'team_id' => 1,
                'user_id' => $userId,
                'role' => $role,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->assertFalse($this->service->canAdministerProject($project, $userId));
            $this->assertTrue($this->service->canManageProject($project, $userId), $role);
            $this->assertTrue($this->service->canWorkProject($project, $userId), $role);
        }
    }

    public function testStrangerHasNoAccess(): void
    {
        $project = $this->project(['user_id' => 10, 'owner_user_id' => 20, 'pm_user_id' => 30]);

        $this->assertFalse($this->service->canAdministerProject($project, 99));
        $this->assertFalse($this->service->canManageProject($project, 99));
        $this->assertFalse($this->service->canWorkProject($project, 99));
    }

    private function project(array $extra): SeoChecklistProject
    {
        return SeoChecklistProject::query()->create(array_merge([
            'status' => 'active',
        ], $extra));
    }
}
