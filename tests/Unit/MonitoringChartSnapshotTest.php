<?php
namespace Tests\Unit;

use App\Classes\Monitoring\MonitoringChartPositionSeries;
use App\Http\Controllers\MonitoringChartsController;
use Carbon\Carbon;
use PHPUnit\Framework\TestCase;

class MonitoringChartSnapshotTest extends TestCase
{
    public function test_week_label_uses_actual_december_snapshot(): void
    {
        $method = new \ReflectionMethod(MonitoringChartPositionSeries::class, 'rowsToMiddleSeries');
        $method->setAccessible(true);
        $rows = collect([(object) ['pos_bucket' => '2026-11-30', 'snapshot_date' => '2026-12-02', 'middle' => 22]]);
        $series = $method->invoke(null, $rows, 'week');
        $this->assertSame(['02.12.2026' => 22], $series->all());
    }

    public function test_chart_percent_uses_all_keywords_and_excludes_missing_positions(): void
    {
        $controller = new MonitoringChartsController();
        $keywords = new \ReflectionProperty($controller, 'keywords');
        $keywords->setAccessible(true);
        $keywords->setValue($controller, collect(range(1, 180)));
        $positions = collect(array_merge(array_fill(0, 69, 5), array_fill(0, 34, 50), [0, null]));
        $this->assertSame(38.33, $controller->calculatePercentPositionsInTop($positions, 10));
        $keywords->setValue($controller, collect());
        $this->assertSame(0, $controller->calculatePercentPositionsInTop($positions, 10));
    }

    public function test_long_daily_period_reports_week_bucket(): void
    {
        $this->assertSame('week', MonitoringChartPositionSeries::resolveBucket('days', Carbon::parse('2025-12-02'), Carbon::parse('2026-12-02')));
        $this->assertSame('day', MonitoringChartPositionSeries::resolveBucket('days', Carbon::parse('2026-12-01'), Carbon::parse('2026-12-02')));
    }
}
