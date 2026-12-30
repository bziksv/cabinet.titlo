<?php

namespace App\Services\SeoReports;

use App\DomainInformation;
use App\DomainMonitoring;
use App\ProjectRelevanceHistory;
use App\SeoChecklist\SeoChecklistItem;
use App\SeoChecklist\SeoChecklistProject;
use App\SeoChecklist\SeoChecklistTeamMember;
use App\Services\SiteAudit\SiteAuditFindingCopyResolver;
use App\Services\SiteAudit\SiteAuditFindingPresenter;
use App\SiteAuditCrawl;
use App\SiteAuditFinding;
use App\SiteAuditProject;
use App\Support\DomainInformationDisplay;
use App\Support\HomeUserSites;
use App\User;
use Carbon\Carbon;
use Throwable;

class SeoReportTitloModulesCollector
{
    /**
     * @return array{ok:bool,status:string,message?:string,progress:string,data?:array}
     */
    public function collectAudit(int $userId, string $domain): array
    {
        $domain = HomeUserSites::normalizeDomain($domain);
        if ($domain === '') {
            return $this->fail('empty', __('Project not found'));
        }

        try {
            $project = SiteAuditProject::query()
                ->where('user_id', $userId)
                ->where('domain', $domain)
                ->orderByDesc('id')
                ->first();
        } catch (Throwable $e) {
            return $this->fail('error', __('Could not load Titlo module data'));
        }

        if (!$project) {
            return $this->fail('not_connected', __('Site Audit is not connected'));
        }

        /** @var SiteAuditCrawl|null $crawl */
        $crawl = $project->crawls()
            ->where('status', 'done')
            ->orderByDesc('finished_at')
            ->orderByDesc('id')
            ->first();

        if (!$crawl) {
            return $this->fail('empty', __('No Site Audit crawl yet'));
        }

        $buckets = is_array($crawl->buckets_json) ? $crawl->buckets_json : [];
        $critical = (int) ($buckets['critical'] ?? 0);
        $other = (int) ($buckets['other'] ?? 0);
        $important = (int) ($buckets['important'] ?? 0);
        $warning = (int) ($buckets['warning'] ?? 0);
        $info = (int) ($buckets['info'] ?? 0);
        $pages = (int) ($crawl->pages_fetched ?: $crawl->pages_total ?: 0);
        $topIssues = $this->auditTopIssues(
            (int) $crawl->id,
            is_array($crawl->counts_json) ? $crawl->counts_json : [],
            (int) $project->user_id
        );

        $summary = \App\SeoReports\SeoReportClientCopy::auditLead([
            'pages_fetched' => $pages,
            'buckets' => [
                'critical' => $critical,
                'warning' => $warning,
            ],
            'top_issues' => $topIssues,
        ]);

        return [
            'ok' => true,
            'status' => 'ok',
            'progress' => 'ok',
            'data' => [
                'project_id' => (int) $project->id,
                'crawl_id' => (int) $crawl->id,
                'finished_at' => optional($crawl->finished_at)->toIso8601String(),
                'pages_fetched' => $pages,
                'buckets' => [
                    'critical' => $critical,
                    'other' => $other,
                    'important' => $important,
                    'warning' => $warning,
                    'info' => $info,
                ],
                'bucket_labels' => [
                    'critical' => SiteAuditFindingPresenter::severityLabel('critical'),
                    'other' => SiteAuditFindingPresenter::severityLabel('other'),
                    'important' => SiteAuditFindingPresenter::severityLabel('important'),
                    'warning' => SiteAuditFindingPresenter::severityLabel('warning'),
                    'info' => SiteAuditFindingPresenter::severityLabel('info'),
                ],
                'top_issues' => $topIssues,
                'summary' => $summary,
                'hint' => __('SEO report audit hint'),
                'open_url' => route('pages.site-audit.crawl.show', ['id' => $crawl->id]),
                'public_url' => $crawl->publicShareUrl(),
            ],
        ];
    }

