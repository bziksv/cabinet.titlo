<?php
namespace Tests\Unit;

use App\SiteAuditSchedule;
use Carbon\Carbon;
use PHPUnit\Framework\TestCase;

class SiteAuditMonthlyScheduleTest extends TestCase
{
    public function test_calendar_months_keep_requested_day(): void
    {
        $schedule = new SiteAuditSchedule();
        $schedule->setDateFormat('Y-m-d H:i:s');
        $schedule->frequency = 'monthly';
        $schedule->settings_json = ['month_day' => 31, 'hour' => 2];
        foreach ([
            ['2027-01-31 02:00:00', '2027-02-28 02:00:00'],
            ['2028-01-31 02:00:00', '2028-02-29 02:00:00'],
            ['2027-02-28 02:00:00', '2027-03-31 02:00:00'],
            ['2027-04-01 00:00:00', '2027-04-30 02:00:00'],
            ['2027-12-31 02:00:00', '2028-01-31 02:00:00'],
        ] as $case) {
            $this->assertSame($case[1], $schedule->computeNextRun(Carbon::parse($case[0], 'Europe/Moscow'))->format('Y-m-d H:i:s'));
            $this->assertSame(31, $schedule->settings_json['month_day']);
        }
    }

    public function test_thirtieth_returns_after_february_and_weekly_is_unchanged(): void
    {
        $schedule = new SiteAuditSchedule();
        $schedule->frequency = 'monthly';
        $schedule->settings_json = ['month_day' => 30, 'hour' => 2];
        $this->assertSame('2027-02-28 02:00:00', $schedule->computeNextRun(Carbon::parse('2027-01-30 02:00:00'))->format('Y-m-d H:i:s'));
        $this->assertSame('2027-03-30 02:00:00', $schedule->computeNextRun(Carbon::parse('2027-02-28 02:00:00'))->format('Y-m-d H:i:s'));
        $schedule->frequency = 'weekly';
        $schedule->settings_json = ['weekday' => 1, 'hour' => 2, 'month_day' => 30];
        $this->assertSame('2027-02-01 02:00:00', $schedule->computeNextRun(Carbon::parse('2027-01-31 02:00:00'))->format('Y-m-d H:i:s'));
    }

    public function test_legacy_schedule_keeps_next_date_and_persists_day(): void
    {
        $schedule = new SiteAuditSchedule();
        $schedule->setDateFormat('Y-m-d H:i:s');
        $schedule->frequency = 'monthly';
        $schedule->settings_json = ['weekday' => 3, 'hour' => 2];
        $schedule->next_run_at = Carbon::parse('2027-01-30 02:00:00', 'Europe/Moscow');
        $this->assertSame('2027-01-30 02:00:00', $schedule->computeNextRun(Carbon::parse('2027-01-01', 'Europe/Moscow'))->format('Y-m-d H:i:s'));
        $this->assertSame('2027-02-28 02:00:00', $schedule->computeNextRun(Carbon::parse('2027-01-30 02:00:00', 'Europe/Moscow'))->format('Y-m-d H:i:s'));
        $this->assertSame(30, $schedule->settings_json['month_day']);
    }
}
