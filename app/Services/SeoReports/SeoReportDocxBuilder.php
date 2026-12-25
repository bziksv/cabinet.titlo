<?php

namespace App\Services\SeoReports;

use App\SeoReports\SeoReport;
use App\SeoReports\SeoReportBrandColor;
use App\SeoReports\SeoReportClientCopy;
use App\SeoReports\SeoReportContract;
use App\SeoReports\SeoReportMetrikaLabels;
use App\SeoReports\SeoReportProject;
use ZipArchive;

/**
 * DOCX (OOXML) без PhpWord — клиентская выгрузка ближе к веб-отчёту.
 */
class SeoReportDocxBuilder
{
    /** @var string hex without # */
    private $brandHex = '1D4ED8';

    /**
     * @return string absolute path to temp .docx
     */
    public function buildToTemp(SeoReportProject $project, SeoReport $report): string
    {
        $path = tempnam(sys_get_temp_dir(), 'sr-docx-');
        if ($path === false) {
            throw new \RuntimeException('Cannot create temp file for DOCX');
        }
        $docx = $path . '.docx';
        @unlink($path);

        $zip = new ZipArchive();
        if ($zip->open($docx, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('Cannot open DOCX zip');
        }

        $zip->addFromString('[Content_Types].xml', $this->contentTypes());
        $zip->addFromString('_rels/.rels', $this->rootRels());
        $zip->addFromString('word/_rels/document.xml.rels', $this->docRels());
        $zip->addFromString('word/document.xml', $this->documentXml($project, $report));
        $zip->addFromString('word/styles.xml', $this->stylesXml());
        $zip->close();

        return $docx;
    }

    private function documentXml(SeoReportProject $project, SeoReport $report): string
    {
        $snapshot = is_array($report->snapshot_json) ? $report->snapshot_json : [];
        $cover = is_array($snapshot['cover'] ?? null) ? $snapshot['cover'] : [];
        $this->brandHex = strtoupper(ltrim(
            SeoReportBrandColor::normalize($cover['agency']['brand_color'] ?? ($project->brand_color ?: '#1d4ed8')),
            '#'
        ));

        $paras = [];
        $paras[] = $this->p((string) ($cover['title'] ?? ('SEO-отчёт · ' . $project->domain)), 'title');
        $meta = $project->domain;
        if (!empty($cover['period_label'])) {
            $meta .= ' · ' . $cover['period_label'];
        }
        if (!empty($cover['compare_label'])) {
            $meta .= ' · сравнение: ' . $cover['compare_label'];
        }
        $paras[] = $this->p($meta, 'muted');
        if (!empty($cover['agency']['name']) || !empty($cover['manager']['name'])) {
            $agency = [];
            if (!empty($cover['agency']['name'])) {
                $agency[] = (string) $cover['agency']['name'];
            }
            if (!empty($cover['manager']['name'])) {
                $agency[] = 'менеджер: ' . $cover['manager']['name'];
            }
            $paras[] = $this->p(implode(' · ', $agency), 'muted');
        }
        $paras[] = $this->spacer();

        $scorecard = is_array($snapshot['scorecard'] ?? null) ? $snapshot['scorecard'] : [];
        if ($scorecard !== []) {
            $cells = [];
            foreach (array_slice($scorecard, 0, 4) as $card) {
                $cells[] = [
                    (string) ($card['label'] ?? ''),
                    (string) ($card['value'] ?? '—'),
                    (string) ($card['delta'] ?? ''),
                ];
            }
            $paras[] = $this->kpiTable($cells);
            $paras[] = $this->spacer();
        }

        if ($report->summary_text || !empty($snapshot['insights'])) {
            $paras[] = $this->p('Резюме и выводы', 'h1');
            if ($report->summary_text) {
                foreach ($this->lines((string) $report->summary_text) as $line) {
                    $paras[] = $this->p(SeoReportMetrikaLabels::localizeText($line));
                }
            } else {
                foreach ((array) ($snapshot['insights'] ?? []) as $b) {
                    $paras[] = $this->bullet(SeoReportMetrikaLabels::localizeText((string) $b));
                }
            }
            $paras[] = $this->spacer();
        }

        $contractType = SeoReportContract::typeFromSnapshot($snapshot);
        $contractTraffic = $contractType === SeoReportContract::TYPE_TRAFFIC && is_array($snapshot['contract']['traffic'] ?? null)
            ? $snapshot['contract']['traffic'] : null;
        if ($contractTraffic) {
            $tb = $contractTraffic;
            $rateDec = fmod((float) ($tb['rate'] ?? 0), 1.0) > 0 ? 2 : 0;
            $paras[] = $this->p(SeoReportContract::sectionTitle($contractType), 'h1');
            $paras[] = $this->p(__('SEO report traffic pay rule'));
            $rows = [
                [__('SEO report search visitors metrika'), $this->num($tb['search_users'] ?? 0)],
                [__('SEO report traffic baseline'), $this->num($tb['baseline'] ?? 0)],
                [__('SEO report counted search visitors'), $this->num($tb['counted'] ?? 0)],
                [__('SEO report traffic rate'), $this->num($tb['rate'] ?? 0, $rateDec) . ' ₽'],
                [__('SEO report traffic amount'), $this->num($tb['amount'] ?? 0) . ' ₽'],
            ];
            if ((float) ($tb['min'] ?? 0) > 0) {
                $rows[] = [__('SEO report traffic min'), $this->num($tb['min']) . ' ₽'];
            }
            if ((float) ($tb['max'] ?? 0) > 0) {
                $rows[] = [__('SEO report traffic max'), $this->num($tb['max']) . ' ₽'];
            }
            $rows[] = [__('SEO report traffic pay due'), $this->num($tb['pay'] ?? 0) . ' ₽'];
            $paras[] = $this->dataTable(['', ''], $rows);
            $reasons = [
                'rate' => __('SEO report traffic reason rate'),
                'min' => __('SEO report traffic reason min'),
                'max' => __('SEO report traffic reason max'),
            ];
            $paras[] = $this->p($reasons[$tb['reason'] ?? 'rate'] ?? '', 'muted');
            $paras[] = $this->spacer();
        }

        $workLog = $contractType === SeoReportContract::TYPE_HOURS && is_array($snapshot['contract']['work_log'] ?? null)
            ? $snapshot['contract']['work_log'] : [];
        if ($workLog !== []) {
            $paras[] = $this->p(SeoReportContract::sectionTitle($contractType), 'h1');
            $rows = [];
            foreach ($workLog as $row) {
                $rows[] = [
                    (string) ($row['n'] ?? ''),
                    (string) ($row['title'] ?? ''),
                    !empty($row['date']) ? date('d.m.Y', strtotime((string) $row['date'])) : '—',
                    (string) ($row['status_label'] ?? ''),
                    (string) ($row['assignee'] ?? '—'),
                    (string) ($row['specialist_comment'] ?? '—'),
                    !empty($row['needs_client_approval']) ? __('Yes') : __('No'),
                    (string) ($row['client_comment'] ?? '—'),
                ];
            }
            $paras[] = $this->dataTable([
                '№',
                __('SEO report work log task'),
                __('SEO report work log date'),
                __('Status'),
                __('SEO report work log assignee'),
                __('SEO report work log specialist comment'),
                __('SEO report work log needs approval'),
                __('SEO report work log client comment'),
            ], $rows);
            $paras[] = $this->spacer();
        }

        $positions = is_array($snapshot['positions'] ?? null) ? $snapshot['positions'] : null;
        $billing = $contractType === SeoReportContract::TYPE_POSITIONS && is_array($positions['billing'] ?? null)
            ? $positions['billing'] : null;
        if ($billing) {
            $paras[] = $this->p('Оплата за ТОП-10', 'h1');
            $budget = (float) ($billing['budget'] ?? 0);
            $paid = (float) ($billing['paid'] ?? 0);
            $top = (int) ($billing['top10_now'] ?? 0);
            $words = (int) ($billing['words'] ?? 0);
            $paras[] = $this->p(
                'Начислено ' . $this->num($paid) . ' ₽ из лимита ' . $this->num($budget) . ' ₽. '
                . 'В ТОП-10 сейчас ' . $this->num($top) . ' из ' . $this->num($words) . '.'
            );
            $paras[] = $this->kpiTable([
                ['Дней в ТОП-10', $this->num($billing['days10'] ?? 0), ''],
                ['Среднее в день', $this->num($billing['avg_day'] ?? 0) . ' ₽', ''],
                ['Лимит месяца', $this->num($budget) . ' ₽', ''],
            ]);
            $paras[] = $this->spacer();
        }

        if ($positions) {
            $sum = is_array($positions['summary'] ?? null) ? $positions['summary'] : [];
            $dyn = is_array($positions['dynamics'] ?? null) ? $positions['dynamics'] : [];
            $paras[] = $this->p('Позиции', 'h1');
            $paras[] = $this->kpiTable([
                ['ТОП-3', (string) ($sum['top3'] ?? '—'), ''],
                ['ТОП-10', (string) ($sum['top10'] ?? '—'), ''],
                ['ТОП-100', (string) ($sum['top100'] ?? '—'), ''],
                ['Динамика', '↑' . (int) ($dyn['improved'] ?? 0) . '  ↓' . (int) ($dyn['worsened'] ?? 0), ''],
            ]);
            $improved = is_array($positions['phrases']['improved'] ?? null) ? $positions['phrases']['improved'] : [];
            if ($improved !== []) {
                $paras[] = $this->p('Рост позиций', 'h2');
                foreach (array_slice($improved, 0, 12) as $row) {
                    $paras[] = $this->bullet(
                        ($row['query'] ?? '—') . ': ' . ($row['pos_from'] ?? '—') . ' → ' . ($row['pos_to'] ?? '—')
                    );
                }
            }
            $worsened = is_array($positions['phrases']['worsened'] ?? null) ? $positions['phrases']['worsened'] : [];
            if ($worsened !== []) {
                $paras[] = $this->p('Падение позиций', 'h2');
                foreach (array_slice($worsened, 0, 12) as $row) {
                    $paras[] = $this->bullet(
                        ($row['query'] ?? '—') . ': ' . ($row['pos_from'] ?? '—') . ' → ' . ($row['pos_to'] ?? '—')
                    );
                }
            }
            $paras[] = $this->spacer();
        }

        $traffic = is_array($snapshot['traffic'] ?? null) ? $snapshot['traffic'] : null;
        if ($traffic) {
            $paras[] = $this->p('Трафик', 'h1');
            if (!empty($traffic['exclude_direct'])) {
                $paras[] = $this->p('Прямые заходы в статистику трафика не включены.', 'muted');
            }
            $lead = SeoReportClientCopy::trafficLead($traffic);
            if ($lead) {
                $paras[] = $this->p($lead);
            }
            $kpis = is_array($traffic['kpis'] ?? null) ? $traffic['kpis'] : [];
            $cells = [];
            foreach ([
                'users' => 'Посетители',
                'visits' => !empty($traffic['exclude_direct']) ? 'Визиты без прямых' : 'Визиты',
                'pageviews' => 'Просмотры',
                'bounce_rate' => 'Отказы',
            ] as $metric => $label) {
                $kpi = is_array($kpis[$metric] ?? null) ? $kpis[$metric] : null;
                $val = '—';
                $delta = '';
                if ($kpi && ($kpi['value'] ?? null) !== null) {
                    $val = $metric === 'bounce_rate'
                        ? $this->num($kpi['value'], 1) . '%'
                        : $this->num($kpi['value']);
                }
                if ($kpi && ($kpi['delta_pct'] ?? null) !== null) {
                    $d = (float) $kpi['delta_pct'];
                    $delta = ($d > 0 ? '+' : '') . $this->num($d, 1) . '%';
                }
                $cells[] = [$label, $val, $delta];
            }
            $paras[] = $this->kpiTable($cells);

            $channels = is_array($traffic['channels'] ?? null) ? $traffic['channels'] : [];
            if ($channels !== []) {
                $paras[] = $this->p('Каналы', 'h2');
                foreach (array_slice($channels, 0, 12) as $row) {
                    $name = SeoReportMetrikaLabels::label($row['name'] ?? '', $row['id'] ?? null);
                    $paras[] = $this->bullet($name . ' — ' . $this->num($row['visits'] ?? 0) . ' визитов');
                }
            }
            $landings = is_array($traffic['landings'] ?? null) ? $traffic['landings'] : [];
            if ($landings !== []) {
                $paras[] = $this->p('Страницы входа', 'h2');
                foreach (array_slice($landings, 0, 15) as $row) {
                    $paras[] = $this->bullet(($row['name'] ?? '—') . ' — ' . $this->num($row['visits'] ?? 0));
                }
            }
            $paras[] = $this->spacer();
        }

        $workDoneItems = is_array($snapshot['work_done']['from_checklist'] ?? null)
            ? $snapshot['work_done']['from_checklist'] : [];
        if ($workDoneItems !== [] || $report->work_done_text) {
            $paras[] = $this->p('Выполненные работы', 'h1');
            foreach ($workDoneItems as $item) {
                $paras[] = $this->bullet((string) ($item['title'] ?? '—'));
                $help = trim((string) ($item['client_help'] ?? ''));
                if ($help !== '') {
                    $paras[] = $this->p($help, 'muted');
                }
            }
            if ($report->work_done_text) {
                foreach ($this->lines((string) $report->work_done_text) as $line) {
                    $paras[] = $this->p($line);
                }
            }
            $paras[] = $this->spacer();
        }

        $workPlanItems = is_array($snapshot['work_plan']['from_checklist'] ?? null)
            ? $snapshot['work_plan']['from_checklist'] : [];
        if ($workPlanItems !== [] || $report->work_plan_text) {
            $paras[] = $this->p('Задачи по Плану следующие', 'h1');
            foreach ($workPlanItems as $item) {
                $paras[] = $this->bullet((string) ($item['title'] ?? '—'));
                $help = trim((string) ($item['client_help'] ?? ''));
                if ($help !== '') {
                    $paras[] = $this->p($help, 'muted');
                }
            }
            if ($report->work_plan_text) {
                foreach ($this->lines((string) $report->work_plan_text) as $line) {
                    $paras[] = $this->p($line);
                }
            }
            $paras[] = $this->spacer();
        }

        $audit = is_array($snapshot['titlo_audit'] ?? null) ? $snapshot['titlo_audit'] : null;
        if ($audit) {
            $paras[] = $this->p('Аудит сайта', 'h1');
            $lead = SeoReportClientCopy::auditLead($audit);
            if ($lead !== '') {
                $paras[] = $this->p($lead);
            }
            if (SeoReportClientCopy::auditTasksInPlan($workPlanItems)) {
                $paras[] = $this->p(SeoReportClientCopy::auditPlanNote());
            }
            $finished = SeoReportClientCopy::auditFinishedLabel($audit);
            if ($finished) {
                $paras[] = $this->p('Проверка завершена: ' . $finished, 'muted');
            }
            $b = is_array($audit['buckets'] ?? null) ? $audit['buckets'] : [];
            $paras[] = $this->kpiTable([
                ['Страниц', $this->num($audit['pages_fetched'] ?? 0), ''],
                ['Грубые', $this->num($b['critical'] ?? 0), ''],
                ['Прочие', $this->num($b['other'] ?? 0), ''],
                ['Предупреждения', $this->num($b['warning'] ?? 0), ''],
            ]);
            $issues = is_array($audit['top_issues'] ?? null) ? array_slice($audit['top_issues'], 0, 10) : [];
            if ($issues !== []) {
                $paras[] = $this->p('Что чинить в первую очередь', 'h2');
                foreach ($issues as $issue) {
                    $title = (string) ($issue['title'] ?? $issue['code'] ?? '—');
                    $cnt = (int) ($issue['count'] ?? 0);
                    $paras[] = $this->bullet($title . ' — ' . $this->num($cnt));
                }
            }
            $paras[] = $this->spacer();
        }

        $uptime = is_array($snapshot['titlo_uptime'] ?? null) ? $snapshot['titlo_uptime'] : null;
        if ($uptime) {
            $paras[] = $this->p('Доступность сайта', 'h1');
            $pct = ($uptime['uptime_percent'] ?? null) !== null
                ? $this->num($uptime['uptime_percent'], 1) . '%'
                : '—';
            $paras[] = $this->p('Доступность: ' . $pct);
            $paras[] = $this->p('Если доступность ниже 92%, нужно менять хостинг или сервер.', 'muted');
            $paras[] = $this->spacer();
        }

        $recs = is_array($snapshot['recommendations'] ?? null) ? $snapshot['recommendations'] : [];
        if ($recs !== []) {
            $paras[] = $this->p('Рекомендации', 'h1');
            foreach ($recs as $r) {
                $paras[] = $this->bullet(($r['priority'] ?? 'P3') . ' — ' . ($r['text'] ?? ''));
            }
        }

        $paras[] = $this->spacer();
        $paras[] = $this->p('SEO-отчёт Titlo · ' . $project->domain, 'muted');

        $body = implode('', $paras);

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main" '
            . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<w:body>' . $body
            . '<w:sectPr><w:pgSz w:w="11906" w:h="16838"/>'
            . '<w:pgMar w:top="851" w:right="851" w:bottom="851" w:left="851"/></w:sectPr>'
            . '</w:body></w:document>';
    }

    /**
     * @param  list<array{0:string,1:string,2:string}>  $cells
     */
    private function kpiTable(array $cells): string
    {
        if ($cells === []) {
            return '';
        }
        $width = (int) floor(9026 / max(1, count($cells)));
        $rows = '';
        $labelRow = '';
        $valueRow = '';
        $deltaRow = '';
        foreach ($cells as $cell) {
            $labelRow .= $this->tc($cell[0], $width, false, true, '64748B', 16);
            $valueRow .= $this->tc($cell[1], $width, true, false, '0F172A', 24);
            $deltaRow .= $this->tc($cell[2], $width, false, false, '64748B', 16);
        }
        $rows .= '<w:tr>' . $labelRow . '</w:tr>';
        $rows .= '<w:tr>' . $valueRow . '</w:tr>';
        $hasDelta = false;
        foreach ($cells as $cell) {
            if (trim($cell[2]) !== '') {
                $hasDelta = true;
                break;
            }
        }
        if ($hasDelta) {
            $rows .= '<w:tr>' . $deltaRow . '</w:tr>';
        }

        return '<w:tbl>'
            . '<w:tblPr>'
            . '<w:tblW w:w="9026" w:type="dxa"/>'
            . '<w:tblBorders>'
            . '<w:top w:val="single" w:sz="4" w:color="E2E8F0"/>'
            . '<w:left w:val="single" w:sz="4" w:color="E2E8F0"/>'
            . '<w:bottom w:val="single" w:sz="4" w:color="E2E8F0"/>'
            . '<w:right w:val="single" w:sz="4" w:color="E2E8F0"/>'
            . '<w:insideH w:val="single" w:sz="4" w:color="E2E8F0"/>'
            . '<w:insideV w:val="single" w:sz="4" w:color="E2E8F0"/>'
            . '</w:tblBorders>'
            . '</w:tblPr>'
            . $rows
            . '</w:tbl>';
    }

    /**
     * @param  list<string>  $headers
     * @param  list<list<string>>  $rows
     */
    private function dataTable(array $headers, array $rows): string
    {
        $width = (int) floor(9026 / max(1, count($headers)));
        $xml = '<w:tr>';
        foreach ($headers as $h) {
            $xml .= $this->tc($h, $width, true, false, '64748B', 16);
        }
        $xml .= '</w:tr>';
        foreach ($rows as $row) {
            $xml .= '<w:tr>';
            foreach ($row as $cell) {
                $xml .= $this->tc(str_replace("\n", ' / ', $cell), $width, false, false, '0F172A', 16);
            }
            $xml .= '</w:tr>';
        }

        return '<w:tbl>'
            . '<w:tblPr>'
            . '<w:tblW w:w="9026" w:type="dxa"/>'
            . '<w:tblBorders>'
            . '<w:top w:val="single" w:sz="4" w:color="E2E8F0"/>'
            . '<w:left w:val="single" w:sz="4" w:color="E2E8F0"/>'
            . '<w:bottom w:val="single" w:sz="4" w:color="E2E8F0"/>'
            . '<w:right w:val="single" w:sz="4" w:color="E2E8F0"/>'
            . '<w:insideH w:val="single" w:sz="4" w:color="E2E8F0"/>'
            . '<w:insideV w:val="single" w:sz="4" w:color="E2E8F0"/>'
            . '</w:tblBorders>'
            . '</w:tblPr>'
            . $xml
            . '</w:tbl>';
    }

    private function tc(string $text, int $width, bool $bold, bool $upper, string $color, int $sz): string
    {
        $display = $upper ? mb_strtoupper($text) : $text;
        $t = htmlspecialchars($display, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $rPr = '<w:rPr>'
            . ($bold ? '<w:b/>' : '')
            . '<w:color w:val="' . $color . '"/>'
            . '<w:sz w:val="' . $sz . '"/><w:szCs w:val="' . $sz . '"/>'
            . '</w:rPr>';

        return '<w:tc>'
            . '<w:tcPr><w:tcW w:w="' . $width . '" w:type="dxa"/>'
            . '<w:shd w:val="clear" w:color="auto" w:fill="F8FAFC"/>'
            . '<w:tcMar><w:top w:w="60" w:type="dxa"/><w:left w:w="80" w:type="dxa"/>'
            . '<w:bottom w:w="60" w:type="dxa"/><w:right w:w="80" w:type="dxa"/></w:tcMar>'
            . '</w:tcPr>'
            . '<w:p><w:pPr><w:spacing w:before="0" w:after="0"/></w:pPr>'
            . '<w:r>' . $rPr . '<w:t xml:space="preserve">' . $t . '</w:t></w:r></w:p>'
            . '</w:tc>';
    }

    private function p(string $text, string $style = 'body'): string
    {
        $t = htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $sz = 20;
        $bold = false;
        $color = '0F172A';
        $before = 60;
        $after = 60;
        if ($style === 'title') {
            $sz = 32;
            $bold = true;
            $before = 0;
            $after = 80;
        } elseif ($style === 'h1') {
            $sz = 24;
            $bold = true;
            $color = $this->brandHex;
            $before = 200;
            $after = 80;
        } elseif ($style === 'h2') {
            $sz = 20;
            $bold = true;
            $color = '334155';
            $before = 140;
            $after = 60;
        } elseif ($style === 'muted') {
            $sz = 18;
            $color = '64748B';
            $before = 20;
            $after = 40;
        }

        $rPr = '<w:rPr>'
            . ($bold ? '<w:b/>' : '')
            . '<w:color w:val="' . $color . '"/>'
            . '<w:sz w:val="' . $sz . '"/><w:szCs w:val="' . $sz . '"/>'
            . '</w:rPr>';

        return '<w:p><w:pPr><w:spacing w:before="' . $before . '" w:after="' . $after . '"/></w:pPr>'
            . '<w:r>' . $rPr . '<w:t xml:space="preserve">' . $t . '</w:t></w:r></w:p>';
    }

    private function bullet(string $text): string
    {
        $t = htmlspecialchars('• ' . $text, ENT_XML1 | ENT_QUOTES, 'UTF-8');

        return '<w:p><w:pPr>'
            . '<w:ind w:left="280"/>'
            . '<w:spacing w:before="20" w:after="20"/>'
            . '</w:pPr>'
            . '<w:r><w:rPr><w:sz w:val="20"/><w:szCs w:val="20"/><w:color w:val="0F172A"/></w:rPr>'
            . '<w:t xml:space="preserve">' . $t . '</w:t></w:r></w:p>';
    }

    private function spacer(): string
    {
        return '<w:p><w:pPr><w:spacing w:before="40" w:after="40"/></w:pPr><w:r><w:t></w:t></w:r></w:p>';
    }

    /**
     * @return list<string>
     */
    private function lines(string $text): array
    {
        $out = [];
        foreach (preg_split("/\r\n|\n|\r/", $text) ?: [] as $line) {
            if (trim($line) !== '') {
                $out[] = $line;
            }
        }

        return $out;
    }

    private function num($v, int $decimals = 0): string
    {
        return number_format((float) $v, $decimals, ',', ' ');
    }

    private function contentTypes(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
            . '<Override PartName="/word/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.styles+xml"/>'
            . '</Types>';
    }

    private function rootRels(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>'
            . '</Relationships>';
    }

    private function docRels(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            . '</Relationships>';
    }

    private function stylesXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<w:styles xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
            . '<w:style w:type="paragraph" w:default="1" w:styleId="Normal">'
            . '<w:name w:val="Normal"/><w:qFormat/>'
            . '<w:rPr><w:rFonts w:ascii="Arial" w:hAnsi="Arial" w:cs="Arial"/>'
            . '<w:sz w:val="20"/><w:szCs w:val="20"/></w:rPr>'
            . '</w:style></w:styles>';
    }
}
