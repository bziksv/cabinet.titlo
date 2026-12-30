<?php

namespace Tests\Unit;

use App\SeoReports\SeoReportTrafficScope;
use PHPUnit\Framework\TestCase;

class SeoReportTrafficScopeTest extends TestCase
{
    public function test_all_sources_exclude_direct_visits(): void
    {
        $scope = SeoReportTrafficScope::normalize(['traffic_mode' => 'all']);

        $this->assertSame("ym:s:lastsignTrafficSource!='direct'", SeoReportTrafficScope::metrikaFilter($scope));
        $this->assertTrue(SeoReportTrafficScope::excludesDirect($scope));
    }

    public function test_custom_scope_keeps_direct_when_selected(): void
    {
        $scope = SeoReportTrafficScope::normalize([
            'traffic_channels' => ['organic', 'direct'],
        ]);

        $this->assertSame("ym:s:lastsignTrafficSource=.('direct','organic')", SeoReportTrafficScope::metrikaFilter($scope));
        $this->assertFalse(SeoReportTrafficScope::excludesDirect($scope));
    }
}
