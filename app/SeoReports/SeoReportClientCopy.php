<?php

namespace App\SeoReports;

use Carbon\Carbon;

/**
 * Клиентские формулировки отчёта: аудит, трафик, статусы Вебмастера.
 */
class SeoReportClientCopy
{
    /**
     * @param  array<string,mixed>  $audit
     */
    public static function auditLead(array $audit): string
    {
        $pages = (int) ($audit['pages_fetched'] ?? 0);
        $buckets = is_array($audit['buckets'] ?? null) ? $audit['buckets'] : [];
        $critical = (int) ($buckets['critical'] ?? 0);
        $warning = (int) ($buckets['warning'] ?? 0);
        $issues = is_array($audit['top_issues'] ?? null) ? $audit['top_issues'] : [];

        if ($pages < 1 && $critical < 1 && $warning < 1) {
            return '';
        }

        $pagesText = self::pagesPhrase($pages);
        if ($critical > 0) {
            $lead = 'Проверили ' . $pagesText . ' и нашли ' . self::fmtInt($critical) . ' ' . self::plural($critical, 'серьёзную ошибку', 'серьёзные ошибки', 'серьёзных ошибок') . '.';
        } elseif ($warning > 0) {
            $lead = 'Проверили ' . $pagesText . '. Серьёзных ошибок нет, есть ' . self::fmtInt($warning) . ' ' . self::plural($warning, 'предупреждение', 'предупреждения', 'предупреждений') . '.';
        } else {
            $lead = 'Проверили ' . $pagesText . '. Серьёзных ошибок не нашли.';
        }

        $mains = self::auditMains($issues, $critical > 0);
        if ($mains !== []) {
            $lead .= ' Главные: ' . self::joinRu($mains) . '.';
        }

        return $lead;
    }

    /**
     * @param  list<array<string,mixed>>|mixed  $planItems
     */
    public static function auditTasksInPlan($planItems): bool
    {
        if (!is_array($planItems)) {
            return false;
        }
        foreach ($planItems as $item) {
            if (is_array($item) && !empty($item['audit'])) {
                return true;
            }
        }

        return false;
    }

    public static function auditPlanNote(): string
    {
        return 'По этим ошибкам уже сформировали задачи и поставили их в план работ.';
    }

    /**
     * @param  array<string,mixed>  $audit
     */
    public static function auditFinishedLabel(array $audit): ?string
    {
        $raw = trim((string) ($audit['finished_at'] ?? ''));
        if ($raw === '') {
            return null;
        }

        try {
            $at = Carbon::parse($raw)->locale('ru');
        } catch (\Throwable $e) {
            return null;
        }

        return $at->isoFormat('D MMMM, HH:mm');
    }

    /**
     * @param  array<string,mixed>|null  $traffic
     */
    public static function trafficLead(?array $traffic): ?string
    {
        if (!is_array($traffic)) {
            return null;
        }

        $kpis = is_array($traffic['kpis'] ?? null) ? $traffic['kpis'] : [];
        $bounce = self::kpiValue($kpis, 'bounce_rate');
        $depth = self::kpiValue($kpis, 'page_depth');
        $duration = self::kpiValue($kpis, 'avg_visit_duration');
        if ($bounce === null && $depth === null && $duration === null) {
            return null;
        }

        $parts = [];
        if ($bounce !== null) {
            $parts[] = 'отказы — ' . self::fmtDec($bounce, 1) . '%';
        }
        if ($depth !== null) {
            $parts[] = 'глубина просмотра — ' . self::fmtDec($depth, 2);
        }
        if ($duration !== null) {
            $parts[] = 'время на сайте — ' . self::fmtDuration($duration);
        }

        $prefix = !empty($traffic['exclude_direct'])
            ? 'Без прямых заходов '
            : 'По визитам ';
        $lead = $prefix . implode(', ', $parts) . '.';

        $search = is_array($traffic['search'] ?? null) ? $traffic['search'] : [];
        $searchKpis = is_array($search['kpis'] ?? null) ? $search['kpis'] : [];
        $searchVisits = self::kpiValue($searchKpis, 'visits');
        $searchBounce = self::kpiValue($searchKpis, 'bounce_rate');
        if ($searchVisits === null || $searchBounce === null) {
            $fromEngines = self::searchFromEngines(is_array($search['engines'] ?? null) ? $search['engines'] : []);
            if ($searchVisits === null) {
                $searchVisits = $fromEngines['visits'];
            }
            if ($searchBounce === null) {
                $searchBounce = $fromEngines['bounce'];
            }
        }

        if ($searchVisits !== null) {
            $lead .= ' Переходы из поиска: ' . self::fmtInt((int) round($searchVisits));
            if ($searchBounce !== null) {
                $lead .= ', отказы у них ' . self::fmtDec($searchBounce, 1) . '%';
            }
            $lead .= '.';
        }

        return $lead;
    }

    public static function webmasterSeverity(?string $severity): string
    {
        $key = strtoupper(trim((string) $severity));
        $map = [
            'FATAL' => 'Фатальная',
            'CRITICAL' => 'Критичная',
            'POSSIBLE_PROBLEM' => 'Возможная проблема',
            'RECOMMENDATION' => 'Рекомендация',
        ];

        return $map[$key] ?? ($key !== '' ? $key : '—');
    }

