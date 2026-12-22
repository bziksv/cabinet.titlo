<?php

namespace Tests\Unit;

use App\SeoReports\SeoReportClientCopy;
use App\SeoReports\SeoReportLandingTitles;
use Tests\TestCase;

class SeoReportClientCopyTest extends TestCase
{
    public function test_audit_lead_lists_main_critical_issues(): void
    {
        $lead = SeoReportClientCopy::auditLead([
            'pages_fetched' => 165,
            'buckets' => ['critical' => 100, 'warning' => 1255],
            'top_issues' => [
                ['code' => 'duplicate_description', 'title' => 'Дубли Description', 'severity' => 'critical', 'count' => 39],
                ['code' => 'duplicate_title', 'title' => 'Дубли TITLE', 'severity' => 'critical', 'count' => 34],
                ['code' => 'http_4xx', 'title' => 'Ошибки 4xx', 'severity' => 'critical', 'count' => 19],
                ['code' => 'http_https_both_available', 'title' => 'Сайт открыт и по http, и по https', 'severity' => 'critical', 'count' => 1],
            ],
        ]);

        $this->assertStringContainsString('Проверили 165 страниц и нашли 100 серьёзных ошибок.', $lead);
        $this->assertStringContainsString('39 повторяющихся описаний', $lead);
        $this->assertStringContainsString('34 повторяющихся заголовка', $lead);
        $this->assertStringContainsString('19 страниц с ошибкой', $lead);

        $small = SeoReportClientCopy::auditLead([
            'pages_fetched' => 2321,
            'buckets' => ['critical' => 3],
            'top_issues' => [
                ['code' => 'duplicate_description', 'severity' => 'critical', 'count' => 2],
                ['code' => 'http_4xx', 'severity' => 'critical', 'count' => 1],
            ],
        ]);
        $this->assertStringContainsString('2 повторяющихся описания', $small);
        $this->assertStringContainsString('1 страница с ошибкой', $small);
        $this->assertStringContainsString('сайт открыт и по http, и по https', $lead);
        $this->assertStringNotContainsString('Site Audit', $lead);
    }

    public function test_audit_plan_note_only_when_plan_has_audit_tasks(): void
    {
        $this->assertFalse(SeoReportClientCopy::auditTasksInPlan([]));
        $this->assertFalse(SeoReportClientCopy::auditTasksInPlan([
            ['id' => 1, 'title' => 'Собрать семантическое ядро'],
        ]));
        $this->assertTrue(SeoReportClientCopy::auditTasksInPlan([
            ['id' => 2, 'title' => 'Дубли TITLE', 'audit' => ['crawl_id' => 78, 'code' => 'duplicate_title']],
        ]));
        $this->assertSame(
            'По этим ошибкам уже сформировали задачи и поставили их в план работ.',
            SeoReportClientCopy::auditPlanNote()
        );
    }

    public function test_traffic_lead_uses_quality_metrics_and_search(): void
    {
        $lead = SeoReportClientCopy::trafficLead([
            'exclude_direct' => true,
            'kpis' => [
                'bounce_rate' => ['value' => 13.7],
                'page_depth' => ['value' => 2.81],
                'avg_visit_duration' => ['value' => 153],
            ],
            'search' => [
                'kpis' => [
                    'visits' => ['value' => 213],
                    'bounce_rate' => ['value' => 10.4],
                ],
            ],
        ]);

        $this->assertSame(
            'Без прямых заходов отказы — 13,7%, глубина просмотра — 2,81, время на сайте — 2:33. Переходы из поиска: 213, отказы у них 10,4%.',
            $lead
        );
    }

    public function test_webmaster_severity_is_russian(): void
    {
        $this->assertSame('Возможная проблема', SeoReportClientCopy::webmasterSeverity('POSSIBLE_PROBLEM'));
        $this->assertSame('Критичная', SeoReportClientCopy::webmasterSeverity('CRITICAL'));
    }

    public function test_landing_path_key_strips_host_and_slash(): void
    {
        $this->assertSame('/', SeoReportLandingTitles::pathKey('https://uc-vrn.ru/'));
        $this->assertSame('/obuchenie', SeoReportLandingTitles::pathKey('/obuchenie/'));
        $this->assertSame('Главная', SeoReportLandingTitles::titleFor('/', ['/' => 'Главная']));
    }
}
