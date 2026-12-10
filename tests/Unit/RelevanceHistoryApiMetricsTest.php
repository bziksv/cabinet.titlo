<?php

namespace Tests\Unit;

use App\RelevanceHistory;
use App\RelevanceHistoryResult;
use App\Services\Integration\RelevanceAnalysisService;
use App\User;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;

class RelevanceHistoryApiMetricsTest extends TestCase
{
    /** @var Capsule */
    private $db;

    protected function setUp(): void
    {
        parent::setUp();

        $app = new Container;
        Container::setInstance($app);
        $app->instance('config', new \Illuminate\Config\Repository([
            'database' => [
                'heavy_connection' => null,
                'connections' => [],
            ],
        ]));
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);

        $capsule = new Capsule($app);
        $capsule->addConnection([
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
        $capsule->setAsGlobal();
        $capsule->bootEloquent();
        $this->db = $capsule;

        $schema = $capsule->schema();
        $schema->create('relevance_history', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('user_id');
            $table->string('phrase');
            $table->string('main_link');
            $table->string('region')->nullable();
            $table->text('request')->nullable();
            $table->integer('points')->nullable();
            $table->integer('coverage')->nullable();
            $table->integer('density')->nullable();
            $table->integer('position')->nullable();
            $table->integer('coverage_tf')->nullable();
            $table->integer('width')->nullable();
            $table->string('last_check')->nullable();
            $table->timestamps();
        });
        $schema->create('relevance_history_result', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('project_id');
            $table->text('main_page')->nullable();
            $table->text('avg')->nullable();
            $table->text('average_values')->nullable();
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

    public function testListAndDetailExposeStoredMetricsWithoutChangingExistingFields(): void
    {
        $this->insertHistory(1, [
            'points' => 40,
            'coverage' => 55,
            'density' => 11,
            'position' => 4,
            'coverage_tf' => 21,
            'width' => 7,
            'last_check' => '2026-12-01 10:00:00',
        ]);
        RelevanceHistoryResult::create([
            'project_id' => 1,
            'main_page' => $this->compressMeta([
                'countWords' => 500,
                'countSymbols' => 1000.4,
            ]),
            'avg' => $this->compressMeta([
                'countWords' => 800,
                'countSymbols' => 1800.2,
            ]),
            'average_values' => json_encode([
                'points' => 88.2,
                'coverage' => 41.4,
                'coverageTf' => 37.6,
                'densityPercent' => 12.2,
                'width' => 9.5,
            ]),
        ]);

        $this->insertHistory(2, [
            'points' => 55,
            'coverage' => 60,
            'density' => 14,
            'position' => 2,
            'coverage_tf' => 0,
            'width' => 3,
            'last_check' => '2026-12-02 10:00:00',
        ]);
        RelevanceHistoryResult::create([
            'project_id' => 2,
            'main_page' => json_encode([
                'countWords' => 0,
                'countSymbols' => json_encode(3000),
            ]),
            'avg' => json_encode([
                'countWords' => 640,
                'countSymbols' => json_encode(1800),
            ]),
            'average_values' => json_encode([
                'points' => 70,
                'coverage' => 0,
                'coverageTf' => 0,
                'densityPercent' => 0,
                'width' => 0,
            ]),
        ]);

        $items = $this->service()->listHistoriesForLanding($this->user(), 'https://example.com/catalog/item', null, 10);
        $this->assertCount(2, $items);
        $this->assertSame(2, $items[0]['history_id']);
        $this->assertSame(1, $items[1]['history_id']);

        $older = $items[1];
        $this->assertEquals(40, $older['points']);
        $this->assertSame(88, $older['points_ideal']);
        $this->assertEquals(55, $older['coverage']);
        $this->assertEquals(11, $older['density']);
        $this->assertSame(500, $older['text_words']);
        $this->assertSame(800, $older['text_words_avg']);
        $this->assertNull($older['delta_points']);
        $this->assertNull($older['delta_text_words']);
        $this->assertSame(21, $older['coverage_tf']);
        $this->assertSame(7, $older['width']);
        $this->assertSame(1000, $older['text_chars']);
        $this->assertSame(1800, $older['text_chars_avg']);
        $this->assertSame(800, $older['text_chars_deficit']);
        $this->assertSame(41, $older['coverage_ideal']);
        $this->assertSame(12, $older['density_ideal']);
        $this->assertSame(38, $older['coverage_tf_ideal']);
        $this->assertSame(10, $older['width_ideal']);

        $newer = $items[0];
        $this->assertSame(15.0, $newer['delta_points']);
        $this->assertNull($newer['text_words']);
        $this->assertSame(640, $newer['text_words_avg']);
        $this->assertNull($newer['delta_text_words']);
        $this->assertSame(0, $newer['coverage_tf']);
        $this->assertSame(3, $newer['width']);
        $this->assertSame(3000, $newer['text_chars']);
        $this->assertSame(1800, $newer['text_chars_avg']);
        $this->assertSame(0, $newer['text_chars_deficit']);
        $this->assertSame(0, $newer['coverage_ideal']);
        $this->assertSame(0, $newer['density_ideal']);
        $this->assertSame(0, $newer['coverage_tf_ideal']);
        $this->assertSame(0, $newer['width_ideal']);

        $detail = $this->service()->historyDetail(RelevanceHistory::find(1));
        $this->assertSame(1, $detail['history_id']);
        $this->assertSame('фраза', $detail['phrase']);
        $this->assertSame('https://example.com/catalog/item', $detail['url']);
        $this->assertEquals(40, $detail['points']);
        $this->assertSame(88, $detail['points_ideal']);
        $this->assertEquals(55, $detail['coverage']);
        $this->assertEquals(11, $detail['density']);
        $this->assertEquals(4, $detail['position']);
        $this->assertSame(500, $detail['text_words']);
        $this->assertSame(800, $detail['text_words_avg']);
        $this->assertSame('google', $detail['engine']);
        $this->assertSame(20, $detail['top']);
        $this->assertSame(21, $detail['coverage_tf']);
        $this->assertSame(7, $detail['width']);
        $this->assertSame(1000, $detail['text_chars']);
        $this->assertSame(1800, $detail['text_chars_avg']);
        $this->assertSame(800, $detail['text_chars_deficit']);
        $this->assertSame(41, $detail['coverage_ideal']);
        $this->assertSame(12, $detail['density_ideal']);
        $this->assertSame(38, $detail['coverage_tf_ideal']);
        $this->assertSame(10, $detail['width_ideal']);

        $zeroDetail = $this->service()->historyDetail(RelevanceHistory::find(2));
        $this->assertSame(0, $zeroDetail['coverage_tf']);
        $this->assertSame(0, $zeroDetail['text_chars_deficit']);
        $this->assertNull($zeroDetail['text_words']);
        $this->assertSame(3000, $zeroDetail['text_chars']);
    }

    public function testAbsentStoredMetricsStayNull(): void
    {
        $this->insertHistory(3, [
            'points' => 10,
            'coverage' => 1,
            'density' => 2,
            'position' => 9,
            'coverage_tf' => null,
            'width' => null,
            'last_check' => '2026-12-03 10:00:00',
        ]);
        RelevanceHistoryResult::create([
            'project_id' => 3,
            'main_page' => json_encode(['countWords' => 120, 'countSymbols' => 0]),
            'avg' => json_encode(['countWords' => 90, 'countSymbols' => 100]),
            'average_values' => json_encode(['points' => 15]),
        ]);
        $this->insertHistory(4, [
            'points' => 3,
            'coverage' => 4,
            'density' => 5,
            'position' => 6,
            'coverage_tf' => 8,
            'width' => 1,
            'last_check' => '2026-12-04 10:00:00',
        ]);
        RelevanceHistoryResult::create([
            'project_id' => 4,
            'main_page' => null,
            'avg' => null,
            'average_values' => null,
        ]);

        $items = $this->service()->listHistoriesForLanding($this->user(), 'https://example.com/catalog/item', null, 10);
        $this->assertCount(2, $items);
        $byId = [];
        foreach ($items as $item) {
            $byId[$item['history_id']] = $item;
        }
        $row = $byId[3];
        $this->assertSame(120, $row['text_words']);
        $this->assertSame(90, $row['text_words_avg']);
        $this->assertSame(15, $row['points_ideal']);
        $this->assertNull($row['coverage_tf']);
        $this->assertNull($row['width']);
        $this->assertSame(0, $row['text_chars']);
        $this->assertSame(100, $row['text_chars_avg']);
        $this->assertSame(100, $row['text_chars_deficit']);
        $this->assertNull($row['coverage_ideal']);
        $this->assertNull($row['density_ideal']);
        $this->assertNull($row['coverage_tf_ideal']);
        $this->assertNull($row['width_ideal']);

        $detail = $this->service()->historyDetail(RelevanceHistory::find(3));
        $this->assertSame(0, $detail['text_chars']);
        $this->assertSame(100, $detail['text_chars_avg']);
        $this->assertSame(100, $detail['text_chars_deficit']);
        $this->assertNull($detail['coverage_ideal']);
        $this->assertNull($detail['coverage_tf']);
        $this->assertSame(120, $detail['text_words']);
        $this->assertSame(15, $detail['points_ideal']);

        $cleaned = $byId[4];
        $this->assertSame(8, $cleaned['coverage_tf']);
        $this->assertSame(1, $cleaned['width']);
        $this->assertNull($cleaned['text_words']);
        $this->assertNull($cleaned['text_words_avg']);
        $this->assertNull($cleaned['text_chars']);
        $this->assertNull($cleaned['text_chars_avg']);
        $this->assertNull($cleaned['text_chars_deficit']);
        $this->assertNull($cleaned['points_ideal']);
        $this->assertNull($cleaned['coverage_ideal']);
        $this->assertNull($cleaned['density_ideal']);
        $this->assertNull($cleaned['coverage_tf_ideal']);
        $this->assertNull($cleaned['width_ideal']);

        $cleanedDetail = $this->service()->historyDetail(RelevanceHistory::find(4));
        $this->assertSame(8, $cleanedDetail['coverage_tf']);
        $this->assertNull($cleanedDetail['text_chars']);
        $this->assertNull($cleanedDetail['text_chars_deficit']);
        $this->assertNull($cleanedDetail['width_ideal']);
    }

    public function testReferenceDocumentsStoredComparisonMetrics(): void
    {
        $docs = include dirname(__DIR__, 2) . '/config/integration_api_docs.php';
        $byPath = [];
        foreach ($docs as $row) {
            $byPath[$row['method'] . ' ' . $row['path']] = $row['response'];
        }

        $fields = [
            'coverage_tf',
            'width',
            'text_chars',
            'text_chars_avg',
            'text_chars_deficit',
            'coverage_ideal',
            'density_ideal',
            'coverage_tf_ideal',
            'width_ideal',
        ];
        foreach (['GET /relevance/histories', 'GET /relevance/histories/{historyId}'] as $key) {
            $this->assertArrayHasKey($key, $byPath);
            foreach ($fields as $field) {
                $this->assertStringContainsString($field, $byPath[$key], $key . ' ' . $field);
            }
        }

        $controller = file_get_contents(dirname(__DIR__, 2) . '/app/Http/Controllers/Api/V1/RelevanceAnalysisController.php');
        $this->assertNotFalse(strpos($controller, 'return response()->json($this->analyses->historyDetail($history));'));
        $this->assertNotFalse(strpos($controller, "'latest' => \$latest"));
        $this->assertNotFalse(strpos($controller, "'items' => \$items"));
    }

    private function service(): RelevanceAnalysisService
    {
        return new RelevanceAnalysisService;
    }

    private function user(): User
    {
        $user = new User;
        $user->id = 7;

        return $user;
    }

    private function insertHistory(int $id, array $metrics): void
    {
        RelevanceHistory::create(array_merge([
            'id' => $id,
            'user_id' => 7,
            'phrase' => 'фраза',
            'main_link' => 'https://example.com/catalog/item',
            'region' => '213',
            'request' => json_encode([
                'searchEngine' => 'google',
                'region' => '213',
                'count' => 20,
            ]),
        ], $metrics));
    }

    private function compressMeta(array $data): string
    {
        return base64_encode(gzcompress(json_encode($data), 9));
    }
}
