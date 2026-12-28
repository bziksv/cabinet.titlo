<?php

namespace Tests\Unit;

use App\SeoReports\SeoReportContract;
use PHPUnit\Framework\TestCase;

class SeoReportContractTest extends TestCase
{
    public function test_missing_type_defaults_to_positions(): void
    {
        $this->assertSame(SeoReportContract::TYPE_POSITIONS, SeoReportContract::fromSettings([])['type']);
        $this->assertSame(SeoReportContract::TYPE_POSITIONS, SeoReportContract::fromSettings([
            'contract' => ['type' => 'bogus'],
        ])['type']);
    }

    public function test_input_numbers_with_spaces_are_parsed(): void
    {
        $contract = SeoReportContract::fromInput([
            'contract_type' => 'traffic',
            'contract_traffic_baseline' => '5 342',
            'contract_traffic_rate' => '10,5',
            'contract_traffic_min' => "10\u{00A0}900",
            'contract_traffic_max' => '35 900',
        ]);

        $this->assertSame('traffic', $contract['type']);
        $this->assertSame(5342, $contract['traffic']['baseline']);
        $this->assertSame(10.5, $contract['traffic']['rate']);
        $this->assertSame(10900.0, $contract['traffic']['min']);
        $this->assertSame(35900.0, $contract['traffic']['max']);
    }

    public function test_stelinvest_november_hits_the_cap(): void
    {
        $bill = SeoReportContract::trafficBilling(9402, [
            'baseline' => 5342,
            'rate' => 10.0,
            'min' => 10900.0,
            'max' => 35900.0,
        ]);

        $this->assertSame(9402, $bill['search_visits']);
        $this->assertSame(4060, $bill['counted']);
        $this->assertSame(40600.0, $bill['amount']);
        $this->assertSame(35900.0, $bill['pay']);
        $this->assertSame('max', $bill['reason']);
    }

    public function test_low_traffic_pays_minimum_and_never_goes_negative(): void
    {
        $bill = SeoReportContract::trafficBilling(5000, [
            'baseline' => 5342,
            'rate' => 10.0,
            'min' => 10900.0,
            'max' => 35900.0,
        ]);

        $this->assertSame(0, $bill['counted']);
        $this->assertSame(0.0, $bill['amount']);
        $this->assertSame(10900.0, $bill['pay']);
        $this->assertSame('min', $bill['reason']);
    }

    public function test_zero_limits_mean_no_floor_and_no_cap(): void
    {
        $bill = SeoReportContract::trafficBilling(3000, [
            'baseline' => 1000,
            'rate' => 7.0,
            'min' => 0.0,
            'max' => 0.0,
        ]);

        $this->assertSame(14000.0, $bill['pay']);
        $this->assertSame('rate', $bill['reason']);
    }

    public function test_traffic_terms_are_ready_only_with_rate(): void
    {
        $this->assertFalse(SeoReportContract::trafficTermsReady(['baseline' => 0, 'rate' => 0.0, 'min' => 0.0, 'max' => 0.0]));
        $this->assertTrue(SeoReportContract::trafficTermsReady(['baseline' => 0, 'rate' => 5.0, 'min' => 0.0, 'max' => 0.0]));
    }
}