    /**
     * @return list<string>
     */
    public static function legacyClientSections(): array
    {
        return ['kpi_goals', 'titlo_checklist', 'titlo_relevance', 'insights'];
    }

    /**
     * @param  list<array<string,mixed>>  $issues
     * @return list<string>
     */
    private static function auditMains(array $issues, bool $criticalOnly): array
    {
        $out = [];
        foreach ($issues as $issue) {
            if (!is_array($issue)) {
                continue;
            }
            $severity = (string) ($issue['severity'] ?? '');
            if ($criticalOnly && $severity !== '' && $severity !== 'critical') {
                continue;
            }
            $count = (int) ($issue['count'] ?? 0);
            $phrase = self::issuePhrase((string) ($issue['code'] ?? ''), (string) ($issue['title'] ?? ''), $count);
            if ($phrase === '') {
                continue;
            }
            $out[] = $phrase;
            if (count($out) >= 4) {
                break;
            }
        }

        return $out;
    }

    private static function issuePhrase(string $code, string $title, int $count): string
    {
        $n = self::fmtInt($count);
        switch ($code) {
            case 'duplicate_description':
                return $n . ' ' . self::plural($count, 'повторяющееся описание', 'повторяющихся описания', 'повторяющихся описаний');
            case 'duplicate_title':
                return $n . ' ' . self::plural($count, 'повторяющийся заголовок', 'повторяющихся заголовка', 'повторяющихся заголовков');
            case 'http_4xx':
                return $n . ' ' . self::plural($count, 'страница с ошибкой', 'страницы с ошибкой', 'страниц с ошибкой');
            case 'duplicate_content':
                return $n . ' ' . self::plural($count, 'страница с одинаковым текстом', 'страницы с одинаковым текстом', 'страниц с одинаковым текстом');
            case 'broken_internal_link':
                return $n . ' ' . self::plural($count, 'битая внутренняя ссылка', 'битые внутренние ссылки', 'битых внутренних ссылок');
            case 'empty_description':
                return $n . ' ' . self::plural($count, 'страница без описания', 'страницы без описания', 'страниц без описания');
            case 'empty_title':
                return $n . ' ' . self::plural($count, 'страница без заголовка', 'страницы без заголовка', 'страниц без заголовка');
            case 'www_both_available':
                return 'сайт открывается и с www, и без';
            case 'http_https_both_available':
                return 'сайт открыт и по http, и по https';
        }

        $title = trim($title);
        if ($title === '') {
            return '';
        }
        if ($count > 1) {
            return $n . ' — ' . mb_strtolower($title);
        }

        return mb_strtolower($title);
    }

    /**
     * @param  list<string>  $items
     */
    private static function joinRu(array $items): string
    {
        $count = count($items);
        if ($count === 1) {
            return $items[0];
        }
        $last = array_pop($items);

        return implode(', ', $items) . ' и ' . $last;
    }

    private static function pagesPhrase(int $pages): string
    {
        if ($pages < 1) {
            return 'страницы сайта';
        }

        return self::fmtInt($pages) . ' ' . self::plural($pages, 'страницу', 'страницы', 'страниц');
    }

    private static function plural(int $n, string $one, string $few, string $many): string
    {
        $n = abs($n) % 100;
        $n1 = $n % 10;
        if ($n > 10 && $n < 20) {
            return $many;
        }
        if ($n1 > 1 && $n1 < 5) {
            return $few;
        }
        if ($n1 === 1) {
            return $one;
        }

        return $many;
    }

    /**
     * @param  array<string,mixed>  $kpis
     */
    private static function kpiValue(array $kpis, string $metric): ?float
    {
        if (!isset($kpis[$metric]) || !is_array($kpis[$metric])) {
            return null;
        }
        $value = $kpis[$metric]['value'] ?? null;
        if ($value === null || $value === '') {
            return null;
        }

        return (float) $value;
    }

    /**
     * @param  list<array<string,mixed>>  $engines
     * @return array{visits:?float,bounce:?float}
     */
    private static function searchFromEngines(array $engines): array
    {
        $visits = 0.0;
        $bounceWeighted = 0.0;
        $hasVisits = false;
        $hasBounce = false;
        foreach ($engines as $row) {
            if (!is_array($row)) {
                continue;
            }
            $rowVisits = isset($row['visits']) ? (float) $row['visits'] : 0.0;
            if ($rowVisits <= 0) {
                continue;
            }
            $hasVisits = true;
            $visits += $rowVisits;
            if (isset($row['bounce_rate']) && $row['bounce_rate'] !== null && $row['bounce_rate'] !== '') {
                $hasBounce = true;
                $bounceWeighted += $rowVisits * (float) $row['bounce_rate'];
            }
        }

        return [
            'visits' => $hasVisits ? $visits : null,
            'bounce' => ($hasBounce && $visits > 0) ? ($bounceWeighted / $visits) : null,
        ];
    }

    private static function fmtInt(int $n): string
    {
        return number_format($n, 0, '', ' ');
    }

    private static function fmtDec(float $n, int $decimals): string
    {
        return number_format($n, $decimals, ',', ' ');
    }

    private static function fmtDuration(float $sec): string
    {
        $sec = (int) round($sec);

        return sprintf('%d:%02d', intdiv($sec, 60), $sec % 60);
    }
}
