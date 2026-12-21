<?php

namespace Tests\Feature;

use App\Services\SiteAudit\SiteAuditFindingCopyResolver;
use App\SiteAuditFindingCopy;
use App\Support\SchemaMemo;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;

class SiteAuditFindingCopyResolverTest extends TestCase
{
    /** @var \Illuminate\Foundation\Application */
    private $app;

    /** @var \Illuminate\Database\Connection */
    private $db;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app = new \Illuminate\Foundation\Application(dirname(__DIR__, 2));
        Container::setInstance($this->app);
        $this->app->instance('config', new Repository([
            'site_audit' => [
                'findings' => [
                    'http_4xx' => [
                        'phase' => 'A',
                        'severity' => 'critical',
                        'title' => 'Ошибки 4xx',
                        'description' => 'Страница отвечает клиентской ошибкой (404, 403 и т.п.).',
                    ],
                    'duplicate_title' => [
                        'phase' => 'A',
                        'severity' => 'critical',
                        'title' => 'Дубли TITLE',
                        'description' => 'Несколько страниц с одинаковым TITLE.',
                    ],
                ],
            ],
        ]));
        $capsule = new Capsule($this->app);
        $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $capsule->setAsGlobal();
        $capsule->bootEloquent();
        $this->db = $capsule->getConnection();
        $this->app->instance('db', $capsule->getDatabaseManager());
        $this->app->bind('db.schema', function () {
            return $this->db->getSchemaBuilder();
        });
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($this->app);
        foreach (['tables' => [], 'columns' => [], 'tablesWarmed' => false] as $name => $value) {
            $p = new \ReflectionProperty(SchemaMemo::class, $name);
            $p->setAccessible(true);
            $p->setValue(null, $value);
        }

        $schema = $this->db->getSchemaBuilder();
        $schema->create('site_audit_finding_copies', function ($t) {
            $t->increments('id');
            $t->integer('user_id');
            $t->string('code', 64);
            $t->string('title', 255)->nullable();
            $t->text('help')->nullable();
            $t->text('client_help')->nullable();
            $t->timestamps();
            $t->unique(['user_id', 'code']);
        });
    }

    protected function tearDown(): void
    {
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
        Container::setInstance(null);
        parent::tearDown();
    }

    public function test_without_override_uses_config_title_and_description(): void
    {
        $resolver = new SiteAuditFindingCopyResolver();
        $meta = config('site_audit.findings.http_4xx');

        $this->assertSame('Ошибки 4xx', $resolver->resolveTitle(1, 'http_4xx', $meta));
        $this->assertSame(
            'Страница отвечает клиентской ошибкой (404, 403 и т.п.).',
            $resolver->resolveClientHelp(1, 'http_4xx', $meta)
        );
        $merged = $resolver->mergeCatalog(config('site_audit.findings'), 1);
        $this->assertSame('Ошибки 4xx', $merged['http_4xx']['title']);
        $this->assertArrayNotHasKey('custom_title', $merged['http_4xx']);
    }

    public function test_custom_override_wins_for_owner_only(): void
    {
        $resolver = new SiteAuditFindingCopyResolver();
        $resolver->saveForUser(1, 'http_4xx', [
            'title' => 'Битые страницы 4xx',
            'help' => 'Починить 404 на главном меню',
            'client_help' => 'На сайте есть страницы с ошибкой — их не видят поисковики.',
        ]);

        $meta = config('site_audit.findings.http_4xx');
        $this->assertSame('Битые страницы 4xx', $resolver->resolveTitle(1, 'http_4xx', $meta));
        $this->assertSame('Починить 404 на главном меню', $resolver->resolveStaffHelp(1, 'http_4xx', $meta));
        $this->assertSame(
            'На сайте есть страницы с ошибкой — их не видят поисковики.',
            $resolver->resolveClientHelp(1, 'http_4xx', $meta)
        );

        // Другой пользователь — стандарт
        $this->assertSame('Ошибки 4xx', $resolver->resolveTitle(2, 'http_4xx', $meta));
        $this->assertSame(
            'Страница отвечает клиентской ошибкой (404, 403 и т.п.).',
            $resolver->resolveClientHelp(2, 'http_4xx', $meta)
        );

        $merged = $resolver->mergeCatalog(config('site_audit.findings'), 1);
        $this->assertSame('Битые страницы 4xx', $merged['http_4xx']['title']);
        $this->assertTrue($merged['http_4xx']['custom_title']);
        $this->assertSame('Починить 404 на главном меню', $merged['http_4xx']['custom_help']);
    }

    public function test_clearing_all_fields_deletes_row(): void
    {
        $resolver = new SiteAuditFindingCopyResolver();
        $resolver->saveForUser(1, 'duplicate_title', [
            'title' => 'Одинаковые TITLE',
            'help' => '',
            'client_help' => '',
        ]);
        $this->assertSame(1, SiteAuditFindingCopy::query()->count());

        $resolver->saveForUser(1, 'duplicate_title', [
            'title' => '',
            'help' => '',
            'client_help' => '',
        ]);
        $this->assertSame(0, SiteAuditFindingCopy::query()->count());
        $this->assertSame(
            'Дубли TITLE',
            $resolver->resolveTitle(1, 'duplicate_title', config('site_audit.findings.duplicate_title'))
        );
    }
}
