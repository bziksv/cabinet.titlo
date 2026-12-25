<?php

namespace App\Services\SeoReports;

use App\DomainInformation;
use App\DomainMonitoring;
use App\ProjectRelevanceHistory;
use App\SeoChecklist\SeoChecklistActivityLog;
use App\SeoChecklist\SeoChecklistItem;
use App\SeoChecklist\SeoChecklistItemNote;
use App\SeoChecklist\SeoChecklistProject;
use App\SeoChecklist\SeoChecklistTeamMember;
use App\SeoReports\SeoReportWorkLog;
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
     * @return array{ok:bool,status:string,message?:string,progress:string,data?:array}
     */
    public function collectChecklist(int $userId, string $domain, ?Carbon $from, ?Carbon $to): array
    {
        $domain = HomeUserSites::normalizeDomain($domain);
        try {
            $project = $this->resolveChecklistProject($userId, $domain);
        } catch (Throwable $e) {
            return $this->fail('error', __('Could not load Titlo module data'));
        }

        if (!$project) {
            return $this->fail('not_connected', __('SEO Checklist is not connected'));
        }

        $overdue = (int) $project->items()
            ->whereIn('status', SeoChecklistItem::ASSIGNEE_DUE_STATUSES)
            ->whereNotNull('due_at')
            ->where('due_at', '<', Carbon::now())
            ->count();

        $work = $this->workListsForChecklistProject($project, $from, $to);
        $closedInPeriod = count($work['closed']);

        return [
            'ok' => true,
            'status' => 'ok',
            'progress' => 'ok',
            'data' => [
                'project_id' => (int) $project->id,
                'progress_done' => (int) ($project->progress_done ?? 0),
                'progress_total' => (int) ($project->progress_total ?? 0),
                'closed_in_period' => $closedInPeriod,
                'overdue' => $overdue,
                'closed_items' => $work['closed'],
                'plan_items' => $work['plan'],
                'open_url' => route('pages.seo-checklist.show', ['id' => $project->id]),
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
            $project = $this->resolveChecklistProject($userId, $domain);
        } catch (Throwable $e) {
            return $this->fail('error', __('Could not load Titlo module data'));
        }

        if (!$project) {
            return $this->fail('not_connected', __('SEO Checklist is not connected'));
        }

        $work = $this->workListsForChecklistProject($project, $from, $to);

        return [
            'ok' => true,
            'status' => 'ok',
            'progress' => 'ok',
            'data' => [
                'project_id' => (int) $project->id,
                'open_url' => route('pages.seo-checklist.show', ['id' => $project->id]),
                'closed' => $work['closed'],
                'plan' => $work['plan'],
            ],
        ];
    }

    /**
     * Журнал работ для договора «часы» (см. SeoReportWorkLog).
     *
     * @return array{ok:bool,status:string,message?:string,progress:string,data?:array}
     */
    public function collectWorkLog(int $userId, string $domain, Carbon $from, Carbon $to): array
    {
        try {
            $project = $this->resolveChecklistProject($userId, $domain);
        } catch (Throwable $e) {
            return $this->fail('error', __('Could not load Titlo module data'));
        }
        if (!$project) {
            return $this->fail('not_connected', __('SEO Checklist is not connected'));
        }

        $start = $from->copy()->startOfDay();
        $end = $to->copy()->endOfDay();
        try {
            $logs = SeoChecklistActivityLog::query()
                ->where('project_id', (int) $project->id)
                ->where('type', 'status_change')
                ->whereNotNull('item_id')
                ->whereBetween('created_at', [$start, $end])
                ->orderBy('created_at')
                ->get(['item_id', 'user_id', 'meta_json', 'created_at']);

            $statusLogs = [];
            foreach ($logs as $log) {
                $meta = is_array($log->meta_json) ? $log->meta_json : [];
                $statusLogs[] = [
                    'item_id' => (int) $log->item_id,
                    'to' => (string) ($meta['to'] ?? ''),
                    'at' => $log->created_at->format('Y-m-d H:i:s'),
                    'user_id' => (int) $log->user_id,
                ];
            }

            $itemIds = array_values(array_unique(array_column($statusLogs, 'item_id')));
            $items = [];
            $notesByItem = [];
            $userIds = array_column($statusLogs, 'user_id');
            if ($itemIds !== []) {
                SeoChecklistItem::query()
                    ->where('project_id', (int) $project->id)
                    ->whereIn('id', $itemIds)
                    ->get(['id', 'title', 'assignee_user_id', 'include_in_report'])
                    ->each(static function (SeoChecklistItem $item) use (&$items, &$userIds) {
                        $items[(int) $item->id] = [
                            'title' => (string) $item->title,
                            'assignee_user_id' => $item->assignee_user_id ? (int) $item->assignee_user_id : null,
                            'include_in_report' => (bool) $item->include_in_report,
                        ];
                        if ($item->assignee_user_id) {
                            $userIds[] = (int) $item->assignee_user_id;
                        }
                    });

                SeoChecklistItemNote::query()
                    ->whereIn('item_id', array_keys($items) ?: [0])
                    ->where('created_at', '<=', $end)
                    ->orderBy('created_at')
                    ->get(['item_id', 'user_id', 'body', 'created_at'])
                    ->each(static function (SeoChecklistItemNote $note) use (&$notesByItem) {
                        $notesByItem[(int) $note->item_id][] = [
                            'user_id' => (int) $note->user_id,
                            'body' => (string) $note->body,
                            'at' => optional($note->created_at)->format('Y-m-d H:i:s') ?? '',
                        ];
                    });
            }

            $staff = array_filter([
                (int) $project->user_id,
                (int) $project->owner_user_id,
                (int) $project->pm_user_id,
            ]);
            if ((int) $project->team_id > 0) {
                $staff = array_merge($staff, SeoChecklistTeamMember::query()
                    ->where('team_id', (int) $project->team_id)
                    ->pluck('user_id')
                    ->map(static function ($id) {
                        return (int) $id;
                    })
                    ->all());
            }

            $userNames = [];
            $userIds = array_values(array_unique(array_filter($userIds)));
            if ($userIds !== []) {
                User::query()
                    ->whereIn('id', $userIds)
                    ->get(['id', 'name', 'last_name', 'email'])
                    ->each(static function (User $user) use (&$userNames) {
                        $name = trim(($user->name ?? '') . ' ' . ($user->last_name ?? ''));
                        $userNames[(int) $user->id] = $name !== '' ? $name : (string) $user->email;
                    });
            }
        } catch (Throwable $e) {
            return $this->fail('error', __('Could not load Titlo module data'));
        }

        $rows = SeoReportWorkLog::build(
            $statusLogs,
            $items,
            $notesByItem,
            array_values(array_unique($staff)),
            $userNames,
            $start->format('Y-m-d')
        );

        if ($rows === []) {
            return $this->fail('empty', __('SEO report work log empty'));
        }

        return [
            'ok' => true,
            'status' => 'ok',
            'progress' => 'ok',
            'data' => [
                'project_id' => (int) $project->id,
                'open_url' => route('pages.seo-checklist.show', ['id' => $project->id]),
                'rows' => $rows,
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
            ->limit(60)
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
