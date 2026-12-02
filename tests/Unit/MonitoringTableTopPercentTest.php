<?php

namespace Tests\Unit;

use App\Classes\Monitoring\Helper;
use App\Classes\Monitoring\MonitoringChildRowsService;
use App\Classes\Monitoring\PositionsPercentCalculate;
use App\Http\Controllers\MonitoringController;
use Carbon\Carbon;
use PHPUnit\Framework\TestCase;

class MonitoringTableTopPercentTest extends TestCase
{
    private $container;

    protected function setUp(): void
    {
        parent::setUp();
        $this->container = \Illuminate\Container\Container::getInstance();
        $container = new \Illuminate\Container\Container();
        $container->instance('translator', new \Illuminate\Translation\Translator(new \Illuminate\Translation\ArrayLoader(), 'en'));
        \Illuminate\Container\Container::setInstance($container);
    }

    protected function tearDown(): void
    {
        \Illuminate\Container\Container::setInstance($this->container);
        parent::tearDown();
    }

    public function test_partial_coverage_uses_all_project_keywords(): void
    {
        $positions = collect(array_merge(array_fill(0, 69, 10), array_fill(0, 34, 50)));
        $calc = new PositionsPercentCalculate($positions, 180);
        $this->assertSame(38.33, $calc->top10());
        $this->assertSame(57.22, $calc->top100());
        $this->assertSame(23.0, (float) $calc->middle());
    }

    public function test_missing_positions_are_not_hits_and_do_not_erase_valid_hits(): void
    {
        $this->assertSame(20.0, (float) Helper::calculateTopPercentByPositions(collect([5, null, '', 0, -1]), 10, 5));
        $this->assertSame(20.0, (float) Helper::calculateTopPercentByPositions(collect([5, null, '', 0, -1]), 10));
        $this->assertSame(0.0, (float) Helper::calculateTopPercentByPositions(collect(), 10, 0));
        $this->assertSame(0.0, (float) Helper::calculateTopPercentByPositions(collect([1]), 10, 0));
    }

    public function test_current_and_history_rows_use_same_filtered_group_denominator(): void
    {
        $controller = new MonitoringController();
        $engine = $this->engine(10);
        $current = $controller->calculateTopPercent($this->positions([5, 50], '2026-12-02'), $engine, collect(), false, 4);
        $older = $controller->calculateTopPercent($this->positions([50], '2026-11-02'), $engine, collect(), false, 4);
        $this->assertSame(25.0, (float) $current->top_10_raw);
        $this->assertSame(0.0, (float) $older->top_10_raw);
        $this->assertSame(27.5, $current->middle_position);
        $service = new MonitoringChildRowsService($controller);
        $method = new \ReflectionMethod($service, 'applyPeriodOverPeriodDeltas');
        $method->setAccessible(true);
        $rows = $method->invoke($service, collect([$older, $current]));
        $this->assertSame('25 (+25)', $rows->first()->top_10);
    }

    public function test_default_caller_counts_all_project_keywords_and_within_month_delta(): void
    {
        $controller = new MonitoringController();
        $positions = $this->positions([5, 50], '2026-12-02');
        $positions->push((object) ['monitoring_keyword_id' => 1, 'position' => 50, 'created_at' => Carbon::parse('2026-12-01')]);
        $row = $controller->calculateTopPercent($positions, $this->engine(4), collect());
        $this->assertSame('25 (+25)', $row->top_10);
    }

    public function test_keyword_scope_includes_project_and_group_keywords_without_positions(): void
    {
        $project = $this->getMockBuilder(\App\MonitoringProject::class)
            ->disableOriginalConstructor()->setMethods(['keywords', 'groups'])->getMock();
        $project->method('keywords')->willReturn(collect([(object) ['id' => 1], (object) ['id' => 2], (object) ['id' => 3]]));
        $section = new class {
            public function keywords() { return collect([(object) ['id' => 2], (object) ['id' => 3]]); }
        };
        $groups = $this->getMockBuilder(\stdClass::class)->setMethods(['find'])->getMock();
        $groups->method('find')->willReturnCallback(static function ($id) use ($section) {
            return $id === 7 ? $section : null;
        });
        $project->method('groups')->willReturn($groups);
        $service = new MonitoringChildRowsService(new MonitoringController());
        $method = new \ReflectionMethod($service, 'keywordFilterIds');
        $method->setAccessible(true);
        $this->assertSame([1, 2, 3], $method->invoke($service, $project, null));
        $this->assertSame([2, 3], $method->invoke($service, $project, 7));
        $this->assertSame([1, 2, 3], $method->invoke($service, $project, 99));
    }

    public function test_all_regions_keep_keyword_by_region_denominator(): void
    {
        $calc = new PositionsPercentCalculate(collect([5, 5, 50]), 4 * 2);
        $this->assertSame(25.0, (float) $calc->top10());
        $this->assertSame(37.5, $calc->top100());
    }

    public function test_empty_project_is_safe(): void
    {
        $row = (new MonitoringController())->calculateTopPercent(collect(), $this->engine(0), collect(), false, 0);
        $this->assertSame('0', $row->top_10);
        $this->assertSame(0.0, (float) $row->middle_position);
        $this->assertNull($row->latest_created);
    }

    private function positions(array $values, string $date)
    {
        return collect($values)->map(static function ($position, $index) use ($date) {
            return (object) ['monitoring_keyword_id' => $index + 1, 'position' => $position, 'created_at' => Carbon::parse($date)];
        });
    }

    private function engine(int $words)
    {
        $project = new class($words) implements \ArrayAccess {
            private $words;
            public function __construct($words) { $this->words = $words; }
            public function keywords() { return collect(array_fill(0, $this->words, 1)); }
            public function offsetExists($offset) { return $offset === 'budget'; }
            public function offsetGet($offset) { return null; }
            public function offsetSet($offset, $value) {}
            public function offsetUnset($offset) {}
        };
        return (object) ['id' => 1019, 'project' => $project];
    }
}