    private function resolveChecklistProject(int $userId, string $domain): ?SeoChecklistProject
    {
        $domain = HomeUserSites::normalizeDomain($domain);
        if ($domain === '') {
            return null;
        }

        $project = SeoChecklistProject::query()
            ->where('domain', $domain)
            ->where(function ($q) use ($userId) {
                $q->where('user_id', $userId)
                    ->orWhere('pm_user_id', $userId)
                    ->orWhere('owner_user_id', $userId);
            })
            ->orderByRaw("CASE WHEN status = 'active' THEN 0 ELSE 1 END")
            ->orderByDesc('progress_done')
            ->orderByDesc('id')
            ->first();

        if ($project) {
            return $project;
        }

        return SeoChecklistProject::query()
            ->where('domain', $domain)
            ->orderByRaw("CASE WHEN status = 'active' THEN 0 ELSE 1 END")
            ->orderByDesc('progress_done')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Все активные чеклисты домена, доступные владельцу отчёта.
     * На одном домене часто две доски: SEO и контекст — в отчёт нужны обе.
     *
     * @return \Illuminate\Support\Collection<int, SeoChecklistProject>
     */
    private function resolveChecklistProjects(int $userId, string $domain)
    {
        $domain = HomeUserSites::normalizeDomain($domain);
        if ($domain === '') {
            return collect();
        }

        $teamIds = [];
        if (\App\SeoChecklist\SeoChecklistTeam::tableReady()) {
            $teamIds = SeoChecklistTeamMember::query()
                ->where('user_id', $userId)
                ->pluck('team_id')
                ->map(static function ($id) {
                    return (int) $id;
                })
                ->unique()
                ->values()
                ->all();
        }

        $projects = SeoChecklistProject::query()
            ->where('domain', $domain)
            ->where('status', 'active')
            ->where(function ($q) use ($userId, $teamIds) {
                $q->where('user_id', $userId)
                    ->orWhere('owner_user_id', $userId)
                    ->orWhere('pm_user_id', $userId);
                if ($teamIds !== []) {
                    $q->orWhereIn('team_id', $teamIds);
                }
            })
            ->orderBy('id')
            ->get();

        if ($projects->isNotEmpty()) {
            return $projects;
        }

        $fallback = $this->resolveChecklistProject($userId, $domain);

        return $fallback ? collect([$fallback]) : collect();
    }

    /**
     * @param  \Illuminate\Support\Collection<int, SeoChecklistProject>  $projects
     * @return array{closed:list<array>,plan:list<array>}
     */
    private function workListsForChecklistProjects($projects, ?Carbon $from, ?Carbon $to): array
    {
        $closed = [];
        $plan = [];
        foreach ($projects as $project) {
            $work = $this->workListsForChecklistProject($project, $from, $to);
            foreach ($work['closed'] as $row) {
                $closed[] = $row;
            }
            foreach ($work['plan'] as $row) {
                $plan[] = $row;
            }
        }

        usort($closed, static function (array $a, array $b) {
            return strcmp((string) ($b['done_at'] ?? ''), (string) ($a['done_at'] ?? ''));
        });

        $audit = [];
        $other = [];
        foreach ($plan as $row) {
            $code = (string) ($row['code'] ?? '');
            if ($code !== '' && strpos($code, SeoReportAuditPages::CODE_PREFIX) === 0) {
                $audit[] = $row;
            } else {
                $other[] = $row;
            }
        }

        $stripCode = static function (array $row) {
            unset($row['code']);

            return $row;
        };

        return [
            'closed' => array_map($stripCode, array_slice($closed, 0, 500)),
            'plan' => array_map($stripCode, array_slice(array_merge($audit, $other), 0, 500)),
        ];
    }

    /**
     * @param  \Illuminate\Support\Collection<int, SeoChecklistProject>  $projects
     * @return array{project_id:int,project_ids:list<int>,open_url:string,open_urls:list<string>}
     */
    private function checklistProjectMeta($projects): array
    {
        $ids = [];
        $urls = [];
        foreach ($projects as $project) {
            $ids[] = (int) $project->id;
            $urls[] = route('pages.seo-checklist.show', ['id' => $project->id]);
        }

        return [
            'project_id' => $ids[0] ?? 0,
            'project_ids' => $ids,
            'open_url' => $urls[0] ?? '',
            'open_urls' => $urls,
        ];
    }

    /**
     * @return array{ok:bool,status:string,message?:string,progress:string,data?:array}
     */
    public function collectChecklist(int $userId, string $domain, ?Carbon $from, ?Carbon $to): array
    {
        $domain = HomeUserSites::normalizeDomain($domain);
        try {
            $projects = $this->resolveChecklistProjects($userId, $domain);
        } catch (Throwable $e) {
            return $this->fail('error', __('Could not load Titlo module data'));
        }

        if ($projects->isEmpty()) {
            return $this->fail('not_connected', __('SEO Checklist is not connected'));
        }

        $overdue = 0;
        $progressDone = 0;
        $progressTotal = 0;
        foreach ($projects as $project) {
            $overdue += (int) $project->items()
                ->whereIn('status', SeoChecklistItem::ASSIGNEE_DUE_STATUSES)
                ->whereNotNull('due_at')
                ->where('due_at', '<', Carbon::now())
                ->count();
            $progressDone += (int) ($project->progress_done ?? 0);
            $progressTotal += (int) ($project->progress_total ?? 0);
        }

        $work = $this->workListsForChecklistProjects($projects, $from, $to);
        $meta = $this->checklistProjectMeta($projects);

        return [
            'ok' => true,
            'status' => 'ok',
            'progress' => 'ok',
            'data' => $meta + [
                'progress_done' => $progressDone,
                'progress_total' => $progressTotal,
                'closed_in_period' => count($work['closed']),
                'overdue' => $overdue,
                'closed_items' => $work['closed'],
                'plan_items' => $work['plan'],
            ],
        ];
    }

    /**
     * Задачи чеклиста для блоков «Выполненные работы» / «План работ».
     *
     * @return array{ok:bool,status:string,message?:string,data?:array{project_id:int,open_url:string,closed:list<array>,plan:list<array>}}
     */
    public function collectWorkFromChecklist(int $userId, string $domain, ?Carbon $from, ?Carbon $to): array
    {
        $domain = HomeUserSites::normalizeDomain($domain);
        try {
            $projects = $this->resolveChecklistProjects($userId, $domain);
        } catch (Throwable $e) {
            return $this->fail('error', __('Could not load Titlo module data'));
        }

        if ($projects->isEmpty()) {
            return $this->fail('not_connected', __('SEO Checklist is not connected'));
        }

        $work = $this->workListsForChecklistProjects($projects, $from, $to);

        return [
            'ok' => true,
            'status' => 'ok',
            'progress' => 'ok',
            'data' => $this->checklistProjectMeta($projects) + [
                'closed' => $work['closed'],
                'plan' => $work['plan'],
            ],
        ];
    }

    /**
     * @return array{closed:list<array{id:int,title:string,client_help:?string,status:string,done_at:?string}>,plan:list<array{id:int,title:string,client_help:?string,status:string,due_at:?string,overdue:bool}>}
     */
    private function workListsForChecklistProject(SeoChecklistProject $project, ?Carbon $from, ?Carbon $to): array
    {
        $closedQuery = $project->items()
            ->where('include_in_report', true)
            ->whereIn('status', SeoChecklistItem::CLOSED_STATUSES);
        if ($from) {
            $start = $from->copy()->startOfDay();
            $closedQuery->where(function ($q) use ($start) {
                $q->where('done_at', '>=', $start)
                    ->orWhere(function ($q2) use ($start) {
                        $q2->whereNull('done_at')->where('updated_at', '>=', $start);
                    });
            });
        }
        if ($to) {
            $end = $to->copy()->endOfDay();
            $closedQuery->where(function ($q) use ($end) {
                $q->where('done_at', '<=', $end)
                    ->orWhere(function ($q2) use ($end) {
                        $q2->whereNull('done_at')->where('updated_at', '<=', $end);
                    });
            });
        }
        $closed = $closedQuery
            ->orderByRaw('COALESCE(done_at, updated_at) DESC')
            ->limit(500)
            ->get(['id', 'title', 'client_help', 'status', 'done_at', 'updated_at', 'parent_id', 'code', 'links_json'])
            ->map(static function (SeoChecklistItem $item) {
                $dt = $item->done_at ?: $item->updated_at;
                $help = trim((string) ($item->client_help ?? ''));

                return [
                    'id' => (int) $item->id,
                    'title' => (string) $item->title,
                    'client_help' => $help !== '' ? $help : null,
                    'status' => (string) $item->status,
                    'done_at' => $dt ? $dt->format('Y-m-d') : null,
                    'audit' => SeoReportAuditPages::refFromItem((string) $item->code, $item->links_json),
                    'code' => (string) $item->code,
                ];
            })
            ->values()
            ->all();

        // В план клиенту — все открытые с «в отчёт», без отсечения по сроку:
        // горизонт period+21 раньше выкидывал десятки отмеченных задач.
        $planRows = $project->items()
            ->where('include_in_report', true)
            ->whereIn('status', SeoChecklistItem::OPEN_STATUSES)
            ->orderByRaw('CASE WHEN due_at IS NULL THEN 1 ELSE 0 END')
            ->orderBy('due_at')
            ->orderBy('id')
            ->get(['id', 'title', 'client_help', 'status', 'due_at', 'parent_id', 'code', 'links_json']);

        // Задачи аудита первыми: иначе шаблонные пункты с ранним сроком их затирали.
        $auditRows = [];
        $otherRows = [];
        foreach ($planRows as $item) {
            if (strpos((string) $item->code, SeoReportAuditPages::CODE_PREFIX) === 0) {
                $auditRows[] = $item;
            } else {
                $otherRows[] = $item;
            }
        }
        $planRows = array_merge($auditRows, $otherRows);
        if (count($planRows) > 500) {
            $planRows = array_slice($planRows, 0, 500);
        }

        $plan = [];
        foreach ($planRows as $item) {
            $due = $item->due_at;
            $help = trim((string) ($item->client_help ?? ''));
            $plan[] = [
                'id' => (int) $item->id,
                'title' => (string) $item->title,
                'client_help' => $help !== '' ? $help : null,
                'status' => (string) $item->status,
                'due_at' => $due ? $due->format('Y-m-d') : null,
                'overdue' => $item->isOverdue(),
                'audit' => SeoReportAuditPages::refFromItem((string) $item->code, $item->links_json),
                'code' => (string) $item->code,
            ];
        }

        return ['closed' => $closed, 'plan' => $plan];
    }

    /**
     * @return array{ok:bool,status:string,message?:string,progress:string,data?:array}
     */
    public function collectRelevance(int $userId, string $domain): array
    {
        $domain = HomeUserSites::normalizeDomain($domain);
        try {
            $project = ProjectRelevanceHistory::query()
                ->where('user_id', $userId)
                ->where('name', $domain)
                ->orderByDesc('id')
                ->first();
        } catch (Throwable $e) {
            return $this->fail('error', __('Could not load Titlo module data'));
        }

        if (!$project) {
            return $this->fail('not_connected', __('Relevance analysis is not connected'));
        }

        $checks = (int) ($project->count_checks ?? 0);
        $sites = (int) ($project->count_sites ?? 0);
        // total_points уже средний балл по уникальным проверкам (шкала ~0–100), не сумма.
        $avgPoints = $project->total_points !== null ? round((float) $project->total_points, 1) : null;
        $avgPosition = $project->avg_position !== null ? round((float) $project->avg_position, 1) : null;

        if ($checks < 1) {
            return $this->fail('empty', __('No relevance analyses yet'));
        }

        $scoreTone = 'neutral';
        if ($avgPoints !== null) {
            $scoreTone = $avgPoints >= 70 ? 'good' : ($avgPoints >= 40 ? 'warn' : 'bad');
        }
        $posTone = 'neutral';
        if ($avgPosition !== null) {
            $posTone = $avgPosition <= 10 ? 'good' : ($avgPosition <= 30 ? 'warn' : 'bad');
        }

        $summaryParts = [];
        if ($avgPoints !== null) {
            $summaryParts[] = __('SEO report relevance summary score', ['score' => $avgPoints]);
        }
        if ($avgPosition !== null) {
            $summaryParts[] = __('SEO report relevance summary position', ['pos' => $avgPosition]);
        }

        return [
            'ok' => true,
            'status' => 'ok',
            'progress' => 'ok',
            'data' => [
                'project_id' => (int) $project->id,
                'count_checks' => $checks,
                'count_sites' => $sites,
                'avg_points' => $avgPoints,
                'avg_position' => $avgPosition,
                'score_tone' => $scoreTone,
                'position_tone' => $posTone,
                'last_check' => $project->last_check ? (string) $project->last_check : null,
                'summary' => $summaryParts !== [] ? implode(' ', $summaryParts) : null,
                'hint' => __('SEO report relevance hint'),
                'open_url' => route('relevance.history'),
            ],
        ];
    }

    /**
     * @return array{ok:bool,status:string,message?:string,progress:string,data?:array}
     */
    public function collectUptime(int $userId, string $domain): array
    {
        $domain = HomeUserSites::normalizeDomain($domain);
        try {
            $monitors = DomainMonitoring::query()
                ->where('user_id', $userId)
                ->orderByDesc('id')
                ->limit(200)
                ->get();
        } catch (Throwable $e) {
            return $this->fail('error', __('Could not load Titlo module data'));
        }

        $monitor = null;
        foreach ($monitors as $row) {
            if (HomeUserSites::normalizeDomain((string) $row->link) === $domain) {
                $monitor = $row;
                break;
            }
        }
        if (!$monitor) {
            return $this->fail('not_connected', __('Uptime monitoring is not connected'));
        }

        $domainInfo = null;
        try {
            $domainInfo = DomainInformation::query()
                ->where('user_id', $userId)
                ->where('domain', $domain)
                ->first();
        } catch (Throwable $e) {
            $domainInfo = null;
        }

        $daysLeft = null;
        $paidUntil = null;
        $registrationSummary = null;
        if ($domainInfo) {
            try {
                $daysLeft = DomainInformationDisplay::daysUntilExpiry($domainInfo);
                $paidUntil = DomainInformationDisplay::expiryDate($domainInfo);
                $registrationSummary = DomainInformationDisplay::registrationBlock($domainInfo);
                if ($registrationSummary === '—' || trim((string) $registrationSummary) === '') {
                    $registrationSummary = null;
                }
            } catch (Throwable $e) {
                $daysLeft = null;
                $paidUntil = null;
                $registrationSummary = null;
            }
        }

        return [
            'ok' => true,
            'status' => 'ok',
            'progress' => 'ok',
            'data' => [
                'project_id' => (int) $monitor->id,
                'uptime_percent' => $monitor->uptime_percent !== null ? (float) $monitor->uptime_percent : null,
                'broken' => !empty($monitor->broken),
                'last_check' => $monitor->last_check ? (string) $monitor->last_check : null,
                'domain_days_left' => $daysLeft,
                'domain_paid_until' => $paidUntil,
                'domain_registration' => $registrationSummary,
                'open_url' => route('site.monitoring'),
            ],
        ];
    }

    /**
     * @param array<string, mixed> $counts
     * @return list<array{code:string,title:string,severity:string,severity_label:string,count:int,what:?string}>
     */
    private function auditTopIssues(int $crawlId, array $counts, int $ownerUserId = 0): array
    {
        $resolver = app(SiteAuditFindingCopyResolver::class);
        $catalog = $resolver->mergeCatalog(config('site_audit.findings', []), $ownerUserId);
        $rows = [];
        if ($counts !== []) {
            foreach ($counts as $code => $count) {
                if (!is_string($code) || $code === '' || in_array($code, ['pages_with_canonical', 'click_depth_max'], true)) {
                    continue;
                }
                $n = (int) $count;
                if ($n < 1) {
                    continue;
                }
                $meta = $catalog[$code] ?? [];
                if (!is_array($meta) || $meta === []) {
                    continue;
                }
                $severity = (string) ($meta['severity'] ?? 'info');
                $clientHelp = $resolver->resolveClientHelp($ownerUserId, $code, $meta);
                $rows[] = [
                    'code' => $code,
                    'title' => (string) ($meta['title'] ?? $code),
                    'severity' => $severity,
                    'severity_label' => SiteAuditFindingPresenter::severityLabel($severity),
                    'count' => $n,
                    'what' => $clientHelp,
                ];
            }
        } else {
            try {
                $grouped = SiteAuditFinding::query()
                    ->where('crawl_id', $crawlId)
                    ->selectRaw('code, severity, COUNT(*) as c')
                    ->groupBy('code', 'severity')
                    ->orderByDesc('c')
                    ->limit(40)
                    ->get();
            } catch (Throwable $e) {
                $grouped = collect();
            }
            foreach ($grouped as $row) {
                $code = (string) $row->code;
                $meta = $catalog[$code] ?? config('site_audit.findings.' . $code, []);
                $severity = (string) ($row->severity ?: ($meta['severity'] ?? 'info'));
                $clientHelp = $resolver->resolveClientHelp($ownerUserId, $code, is_array($meta) ? $meta : []);
                $rows[] = [
                    'code' => $code,
                    'title' => (string) ($meta['title'] ?? $code),
                    'severity' => $severity,
                    'severity_label' => SiteAuditFindingPresenter::severityLabel($severity),
                    'count' => (int) $row->c,
                    'what' => $clientHelp,
                ];
            }
        }

        $rank = ['critical' => 0, 'other' => 1, 'important' => 2, 'warning' => 3, 'info' => 4];
        usort($rows, static function (array $a, array $b) use ($rank) {
            $ra = $rank[$a['severity']] ?? 9;
            $rb = $rank[$b['severity']] ?? 9;
            if ($ra !== $rb) {
                return $ra <=> $rb;
            }

            return $b['count'] <=> $a['count'];
        });

        return array_slice($rows, 0, 10);
    }

    /**
     * @return array{ok:bool,status:string,message:string,progress:string}
     */
    private function fail(string $status, string $message): array
    {
        return [
            'ok' => false,
            'status' => $status,
            'message' => $message,
            'progress' => $status === 'error' ? 'error' : 'skip',
        ];
    }
}
