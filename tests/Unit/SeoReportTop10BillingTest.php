<?php

namespace Tests\Unit;

use App\SeoReports\SeoReportTop10Billing;
use PHPUnit\Framework\TestCase;

class SeoReportTop10BillingTest extends TestCase
{
    public function test_rate_cascades_to_wider_top(): void
    {
        $this->assertSame(13.0, SeoReportTop10Billing::rateForTop10((object) [
            'top10' => 0,
            'top20' => 13,
        ]));
        $this->assertSame(49.0, SeoReportTop10Billing::rateForTop10(['top10' => 49, 'top20' => 13]));
    }

    public function test_month_cap_stops_payment_after_limit(): void
    {
        $rows = [
            ['rate' => 10.0, 'pos' => [3, 4, 12]],
            ['rate' => 10.0, 'pos' => [2, 8, 1]],
        ];
        $result = SeoReportTop10Billing::accrue($rows, ['2026-12-01', '2026-12-02', '2026-12-03'], 25);

        $this->assertSame(5, $result['days10']);
        $this->assertSame(25.0, $result['paid']);
        $this->assertTrue($result['capped']);
        $this->assertSame(15.0, $result['rows'][0]['paid']);
        $this->assertSame(10.0, $result['rows'][1]['paid']);
    }
}
