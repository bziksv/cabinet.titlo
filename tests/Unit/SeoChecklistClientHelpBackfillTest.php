<?php

namespace Tests\Unit;

use App\Services\SeoChecklist\SeoChecklistClientHelpBackfill;
use App\Support\SeoChecklistDefaultTemplate;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;

class SeoChecklistClientHelpBackfillTest extends TestCase
{
    /** @var Capsule */
    private $capsule;

    protected function setUp(): void
    {
        parent::setUp();
        $app = new Container;
        Container::setInstance($app);
        $app->instance('config', new \Illuminate\Config\Repository([
            'app' => ['timezone' => 'Europe/Moscow'],
        ]));
        $this->capsule = new Capsule($app);
        $this->capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $this->capsule->setAsGlobal();
        $this->capsule->bootEloquent();
        $app->instance('db', $this->capsule->getDatabaseManager());
        $app->instance('db.schema', $this->capsule->getConnection()->getSchemaBuilder());
        Facade::setFacadeApplication($app);

        $schema = $this->capsule->getConnection()->getSchemaBuilder();
        $schema->create('seo_checklist_templates', function (Blueprint $table) {
            $table->increments('id');
            $table->string('code')->nullable();
            $table->boolean('is_system')->default(false);
            $table->timestamps();
        });
        $schema->create('seo_checklist_template_tasks', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('template_id');
            $table->string('code');
            $table->text('client_help')->nullable();
            $table->timestamps();
        });
        $schema->create('seo_checklist_projects', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('template_id')->nullable();
            $table->timestamps();
        });
        $schema->create('seo_checklist_items', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('project_id');
            $table->string('code')->nullable();
            $table->text('client_help')->nullable();
            $table->timestamps();
        });
    }

    protected function tearDown(): void
    {
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
        Container::setInstance(null);
        parent::tearDown();
    }

    public function testDefaultSeedFillsClientHelpForAccessTasks(): void
    {
        $byCode = [];
        foreach (SeoChecklistDefaultTemplate::tasks() as $task) {
            $byCode[$task['code']] = $task;
        }

        $this->assertNotSame('', trim((string) ($byCode['competitors_baseline']['client_help'] ?? '')));
        $this->assertNotSame('', trim((string) ($byCode['metrika_share']['client_help'] ?? '')));
        $this->assertNotSame('', trim((string) ($byCode['webmaster_add']['client_help'] ?? '')));
        $this->assertNotSame('', trim((string) ($byCode['ftp_client']['client_help'] ?? '')));
        $this->assertSame(
            'Подключили семантику к мониторингу позиций и настроили регулярные проверки.',
            $byCode['positions_monitoring']['client_help']
        );
        $this->assertCount(137, SeoChecklistDefaultTemplate::clientHelpByCode());
        foreach (SeoChecklistDefaultTemplate::tasks() as $task) {
            $this->assertNotSame('', trim((string) ($task['client_help'] ?? '')), $task['code']);
        }
    }

    public function testBackfillFillsEmptyHelpAndKeepsExistingText(): void
    {
        $now = date('Y-m-d H:i:s');
        $db = $this->capsule->getConnection();
        $db->table('seo_checklist_templates')->insert([
            ['id' => 1, 'code' => 'seo_default_v1', 'is_system' => 1, 'created_at' => $now, 'updated_at' => $now],
            ['id' => 7, 'code' => 'user_copy', 'is_system' => 0, 'created_at' => $now, 'updated_at' => $now],
        ]);
        $db->table('seo_checklist_template_tasks')->insert([
            ['template_id' => 1, 'code' => 'ftp_client', 'client_help' => 'Текст из системного шаблона', 'created_at' => $now, 'updated_at' => $now],
            ['template_id' => 7, 'code' => 'ftp_client', 'client_help' => null, 'created_at' => $now, 'updated_at' => $now],
            ['template_id' => 7, 'code' => 'custom_keep', 'client_help' => 'Свой текст', 'created_at' => $now, 'updated_at' => $now],
        ]);
        $db->table('seo_checklist_projects')->insert([
            ['id' => 94, 'template_id' => 1, 'created_at' => $now, 'updated_at' => $now],
            ['id' => 95, 'template_id' => 7, 'created_at' => $now, 'updated_at' => $now],
        ]);
        $db->table('seo_checklist_items')->insert([
            ['project_id' => 94, 'code' => 'ftp_client', 'client_help' => null, 'created_at' => $now, 'updated_at' => $now],
            ['project_id' => 94, 'code' => 'metrika_share', 'client_help' => 'Уже своё пояснение', 'created_at' => $now, 'updated_at' => $now],
            ['project_id' => 94, 'code' => 'sa_auto_http_4xx', 'client_help' => null, 'created_at' => $now, 'updated_at' => $now],
            ['project_id' => 95, 'code' => 'ftp_client', 'client_help' => '', 'created_at' => $now, 'updated_at' => $now],
        ]);

        $result = (new SeoChecklistClientHelpBackfill())->run(false);

        $this->assertSame(1, $result['templates']);
        $this->assertSame(2, $result['items']);
        $this->assertSame(0, $result['reports']);
        $this->assertSame(
            'Текст из системного шаблона',
            $db->table('seo_checklist_template_tasks')->where('template_id', 7)->where('code', 'ftp_client')->value('client_help')
        );
        $this->assertSame(
            'Свой текст',
            $db->table('seo_checklist_template_tasks')->where('code', 'custom_keep')->value('client_help')
        );
        $this->assertSame(
            'Текст из системного шаблона',
            $db->table('seo_checklist_items')->where('project_id', 94)->where('code', 'ftp_client')->value('client_help')
        );
        $this->assertSame(
            'Уже своё пояснение',
            $db->table('seo_checklist_items')->where('code', 'metrika_share')->value('client_help')
        );
        $this->assertNull(
            $db->table('seo_checklist_items')->where('code', 'sa_auto_http_4xx')->value('client_help')
        );
        $this->assertSame(
            'Текст из системного шаблона',
            $db->table('seo_checklist_items')->where('project_id', 95)->where('code', 'ftp_client')->value('client_help')
        );
    }
}
