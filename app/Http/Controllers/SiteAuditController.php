<?php

namespace App\Http\Controllers;

use App\Services\SiteAudit\SiteAuditActionPlanBuilder;
use App\Services\SiteAudit\SiteAuditBatchUrlLookup;
use App\Services\SiteAudit\SiteAuditClickDepth;
use App\Services\SiteAudit\SiteAuditCrawlStarter;
use App\Services\SiteAudit\SiteAuditCrawlStorage;
use App\Services\SiteAudit\SiteAuditDuplicateGrouper;
use App\Services\SiteAudit\SiteAuditFindingCopyResolver;
use App\Services\SiteAudit\SiteAuditFindingNoteService;
use App\Services\SiteAudit\SiteAuditIgnoreService;
use App\Services\SiteAudit\SiteAuditInventory;
use App\Services\SiteAudit\SiteAuditPruner;
use App\Services\SiteAudit\SiteAuditReportColumns;
use App\Services\SiteAudit\SiteAuditReportFilter;
use App\Services\SiteAudit\SiteAuditRelevanceBridge;
use App\Services\SiteAudit\SiteAuditExternalPlagiarismRunner;
use App\Services\SiteAudit\SiteAuditGlobalCap;
use App\Services\SiteAudit\SiteAuditLinkReferrers;
use App\Services\SiteAudit\SiteAuditPageRecheck;
use App\Services\SiteAudit\SiteAuditProbeRunner;
use App\Services\SiteAudit\SiteAuditProbeStatus;
use App\Services\SiteAudit\SiteAuditSerpIndexProbe;
use App\Services\SiteAudit\SiteAuditSerpSnippetsProbe;
use App\Services\SiteAudit\SiteAuditUserAgentSession;
use App\Services\SeoChecklist\SeoChecklistService;
use App\SiteAuditCrawl;
use App\SiteAuditFinding;
use App\SiteAuditFindingNote;
use App\SiteAuditIgnore;
use App\SiteAuditPage;
use App\SiteAuditProject;
use App\SiteAuditSchedule;
use App\Support\DemoCabinet;
use App\Support\SiteAuditLimits;
use App\Support\TextUniquenessLimits;
use App\User;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SiteAuditController extends Controller
{
    private const BUCKET_LABELS = [
        'critical' => 'Грубые',
        'other' => 'Прочие',
        'important' => 'Важные замечания',
        'warning' => 'Предупреждения',
        'info' => 'Инфо',
    ];

    public function index(Request $request)
    {
        $user = Auth::user();
        $projects = collect();
        $crawls = collect();
        $isHistoryPartial = (string) $request->input('partial') === 'history';
        $projectsDomain = trim((string) $request->input('pdomain', ''));

        $checklistTeams = collect();
        $teamCandidates = collect();
        $teamRoleLabels = \App\SeoChecklist\SeoChecklistTeam::roleLabels();
        $teamAccessReady = SiteAuditProject::teamColumnReady()
            && class_exists(SeoChecklistService::class)
            && \App\SeoChecklist\SeoChecklistTeam::tableReady();

        if ($user) {
            $isDemo = DemoCabinet::isCurrentUser();
            // Демо: только свои проекты/краулы (фикстура), без команд.
            $teamIds = $isDemo ? [] : SiteAuditProject::teamIdsForMember((int) $user->id);

            $historyDomain = trim((string) $request->input('domain', ''));

            // Доступные проекты — один pluck вместо whereHas на каждый page/count.
            $accessibleProjectsQuery = SiteAuditProject::query()
                ->where(function ($q) use ($user, $teamIds, $isDemo) {
                    $q->where('user_id', $user->id);
                    if (! $isDemo && $teamIds !== [] && SiteAuditProject::teamColumnReady()) {
                        $q->orWhereIn('team_id', $teamIds);
                    }
                });
            if ($historyDomain !== '') {
                $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $historyDomain) . '%';
                $accessibleProjectsQuery->where('domain', 'like', $like);
            }
            $accessibleProjectIds = $accessibleProjectsQuery->pluck('id')->all();

            $crawlsQuery = SiteAuditCrawl::query()
                ->whereIn('project_id', $accessibleProjectIds !== [] ? $accessibleProjectIds : [0])
                ->with(['project' => function ($q) use ($isDemo) {
                    if (! $isDemo && SiteAuditProject::teamColumnReady()) {
                        $q->with('team:id,title');
                    }
                }])
                ->orderByDesc('id')
                ->select([
                    'id', 'project_id', 'user_id', 'status',
                    'pages_total', 'pages_fetched', 'pages_limit', 'buckets_json', 'counts_json',
                    'started_at', 'finished_at', 'created_at', 'error',
                ])
                ->selectRaw("JSON_EXTRACT(COALESCE(progress_json, '{}'), '$.settings') as settings_json_raw")
                ->selectRaw("JSON_EXTRACT(COALESCE(progress_json, '{}'), '$.engine_resume') as engine_resume_raw")
                ->selectRaw("JSON_EXTRACT(COALESCE(progress_json, '{}'), '$.sitemap.seed_count') as sitemap_seed_count_raw")
                ->selectRaw("JSON_EXTRACT(COALESCE(progress_json, '{}'), '$.sitemap.url_count') as sitemap_url_count_raw");

            $crawls = $crawlsQuery
                ->paginate(20)
                ->appends($request->only('domain'))
                ->fragment('sa-history');

            $crawlSizes = SiteAuditCrawlStorage::payloadBytesByCrawlIds($crawls->pluck('id')->all());
            $crawlHiddenBuckets = (new SiteAuditIgnoreService())
                ->hiddenBucketsByCrawlIds($crawls->pluck('id')->all(), false);

            if (! $isHistoryPartial) {
                $projectsQuery = SiteAuditProject::query()
                    ->where(function ($q) use ($user, $teamIds, $isDemo) {
                        $q->where('user_id', $user->id);
                        if (! $isDemo && $teamIds !== [] && SiteAuditProject::teamColumnReady()) {
                            $q->orWhereIn('team_id', $teamIds);
                        }
                    })
                    ->withCount('crawls')
                    ->with(['crawls' => function ($q) {
                        $q->orderByDesc('id')->limit(1)
                            ->select([
                                'id', 'project_id', 'user_id', 'status',
                                'pages_total', 'pages_fetched', 'finished_at', 'created_at',
                            ]);
                    }]);
                if ($projectsDomain !== '') {
                    $pLike = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $projectsDomain) . '%';
                    $projectsQuery->where('domain', 'like', $pLike);
                }
                if (! $isDemo && SiteAuditProject::teamColumnReady()) {
                    $projectsQuery->with(['team:id,title', 'user']);
                }
                $projects = $projectsQuery
                    ->orderByDesc('id')
                    ->paginate(25, ['*'], 'projects_page')
                    ->appends(array_filter([
                        'pdomain' => $projectsDomain !== '' ? $projectsDomain : null,
                        'domain' => $historyDomain !== '' ? $historyDomain : null,
                        'page' => $request->input('page') ? (string) $request->input('page') : null,
                        'sa_ui' => $request->input('sa_ui') ? (string) $request->input('sa_ui') : null,
                    ]))
                    ->fragment('sa-projects');

                if ($isDemo) {
                    $schedules = collect();
                } else {
                    $schedules = SiteAuditSchedule::query()
                        ->whereIn('project_id', $projects->pluck('id')->all())
                        ->get()
                        ->keyBy('project_id');

                    if ($teamAccessReady) {
                        $svc = app(SeoChecklistService::class);
                        $checklistTeams = $svc->teamsForUser((int) $user->id);
                        $teamCandidates = $svc->teamCandidates((int) $user->id);
                    }
                }

                if (! DemoCabinet::isCurrentUser()) {
                    SiteAuditLimits::touchDowngradeState($user);
                }
            } else {
                $schedules = collect();
            }
        } else {
            $schedules = collect();
            $crawlSizes = [];
            $crawlHiddenBuckets = [];
            $historyDomain = '';
            $crawls = new \Illuminate\Pagination\LengthAwarePaginator([], 0, 20);
        }

        $canSchedule = $user && ! DemoCabinet::isCurrentUser() && SiteAuditSchedule::allowedForUser($user);

        $checklistLinksByProject = collect();
        $manageableChecklists = collect();
        if (! $isHistoryPartial && \App\SiteAuditChecklistLink::tableReady() && \App\SeoChecklist\SeoChecklistProject::tableReady()) {
            $projectIds = $projects->pluck('id')->all();
            if ($projectIds !== []) {
                $checklistLinksByProject = \App\SiteAuditChecklistLink::query()
                    ->whereIn('site_audit_project_id', $projectIds)
                    ->with('checklistProject.template')
                    ->get()
                    ->keyBy('site_audit_project_id');
            }
            $scService = app(\App\Services\SeoChecklist\SeoChecklistService::class);
            $manageableChecklists = $scService->accessibleProjectsQuery((int) $user->id)
                ->where('status', 'active')
                ->with('template:id,title,code')
                ->orderBy('domain')
                ->get(['id', 'user_id', 'team_id', 'domain', 'title', 'template_id', 'status', 'owner_user_id', 'pm_user_id'])
                ->filter(function ($cp) use ($user) {
                    return $this->canLinkChecklistBoard($cp, (int) $user->id);
                })
                ->values();
        }

        $viewData = [
            'projects' => $projects,
            'crawls' => $crawls,
            'crawlSizes' => $crawlSizes,
            'crawlHiddenBuckets' => $crawlHiddenBuckets ?? [],
            'historyDomain' => $historyDomain ?? '',
            'schedules' => $schedules,
            'canSchedule' => $canSchedule,
            'scheduleFrequencies' => SiteAuditSchedule::frequencyLabels(),
            'scheduleWeekdays' => SiteAuditSchedule::weekdayLabels(),
            'schedulesLimit' => $isHistoryPartial ? 0 : SiteAuditLimits::schedulesLimit(),
            'schedulesUsed' => $isHistoryPartial ? 0 : SiteAuditLimits::schedulesUsed(),
            'pagesLimit' => $isHistoryPartial ? 0 : SiteAuditLimits::pagesPerCrawlLimit(),
            'concurrencyLimit' => $isHistoryPartial ? 0 : SiteAuditLimits::concurrencyLimit(),
            'projectsLimit' => $isHistoryPartial ? 0 : SiteAuditLimits::projectsLimit(),
            'projectsUsed' => $isHistoryPartial ? 0 : SiteAuditLimits::projectsUsed(),
            'crawlsLimit' => $isHistoryPartial ? 0 : SiteAuditLimits::crawlsPerMonthLimit(),
            'crawlsUsed' => $isHistoryPartial ? 0 : SiteAuditLimits::crawlsUsedThisMonth(),
            'historyPurgeNotice' => $isHistoryPartial ? null : SiteAuditLimits::historyPurgeNotice($user),
            'findingsCatalog' => $this->findingsCatalogForUser((int) ($user->id ?? 0)),
            'bucketLabels' => self::BUCKET_LABELS,
            'checklistTeams' => $checklistTeams,
            'teamAccessReady' => $teamAccessReady,
            'teamCandidates' => $teamCandidates,
            'teamRoleLabels' => $teamRoleLabels,
            'checklistLinksByProject' => $checklistLinksByProject,
            'manageableChecklists' => $manageableChecklists,
            'projectsDomain' => $projectsDomain,
        ];

        // AJAX-поиск/пагинация истории — только блок #sa-history, без полной страницы.
        if ($isHistoryPartial) {
            $saPageUi = (int) config('cabinet-site-audit.page_ui', 2);
            if (! in_array($saPageUi, [1, 2], true)) {
                $saPageUi = 2;
            }
            $saUiOverride = (int) $request->query('sa_ui', 0);
            if (in_array($saUiOverride, [1, 2], true)) {
                $saPageUi = $saUiOverride;
            }

            return view('pages.partials.site-audit-history-v' . $saPageUi, $viewData);
        }

        return view('pages.site-audit', $viewData);
    }

    public function saveChecklistLink(Request $request, int $id): RedirectResponse
    {
        if (DemoCabinet::isCurrentUser()) {
            abort(403);
        }

        $user = Auth::user();
        abort_unless($user, 401);

        if (! \App\SiteAuditChecklistLink::tableReady()) {
            return redirect()->route('pages.site-audit')->with('error', 'Таблица связей с чеклистом не готова (нужна миграция).');
        }

        $project = SiteAuditProject::query()->where('id', $id)->firstOrFail();
        abort_unless($project->canEditSettingsBy((int) $user->id), 403);

        $checklistId = (int) $request->input('checklist_project_id', 0);
        if ($checklistId < 1) {
            \App\SiteAuditChecklistLink::query()
                ->where('site_audit_project_id', $project->id)
                ->delete();

            return redirect()->route('pages.site-audit')->with('status', 'Связь с SEO-чеклистом для ' . $project->domain . ' отключена.');
        }

        $checklist = \App\SeoChecklist\SeoChecklistProject::query()->find($checklistId);
        if (! $checklist || $checklist->status === 'archived' || ! $this->canLinkChecklistBoard($checklist, (int) $user->id)) {
            return redirect()->route('pages.site-audit')->with('error', 'Нет прав на выбранную доску SEO-чеклиста.');
        }

        $rawSev = (array) $request->input('severities', \App\SiteAuditChecklistLink::DEFAULT_SEVERITIES);
        $severities = array_values(array_intersect(\App\SiteAuditChecklistLink::ALLOWED_SEVERITIES, array_map('strval', $rawSev)));
        if ($severities === []) {
            $severities = \App\SiteAuditChecklistLink::DEFAULT_SEVERITIES;
        }

        $stageMode = $request->input('stage_mode') === 'single' ? 'single' : 'smart';
        $role = (string) $request->input('default_role', 'owner');
        if (! in_array($role, ['owner', 'pm', 'shared', 'any'], true)) {
            $role = 'owner';
        }

        \App\SiteAuditChecklistLink::query()->updateOrCreate(
            ['site_audit_project_id' => $project->id],
            [
                'checklist_project_id' => $checklist->id,
                'enabled' => $request->boolean('enabled', true),
                'severities_json' => $severities,
                'stage_mode' => $stageMode,
                'fallback_stage_key' => trim((string) $request->input('fallback_stage_key', 'audits')) ?: 'audits',
                'default_role' => $role,
                'due_days_critical' => max(0, min(60, (int) $request->input('due_days_critical', 3))),
                'due_days_important' => max(0, min(60, (int) $request->input('due_days_important', 7))),
                'due_days_other' => max(0, min(90, (int) $request->input('due_days_other', 14))),
                'created_by' => (int) $user->id,
            ]
        );

        return redirect()->route('pages.site-audit')->with('status', 'Автозадачи в SEO-чеклист для ' . $project->domain . ' сохранены.');
    }

    public function checklistBulkPreview(Request $request): JsonResponse
    {
        if (DemoCabinet::isCurrentUser()) {
            return response()->json(['ok' => false, 'error' => 'Недоступно в демо'], 403);
        }

        $user = Auth::user();
        abort_unless($user, 401);

        $connector = app(\App\Services\SiteAudit\SiteAuditChecklistBulkConnector::class);

        return response()->json($connector->plan($user, (int) $request->input('team_id', 0)));
    }

    public function checklistBulkApply(Request $request): RedirectResponse
    {
        if (DemoCabinet::isCurrentUser()) {
            abort(403);
        }

        $user = Auth::user();
        abort_unless($user, 401);

        $connector = app(\App\Services\SiteAudit\SiteAuditChecklistBulkConnector::class);
        $boardIds = array_values(array_filter(array_map('intval', (array) $request->input('board_ids', []))));

        $result = $connector->apply($user, (int) $request->input('team_id', 0), $boardIds);
        if (! $result['ok']) {
            return redirect()->route('pages.site-audit')->with('error', (string) $result['error']);
        }

        if ($result['linked'] === 0) {
            return redirect()->route('pages.site-audit')->with('error', 'Не выбрано ни одной доски для подключения');
        }

        $msg = 'Подключено сайтов: ' . $result['linked'];
        $msg .= '. Новых авторасписаний: ' . $result['scheduled'];
        $noSchedule = (int) ($result['summary']['no_schedule'] ?? 0);
        if ($noSchedule > 0) {
            $msg .= '. Без расписания (лимит): ' . $noSchedule;
        }

        return redirect()->route('pages.site-audit')->with('status', $msg . '. Автозадачи появятся после первой проверки сайта.');
    }

    public function syncChecklistNow(Request $request, int $id): RedirectResponse
    {
        if (DemoCabinet::isCurrentUser()) {
            abort(403);
        }

        $user = Auth::user();
        abort_unless($user, 401);

        $project = SiteAuditProject::query()->where('id', $id)->firstOrFail();
        abort_unless($project->canEditSettingsBy((int) $user->id), 403);

        $crawl = SiteAuditCrawl::query()
            ->where('project_id', $project->id)
            ->where('status', SiteAuditCrawl::STATUS_DONE)
            ->orderByDesc('id')
            ->first();

        if (! $crawl) {
            return redirect()->route('pages.site-audit')->with('error', 'У проекта ' . $project->domain . ' нет завершённых аудитов.');
        }

        $res = (new \App\Services\SiteAudit\SiteAuditChecklistSyncService())->syncCrawl($crawl, false, true);
        if (! empty($res['skipped'])) {
            return redirect()->route('pages.site-audit')->with('error', 'Синхронизация не выполнена: ' . ($res['reason'] ?? 'нет привязки к чеклисту'));
        }

        $msg = sprintf(
            'Синхронизация %s (аудит #%d): создано %d, обновлено %d, на проверку %d, регрессий %d.',
            $project->domain,
            $crawl->id,
            $res['created'],
            $res['updated'],
            $res['moved_to_review'],
            $res['reopened']
        );

        return redirect()->route('pages.site-audit')->with('status', $msg);
    }

    /** Save only submitted card sections; exceptions always roll back every section. */
    public function saveProjectSettings(Request $request, int $id): JsonResponse
    {
        // This endpoint is JSON-only, including framework validation/auth error responses.
        $request->headers->set('Accept', 'application/json');
        abort_if(DemoCabinet::isCurrentUser(), 403);
        $user = Auth::user();
        abort_unless($user, 401);

        $input = $request->only(['team', 'schedule', 'checklist']);
        if (isset($input['schedule']) && is_array($input['schedule'])) {
            foreach (['pages_limit', 'concurrency'] as $key) {
                if (isset($input['schedule'][$key]) && is_string($input['schedule'][$key])) {
                    $input['schedule'][$key] = preg_replace('/[\s\x{00a0}\x{202f}]+/u', '', $input['schedule'][$key]);
                }
            }
        }
        $rules = [
            'team' => 'sometimes|required|array',
            'team.team_id' => 'present|nullable|integer|min:0',
            'schedule' => 'sometimes|required|array',
            'schedule.enabled' => 'required|boolean',
            'schedule.frequency' => 'sometimes|required|in:' . implode(',', SiteAuditSchedule::FREQUENCIES),
            'schedule.weekday' => 'sometimes|nullable|integer|min:1|max:7',
            'schedule.month_day' => 'sometimes|nullable|integer|min:1|max:31',
            'schedule.hour' => 'sometimes|required|integer|min:0|max:23',
            'schedule.pages_limit' => 'sometimes|nullable|integer|min:1',
            'schedule.concurrency' => 'sometimes|nullable|integer|min:1',
            'schedule.crawl_speed' => 'sometimes|required|string|in:' . implode(',', array_keys(config('site_audit.speed_presets', ['normal' => []]))),
            'checklist' => 'sometimes|required|array',
            'checklist.checklist_project_id' => 'present|nullable|integer|min:0',
            'checklist.enabled' => 'sometimes|boolean',
            'checklist.severities' => 'sometimes|array',
            'checklist.severities.*' => 'string|in:' . implode(',', \App\SiteAuditChecklistLink::ALLOWED_SEVERITIES),
            'checklist.stage_mode' => 'sometimes|in:smart,single',
            'checklist.fallback_stage_key' => 'sometimes|nullable|string|max:100',
            'checklist.default_role' => 'sometimes|in:owner,pm,shared,any',
            'checklist.due_days_critical' => 'sometimes|integer|min:0|max:60',
            'checklist.due_days_important' => 'sometimes|integer|min:0|max:60',
            'checklist.due_days_other' => 'sometimes|integer|min:0|max:90',
        ];
        // Child required/present rules apply only when that card section was submitted.
        foreach (array_keys($rules) as $key) {
            $section = explode('.', $key)[0];
            if (strpos($key, '.') !== false && ! array_key_exists($section, $input)) {
                unset($rules[$key]);
            }
        }
        \Illuminate\Support\Facades\Validator::make($input, $rules)->validate();
        if ($input === []) {
            throw \Illuminate\Validation\ValidationException::withMessages(['settings' => 'Не выбраны настройки для сохранения.']);
        }

        $result = \Illuminate\Support\Facades\DB::transaction(function () use ($id, $user, $input) {
            $project = SiteAuditProject::query()->where('id', $id)->lockForUpdate()->firstOrFail();
            abort_unless($project->canEditSettingsBy((int) $user->id), 403);

            if (array_key_exists('team', $input)) {
                if (! SiteAuditProject::teamColumnReady()) {
                    throw \Illuminate\Validation\ValidationException::withMessages(['team.team_id' => 'Команды пока недоступны (нужна миграция).']);
                }
                $teamId = (int) ($input['team']['team_id'] ?? 0);
                $team = $teamId > 0 ? app(SeoChecklistService::class)->findAccessibleTeam((int) $user->id, $teamId) : null;
                if ($teamId > 0 && ! $team) {
                    throw \Illuminate\Validation\ValidationException::withMessages(['team.team_id' => 'Команда не найдена или недоступна.']);
                }
                $project->team_id = $team ? $team->id : null;
                $project->save();
            }

            if (array_key_exists('schedule', $input)) {
                $this->persistProjectCardSchedule($project, $input['schedule']);
            }
            if (array_key_exists('checklist', $input)) {
                $this->persistProjectCardChecklist($project, $input['checklist'], (int) $user->id);
            }

            $schedule = SiteAuditSchedule::query()->where('project_id', $project->id)
                ->where('user_id', $project->user_id)->first();
            $enabled = $schedule && $schedule->enabled;
            $when = $enabled && $schedule->next_run_at ? $schedule->next_run_at->format('d.m.Y H:i') : null;

            return [
                'ok' => true,
                'project_id' => (int) $project->id,
                'team_id' => $project->team_id ? (int) $project->team_id : null,
                'team_title' => $project->team_id && SiteAuditProject::teamColumnReady() ? optional($project->team)->title : null,
                'schedule_enabled' => (bool) $enabled,
                'next_run_at' => $when,
                'message' => 'Настройки сохранены.' . ($when ? ' Следующий запуск: ' . $when . '.' : ''),
            ];
        });

        return new JsonResponse($result);
    }

    private function persistProjectCardSchedule(SiteAuditProject $project, array $data): void
    {
        // Lock the owner as well: different projects share this account's schedule quota.
        $owner = User::query()->where('id', $project->user_id)->lockForUpdate()->firstOrFail();
        $schedule = SiteAuditSchedule::query()->where('user_id', $owner->id)->where('project_id', $project->id)->first();
        if (! (bool) $data['enabled']) {
            if ($schedule) {
                $schedule->delete();
            }
            return;
        }
        if (! SiteAuditSchedule::allowedForUser($owner)) {
            throw \Illuminate\Validation\ValidationException::withMessages(['schedule.enabled' => 'Авторасписание недоступно на тарифе владельца проекта.']);
        }
        if ((! $schedule || ! $schedule->enabled) && ! SiteAuditLimits::canEnableSchedule($owner, $project->id)) {
            throw \Illuminate\Validation\ValidationException::withMessages(['schedule.enabled' => 'Лимит авторасписаний исчерпан. Отключите другое или увеличьте тариф.']);
        }
        $previous = $schedule;
        $oldSettings = $previous ? (array) $previous->settings_json : [];
        $frequency = $data['frequency'] ?? ($previous ? $previous->frequency : SiteAuditSchedule::FREQ_WEEKLY);
        $weekday = SiteAuditSchedule::normalizeWeekday($data['weekday'] ?? ($previous ? $previous->weekday() : null));
        $monthDay = (int) ($data['month_day'] ?? ($previous ? $previous->monthDay() : Carbon::now()->day));
        $hour = SiteAuditSchedule::normalizeHour($data['hour'] ?? ($previous ? $previous->hour() : 4));
        // Crawl limits/speed are not timing changes; inactive calendar controls do not move a run.
        $timingChanged = ! $previous || ! $previous->enabled || ! $previous->next_run_at
            || $previous->frequency !== $frequency || $previous->hour() !== $hour
            || ($frequency === SiteAuditSchedule::FREQ_MONTHLY ? $previous->monthDay() !== $monthDay : $previous->weekday() !== $weekday);
        $schedule = $schedule ?: new SiteAuditSchedule(['user_id' => $owner->id, 'project_id' => $project->id]);
        $schedule->domain = $project->domain;
        $schedule->enabled = true;
        $schedule->frequency = $frequency;
        $schedule->settings_json = [
            'crawl_speed' => $data['crawl_speed'] ?? ($oldSettings['crawl_speed'] ?? 'normal'),
            'concurrency' => SiteAuditLimits::resolveConcurrency($owner, $data['concurrency'] ?? ($oldSettings['concurrency'] ?? 1)),
            'pages_limit' => SiteAuditLimits::resolvePagesLimit($owner, $data['pages_limit'] ?? ($oldSettings['pages_limit'] ?? null)),
            'weekday' => $weekday, 'month_day' => $monthDay, 'hour' => $hour, 'save_html' => 'off',
        ];
        if ($timingChanged) {
            $schedule->next_run_at = $schedule->computeNextRun(Carbon::now());
        }
        $schedule->save();
    }

    /**
     * Привязка автозадач: управляющий доской ИЛИ owner/pm/auditor её команды
     * (те же роли, что и для настроек Site Audit).
     */
    private function canLinkChecklistBoard(\App\SeoChecklist\SeoChecklistProject $board, int $userId): bool
    {
        if ($userId < 1) {
            return false;
        }
        $svc = app(SeoChecklistService::class);
        if ($svc->canManageProject($board, $userId)) {
            return true;
        }
        if (! (int) $board->team_id || ! \App\SeoChecklist\SeoChecklistTeam::tableReady()) {
            return false;
        }

        $role = \App\SeoChecklist\SeoChecklistTeamMember::query()
            ->where('team_id', (int) $board->team_id)
            ->where('user_id', $userId)
            ->value('role');

        return in_array((string) $role, ['owner', 'pm', 'auditor'], true);
    }

    private function persistProjectCardChecklist(SiteAuditProject $project, array $data, int $userId): void
    {
        if (! \App\SiteAuditChecklistLink::tableReady()) {
            throw \Illuminate\Validation\ValidationException::withMessages(['checklist.checklist_project_id' => 'Таблица связей с чеклистом не готова (нужна миграция).']);
        }
        $checklistId = (int) ($data['checklist_project_id'] ?? 0);
        if ($checklistId < 1) {
            \App\SiteAuditChecklistLink::query()->where('site_audit_project_id', $project->id)->delete();
            return;
        }
        $checklist = \App\SeoChecklist\SeoChecklistProject::query()->find($checklistId);
        if (! $checklist || $checklist->status === 'archived' || ! $this->canLinkChecklistBoard($checklist, $userId)) {
            throw \Illuminate\Validation\ValidationException::withMessages(['checklist.checklist_project_id' => 'Нет прав на выбранную доску SEO-чеклиста.']);
        }
        \App\SiteAuditChecklistLink::query()->updateOrCreate(['site_audit_project_id' => $project->id], [
            'checklist_project_id' => $checklistId,
            'enabled' => (bool) ($data['enabled'] ?? true),
            'severities_json' => ! empty($data['severities']) ? array_values(array_unique($data['severities'])) : \App\SiteAuditChecklistLink::DEFAULT_SEVERITIES,
            'stage_mode' => $data['stage_mode'] ?? 'smart',
            'fallback_stage_key' => trim($data['fallback_stage_key'] ?? '') ?: 'audits',
            'default_role' => $data['default_role'] ?? 'owner',
            'due_days_critical' => $data['due_days_critical'] ?? 3,
            'due_days_important' => $data['due_days_important'] ?? 7,
            'due_days_other' => $data['due_days_other'] ?? 14,
            'created_by' => $userId,
        ]);
    }

    public function assignProjectTeam(Request $request, int $id): \Symfony\Component\HttpFoundation\Response
    {
        if (DemoCabinet::isCurrentUser()) {
            abort(403);
        }

        $user = Auth::user();
        abort_unless($user, 401);

        $project = SiteAuditProject::query()
            ->where('id', $id)
            ->firstOrFail();
        abort_unless($project->canEditSettingsBy((int) $user->id), 403);

        $wantsJson = $request->expectsJson() || $request->ajax();

        if (! SiteAuditProject::teamColumnReady()) {
            $msg = 'Команды пока недоступны (нужна миграция)';
            if ($wantsJson) {
                return response()->json(['ok' => false, 'message' => $msg], 422);
            }

            return redirect()
                ->route('pages.site-audit')
                ->with('error', $msg);
        }

        $teamId = (int) $request->input('team_id', 0);
        $returnTo = (string) $request->input('return_to', '');
        if ($returnTo === 'profile') {
            $back = redirect()->to(route('profile.index') . '#team');
        } elseif ($returnTo === 'history') {
            $back = redirect()->to(route('pages.site-audit') . '#sa-history');
        } else {
            $back = redirect()->route('pages.site-audit');
        }

        if ($teamId < 1) {
            $project->team_id = null;
            $project->save();
            $msg = 'Команда отключена от проекта ' . $project->domain;
            if ($wantsJson) {
                return response()->json(['ok' => true, 'message' => $msg]);
            }

            return $back->with('status', $msg);
        }

        $team = app(SeoChecklistService::class)->findAccessibleTeam((int) $user->id, $teamId);
        if (! $team) {
            $msg = 'Команда не найдена';
            if ($wantsJson) {
                return response()->json(['ok' => false, 'message' => $msg], 422);
            }

            return $back->with('error', $msg);
        }

        $project->team_id = $team->id;
        $project->save();
        $msg = 'Команда «' . $team->title . '» подключена к ' . $project->domain;
        if ($wantsJson) {
            return response()->json(['ok' => true, 'message' => $msg]);
        }

        return $back->with('status', $msg);
    }

    public function showCrawl(int $id): View
    {
        $crawl = $this->ownedCrawl($id, true, true);
        $crawl->load('project');

        $this->ensureLiveCrawlDisplaySnapshot($crawl);

        $counts = $this->countsForCrawlDisplay($crawl);
        $counts = (new SiteAuditIgnoreService())->applyToCounts($counts, $crawl);
        $counts = (new SiteAuditFindingNoteService())->applyFixedToCounts($counts, $crawl);

        $tree = $this->buildReportTree($counts, 'tech', $crawl);
        $treeSeo = $this->buildReportTree($counts, 'seo', $crawl);
        $treeAll = $this->buildReportTree($counts, null, $crawl);
        $bucketsTech = $this->bucketsFromTree($tree);
        $bucketsSeo = $this->bucketsFromTree($treeSeo);
        $bucketsAll = $this->bucketsFromTree($treeAll);

        $history = SiteAuditCrawl::query()
            ->where('project_id', $crawl->project_id)
            ->where('status', SiteAuditCrawl::STATUS_DONE)
            ->orderByDesc('id')
            ->limit(8)
            ->get(['id', 'buckets_json', 'counts_json', 'pages_total', 'finished_at', 'created_at']);

        $historyRows = [];
        foreach ($history as $h) {
            $hCounts = is_array($h->counts_json) ? $h->counts_json : [];
            if ($h->id === $crawl->id && $hCounts === []) {
                $hCounts = $counts;
            }
            $historyRows[] = [
                'crawl' => $h,
                'tech' => $this->bucketsFromTree($this->buildReportTree($hCounts, 'tech', $crawl)),
                'seo' => $this->bucketsFromTree($this->buildReportTree($hCounts, 'seo', $crawl)),
            ];
        }

        // Архив в модалке — без тяжёлых JSON; лимит небольшой (полный список не нужен на каждый просмотр).
        $archiveLimit = 25;
        $archiveCrawls = SiteAuditCrawl::query()
            ->where('project_id', $crawl->project_id)
            ->whereIn('status', [SiteAuditCrawl::STATUS_DONE, SiteAuditCrawl::STATUS_FAILED])
            ->orderByDesc('id')
            ->limit($archiveLimit)
            ->get(['id', 'status', 'buckets_json', 'pages_total', 'pages_fetched', 'finished_at', 'created_at', 'error']);

        $plagiarismRunner = new SiteAuditExternalPlagiarismRunner();

        $project = $crawl->project;
        if ($project && SiteAuditProject::teamColumnReady()) {
            $project->loadMissing('team:id,title');
        }

        return view('pages.site-audit-crawl', [
            'crawl' => $crawl,
            'project' => $project,
            'canManageCrawl' => Auth::user() && (int) $crawl->user_id === (int) Auth::id(),
            'buckets' => $bucketsTech,
            'bucketsAll' => $bucketsAll,
            'bucketsSeo' => $bucketsSeo,
            'bucketLabels' => self::BUCKET_LABELS,
            'crawlScale' => $crawl->scaleStats(),
            'tree' => $tree,
            'treeSeo' => $treeSeo,
            'treeAll' => $treeAll,
            'counts' => $counts,
            'findingsCatalog' => $this->findingsCatalogForCrawl($crawl),
            'history' => $history,
            'historyRows' => $historyRows,
            'archiveCrawls' => $archiveCrawls,
            'projectsLimit' => SiteAuditLimits::projectsLimit(),
            'compareCandidates' => $history->where('id', '!=', $crawl->id)->values(),
            'shareUrl' => $crawl->publicShareUrl(),
            'shareWhiteLabel' => $crawl->whiteLabelMeta(),
            'canWhiteLabel' => Auth::user() && ! DemoCabinet::isCurrentUser()
                && SiteAuditSchedule::allowedForUser(Auth::user()),
            'actionPlan' => is_array($crawl->progress_json['action_plan'] ?? null)
                ? $crawl->progress_json['action_plan']
                : null,
            'canActionPlanAi' => app(\App\Services\Ai\AiChatGateway::class)
                ->hasConfiguredProvider(\App\Services\Ai\AiChatGateway::MODULE_SITE_AUDIT_ACTION_PLAN)
                && (bool) config('site_audit.action_plan_ai_enabled', true),
            // Кандидаты и релевантность — lazy AJAX (LandingResolver + pages тяжелы на remote DB).
            'plagiarismCandidates' => [],
            'plagiarismCandidatesLazy' => $crawl->status === SiteAuditCrawl::STATUS_DONE,
            'plagiarismCandidatesUrl' => route('pages.site-audit.plagiarism.candidates', $crawl->id),
            'plagiarismState' => $plagiarismRunner->state($crawl),
            'plagiarismMaxUrls' => max(1, (int) config('site_audit.plagiarism_external_max_urls', 20)),
            'plagiarismWarnBelow' => (float) config('site_audit.plagiarism_external_warn_below', 70),
            // Лимиты уникальности — через status AJAX (tariff/getAsArray на remote DB дорого).
            'plagiarismRemaining' => null,
            'plagiarismLimit' => null,
            'relevanceRows' => [],
            'relevanceRowsLazy' => $crawl->status === SiteAuditCrawl::STATUS_DONE,
            'relevanceRowsUrl' => route('pages.site-audit.relevance.rows', $crawl->id),
        ]);
    }

    public function plagiarismCandidates(int $id, Request $request): JsonResponse
    {
        $crawl = $this->ownedCrawl($id);
        if ($crawl->status !== SiteAuditCrawl::STATUS_DONE) {
            return response()->json(['ok' => true, 'candidates' => [], 'total' => 0, 'truncated' => false, 'q' => '']);
        }

        $q = trim((string) $request->query('q', ''));
        if (mb_strlen($q) > 200) {
            $q = mb_substr($q, 0, 200);
        }
        $pack = (new SiteAuditExternalPlagiarismRunner())->candidates($crawl, null, $q);

        return response()->json([
            'ok' => true,
            'candidates' => $pack['candidates'],
            'total' => $pack['total'],
            'truncated' => $pack['truncated'],
            'q' => $pack['q'] ?? $q,
        ]);
    }

    public function relevanceRows(int $id): JsonResponse
    {
        $crawl = $this->ownedCrawl($id);
        if ($crawl->status !== SiteAuditCrawl::STATUS_DONE) {
            return response()->json(['ok' => true, 'rows' => []]);
        }

        return response()->json([
            'ok' => true,
            'rows' => (new SiteAuditRelevanceBridge())->rowsForCrawl($crawl),
        ]);
    }

    public function startExternalPlagiarism(Request $request, int $id): JsonResponse
    {
        if (DemoCabinet::isCurrentUser()) {
            return response()->json(['error' => 'demo', 'message' => 'В демо недоступно'], 403);
        }

        $crawl = $this->ownedCrawl($id);
        $this->assertCrawlOwner($crawl);
        if ($crawl->status !== SiteAuditCrawl::STATUS_DONE) {
            return response()->json(['error' => 'status', 'message' => 'Только для готовой проверки'], 422);
        }

        $urls = $request->input('urls', []);
        if (! is_array($urls)) {
            $urls = preg_split('/\R+/', (string) $urls) ?: [];
        }

        try {
            $state = (new SiteAuditExternalPlagiarismRunner())->start($crawl, Auth::user(), $urls);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['error' => 'validation', 'message' => $e->getMessage()], 422);
        } catch (\RuntimeException $e) {
            return response()->json(['error' => 'busy', 'message' => $e->getMessage()], 409);
        }

        return response()->json([
            'ok' => true,
            'state' => $state,
            'remaining' => TextUniquenessLimits::remainingForUser(Auth::user()),
            'limit' => TextUniquenessLimits::limitForUser(Auth::user()),
        ]);
    }

    public function externalPlagiarismStatus(int $id): JsonResponse
    {
        $crawl = $this->ownedCrawl($id);
        $runner = new SiteAuditExternalPlagiarismRunner();

                        return response()->json([
            'ok' => true,
            'state' => $runner->state($crawl),
            'finding_count' => (int) SiteAuditFinding::query()
                ->where('crawl_id', $crawl->id)
                ->where('code', SiteAuditExternalPlagiarismRunner::FINDING_CODE)
                ->count(),
            'remaining' => Auth::user()
                ? TextUniquenessLimits::remainingForUser(Auth::user())
                : null,
            'limit' => Auth::user()
                ? TextUniquenessLimits::limitForUser(Auth::user())
                : null,
            'report_url' => route('pages.site-audit.report.show', [
                'id' => $crawl->id,
                'code' => SiteAuditExternalPlagiarismRunner::FINDING_CODE,
            ]),
        ]);
    }

    public function showReport(Request $request, int $id, string $code)
    {
        // Slim progress на любом отчёте: дерево слева рисует probe-бейджи
        // (антиплагиат/PSI/SERP…), плюс блоки вроде «Проверили» читают progress_json.
        // Без progress — ложное «не было» и пустой список проверенных URL.
        $crawl = $this->ownedCrawl($id, true, true);
        $crawl->load('project');

        $this->ensureLiveCrawlDisplaySnapshot($crawl);

        $meta = config('site_audit.findings.' . $code);
        if (! $meta) {
            abort(404);
        }
        $meta = app(SiteAuditFindingCopyResolver::class)->resolveMeta(
            SiteAuditFindingCopyResolver::ownerUserId($crawl),
            $code,
            $meta
        );

        // Внешний модуль: не редиректим — сначала объясняем, зачем он, и даём кнопку перехода.
        $isExternalModule = ! empty($meta['external']);
        $externalHref = null;
        if ($isExternalModule) {
            $routeName = $meta['route'] ?? null;
            abort_unless(is_string($routeName) && $routeName !== '', 404);
            try {
                $externalHref = route($routeName, $meta['route_params'] ?? []);
            } catch (\Throwable $e) {
                abort(404);
            }
        }

        $page = max(1, (int) $request->input('page', 1));
        $perPage = SiteAuditInventory::normalizePerPage($request->input('per_page', SiteAuditInventory::PER_PAGE_DEFAULT));
        $listPerPage = $perPage;
        $filterFields = $isExternalModule ? [] : SiteAuditReportFilter::fieldsForCode($code, (int) $crawl->id);
        $filterValues = $isExternalModule ? [] : SiteAuditReportFilter::valuesFromRequest($request, $code, (int) $crawl->id);
        $isCrawlImages = $code === 'crawl_images';
        $groupable = ! $isExternalModule && (SiteAuditDuplicateGrouper::isGroupable($code) || $isCrawlImages);
        $viewMode = $request->input('view', $groupable ? 'groups' : 'list');
        if (! in_array($viewMode, ['groups', 'list'], true) || ! $groupable) {
            $viewMode = $groupable ? 'groups' : 'list';
        }

        $showIgnored = in_array((string) $request->input('ignored', ''), ['1', 'true', 'yes'], true);
        $showFixed = in_array((string) $request->input('fixed', ''), ['1', 'true', 'yes'], true);
        $ignoreSvc = new SiteAuditIgnoreService();
        $noteSvc = new SiteAuditFindingNoteService();
        $projectId = (int) $crawl->project_id;
        $ignoredMap = [];
        $notesMap = [];
        $codeWideIgnored = false;
        if (! $isExternalModule) {
            $codeWideIgnored = SiteAuditIgnore::query()
                ->where('project_id', $projectId)
                ->where('code', $code)
                ->where('url_hash', '')
                ->exists();
        }

        $groups = [];
        $groupTotal = 0;
        $htmlSitewide = null;
        $groupsForcedToList = false;
        $rows = collect();
        $total = 0;
        $pages = 1;
        $invSort = null;
        $invDir = null;
        $batchStats = null;

        if ($isExternalModule) {
            // пустой отчёт — тело заменит карточка модуля
        } elseif (SiteAuditInventory::isInventorySource($meta['source'] ?? null)) {
            [$invSort, $invDir] = \App\Services\SiteAudit\SiteAuditCrawlPagesColumns::normalizeSort(
                $request->input('sort'),
                $request->input('dir')
            );
            if ((string) $meta['source'] === SiteAuditInventory::SOURCE_IMAGES) {
                [$invSort, $invDir] = \App\Services\SiteAudit\SiteAuditCrawlImagesColumns::normalizeSort(
                    $request->input('sort'),
                    $request->input('dir')
                );
            }
            $batchStats = null;
            if ((string) $meta['source'] === SiteAuditInventory::SOURCE_PAGES
                && ! empty($filterValues['batch'])
            ) {
                [$total, $rows, $batchStats] = SiteAuditBatchUrlLookup::paginate(
                    $crawl,
                    (string) $filterValues['batch'],
                    $page,
                    $perPage,
                    $invSort,
                    $invDir
                );
                $pages = max(1, (int) ceil($total / $perPage));
            } elseif ($isCrawlImages && $viewMode === 'groups') {
                $perPage = 20;
                [$total, $groups, $groupTotal, $htmlSitewide] = SiteAuditInventory::paginateImageGroups(
                    $crawl,
                    $page,
                    $perPage,
                    $filterValues,
                    $invSort,
                    $invDir
                );
                $rows = collect();
                $pages = max(1, (int) ceil(max(1, $groupTotal) / $perPage));
                $page = min($page, $pages);
            } else {
                [$total, $rows] = SiteAuditInventory::paginate(
                    $crawl,
                    (string) $meta['source'],
                    $page,
                    $perPage,
                    $filterValues,
                    $invSort,
                    $invDir
                );
                $pages = max(1, (int) ceil($total / $perPage));
            }
        } else {
            $codes = $this->reportCodes($code, $meta);
            $query = SiteAuditFinding::query()
                ->where('crawl_id', $crawl->id)
                ->whereIn('code', $codes);
            if ($code === 'serp_title_mismatch') {
                // Сначала расхождения, потом «нет в выдаче», затем «всё ок».
                $query->orderByRaw(
                    "CASE
                        WHEN JSON_LENGTH(COALESCE(JSON_EXTRACT(meta_json, '$.engines_mismatch'), JSON_ARRAY())) > 0 THEN 0
                        WHEN JSON_EXTRACT(meta_json, '$.engines.yandex.indexed') = false
                          OR JSON_EXTRACT(meta_json, '$.engines.google.indexed') = false THEN 1
                        ELSE 2
                     END"
                )->orderBy('id');
            } else {
                $query->orderBy('id');
            }
            SiteAuditReportFilter::applyToFindings($query, $crawl->id, $filterValues);
            if (! $showIgnored) {
                $ignoreSvc->excludeIgnored($query, $projectId);
            }
            if (! $showFixed) {
                $noteSvc->excludeFixed($query, $projectId);
            }
            $this->excludeEntityJunkNgramFindings($query, $code);

            $total = (clone $query)->count();

            // Groups без чанков тянут findings в память — на больших отчётах уходим в list.
            // HTML / исходящие / формы / noindex: чанки, без тихого отката.
            $groupsMax = SiteAuditDuplicateGrouper::groupsMemoryLimit($code);
            $groupsChunked = SiteAuditDuplicateGrouper::supportsChunkedGrouping($code);
            $wantedGroups = $viewMode === 'groups';
            if ($wantedGroups && ! $groupsChunked && $total > $groupsMax) {
                $viewMode = 'list';
                $groupsForcedToList = true;
            }

            $allGroupsForSummary = [];
            $needsSitewide = SiteAuditDuplicateGrouper::isHtmlErrors($code)
                || SiteAuditDuplicateGrouper::isLinkInverted($code)
                || SiteAuditDuplicateGrouper::isTextInNoindex($code)
                || SiteAuditDuplicateGrouper::isInsecureForm($code);

            if ($viewMode === 'groups') {
                if ($groupsChunked) {
                    $allGroups = SiteAuditDuplicateGrouper::groupFromQuery($query, $code);
                    if (SiteAuditDuplicateGrouper::usesSharedFindings($code)) {
                        $allGroups = $this->filterSharedFindingGroups(
                            $allGroups,
                            $ignoreSvc,
                            $noteSvc,
                            $projectId,
                            $code,
                            $showIgnored,
                            $showFixed
                        );
                    }
                    $allGroupsForSummary = $allGroups;
                    $groupTotal = count($allGroups);
                    $perPage = 20;
                    $pages = max(1, (int) ceil(max(1, $groupTotal) / $perPage));
                    $page = min($page, $pages);
                    $groups = array_slice($allGroups, ($page - 1) * $perPage, $perPage);
                    $rows = collect();
                    $ignoredMap = [];
                    $notesMap = [];
                } else {
                    $allRows = $query->get();
                    if ($code === 'images_without_alt') {
                        $allRows = $this->enrichImagesWithoutAltRows((int) $crawl->id, $allRows);
                    }
                    $allGroups = SiteAuditDuplicateGrouper::group($allRows, $code);
                    if (SiteAuditDuplicateGrouper::usesSharedFindings($code)) {
                        $allGroups = $this->filterSharedFindingGroups(
                            $allGroups,
                            $ignoreSvc,
                            $noteSvc,
                            $projectId,
                            $code,
                            $showIgnored,
                            $showFixed
                        );
                    }
                    $allGroupsForSummary = $allGroups;
                    $groupTotal = count($allGroups);
                    $perPage = 20;
                    $pages = max(1, (int) ceil(max(1, $groupTotal) / $perPage));
                    $page = min($page, $pages);
                    $groups = array_slice($allGroups, ($page - 1) * $perPage, $perPage);
                    $rows = collect();
                    if ($showIgnored) {
                        $ignoredMap = $ignoreSvc->ignoredMapForFindings($projectId, $allRows);
                    }
                    $notesMap = $noteSvc->mapForFindings($projectId, $allRows);
                }
            } else {
                $rows = $query->forPage($page, $perPage)->get();
                $pages = max(1, (int) ceil($total / $perPage));
                if ($code === 'images_without_alt') {
                    $rows = $this->enrichImagesWithoutAltRows((int) $crawl->id, $rows);
                }
                $ignoredMap = $ignoreSvc->ignoredMapForFindings($projectId, $rows);
                $notesMap = $noteSvc->mapForFindings($projectId, $rows);

                // В списке страниц ловим доминантный паттерн, но не на 10k+ URL
                // (там переключайтесь в «По ошибкам» — группировка чанками).
                if ($needsSitewide && $total >= 3 && $total <= $groupsMax) {
                    if ($groupsChunked) {
                        $allGroupsForSummary = SiteAuditDuplicateGrouper::groupFromQuery($query, $code);
                    } else {
                        $allForSummary = (clone $query)->get();
                        if ($code === 'images_without_alt') {
                            $allForSummary = $this->enrichImagesWithoutAltRows((int) $crawl->id, $allForSummary);
                        }
                        $allGroupsForSummary = SiteAuditDuplicateGrouper::group($allForSummary, $code);
                    }
                    if (SiteAuditDuplicateGrouper::usesSharedFindings($code)) {
                        $allGroupsForSummary = $this->filterSharedFindingGroups(
                            $allGroupsForSummary,
                            $ignoreSvc,
                            $noteSvc,
                            $projectId,
                            $code,
                            $showIgnored,
                            $showFixed
                        );
                    }
                }
            }

            if ($needsSitewide && $allGroupsForSummary !== []) {
                $htmlSitewide = SiteAuditDuplicateGrouper::sitewideSummary($allGroupsForSummary, $total);
            }

            if ($code === 'deep_pages' && $rows instanceof \Illuminate\Support\Collection && $rows->isNotEmpty()) {
                $rows = $this->enrichDeepPagesPaths((int) $crawl->id, $rows);
            }
            if ($code === 'index_count_mismatch' && $rows instanceof \Illuminate\Support\Collection && $rows->isNotEmpty()) {
                $rows = $this->enrichIndexMismatchRows((int) $crawl->id, $rows);
            }
            if (in_array($code, [
                'title_too_short',
                'title_too_long',
                'description_too_short',
                'description_too_long',
            ], true) && $rows instanceof \Illuminate\Support\Collection && $rows->isNotEmpty()) {
                $rows = $this->enrichMetaLengthTexts((int) $crawl->id, $code, $rows);
            }
            if ($code === 'similar_pages' && $rows instanceof \Illuminate\Support\Collection && $rows->isNotEmpty()) {
                $rows = $this->enrichSimilarPagesWordCounts((int) $crawl->id, $rows);
            }
        }

        $filterParams = SiteAuditReportFilter::queryParams($filterValues);
        if ($groupable) {
            $filterParams['view'] = $viewMode;
        }
        if ($showIgnored) {
            $filterParams['ignored'] = 1;
        }
        if ($showFixed) {
            $filterParams['fixed'] = 1;
        }
        if (SiteAuditInventory::isInventorySource($meta['source'] ?? null)) {
            $filterParams['sort'] = $invSort ?? 'url';
            $filterParams['dir'] = $invDir ?? 'asc';
            $filterParams['per_page'] = $listPerPage;
        } elseif ($request->filled('per_page')) {
            $filterParams['per_page'] = $listPerPage;
        }

        $sideCounts = $this->countsForCrawlDisplay($crawl);
        $sideCounts = $ignoreSvc->applyToCounts($sideCounts, $crawl);
        $sideCounts = $noteSvc->applyFixedToCounts($sideCounts, $crawl);

        $tree = $this->buildReportTree($sideCounts, 'tech', $crawl);
        $treeSeo = $this->buildReportTree($sideCounts, 'seo', $crawl);
        $treeAll = $this->buildReportTree($sideCounts, null, $crawl);
        $buckets = $this->bucketsFromTree($tree);
        $bucketsSeo = $this->bucketsFromTree($treeSeo);
        $bucketsAll = $this->bucketsFromTree($treeAll);

        $seoCodes = config('site_audit.seo_codes', []);
        $itemGroup = $meta['group'] ?? (in_array($code, $seoCodes, true) ? 'seo' : 'tech');
        // На отчёте по умолчанию открываем сводку со всеми замечаниями.
        $activeGroup = 'all';

        $showReferrers = in_array($code, SiteAuditLinkReferrers::targetCodes(), true);
        if ($showReferrers && $rows instanceof \Illuminate\Support\Collection && $rows->isNotEmpty()) {
            $targetUrls = $rows->pluck('url')->filter()->unique()->values()->all();
            $refMap = SiteAuditLinkReferrers::forCrawl((int) $crawl->id, $targetUrls);
            $pageOrigins = SiteAuditLinkReferrers::pageDiscoveryMap((int) $crawl->id, $targetUrls);
            $originFallback = SiteAuditLinkReferrers::originMeta($crawl, $targetUrls);
            $sitemapHref = SiteAuditLinkReferrers::sitemapViewUrl($crawl);
            $rows = $rows->map(function ($row) use ($refMap, $pageOrigins, $originFallback, $sitemapHref, $code) {
                $meta = is_array($row->meta_json ?? null) ? $row->meta_json : [];
                $url = (string) $row->url;

                // Источник постановки в очередь (discovered_* на странице) или страница со ссылкой.
                $via = trim((string) ($meta['discovered_via'] ?? ''));
                $from = trim((string) ($meta['discovered_from'] ?? ''));
                if ($via === '' && isset($pageOrigins[$url])) {
                    $via = (string) ($pageOrigins[$url]['via'] ?? '');
                    $from = (string) ($pageOrigins[$url]['from'] ?? '');
                }

                $refs = $refMap[$url] ?? [];
                $slashAlt = SiteAuditLinkReferrers::slashVariantPublic($url);
                if ($slashAlt !== null && ! empty($refMap[$slashAlt])) {
                    foreach ($refMap[$slashAlt] as $ref) {
                        if (! in_array($ref, $refs, true)) {
                            $refs[] = $ref;
                        }
                    }
                }
                // Не затираем referrers из meta finding (демо / агрегатор / ручной seed).
                if (! empty($meta['referrers']) && is_array($meta['referrers'])) {
                    foreach ($meta['referrers'] as $storedRef) {
                        $storedRef = trim((string) $storedRef);
                        if ($storedRef !== '' && ! in_array($storedRef, $refs, true)) {
                            $refs[] = $storedRef;
                        }
                    }
                }
                if (! empty($meta['from'])) {
                    $metaFrom = trim((string) $meta['from']);
                    if ($metaFrom !== '' && ! in_array($metaFrom, $refs, true)) {
                        array_unshift($refs, $metaFrom);
                    }
                }
                if ($from !== '' && ! in_array($from, $refs, true)) {
                    array_unshift($refs, $from);
                }

                // Битая ссылка / HEAD-цель: самой страницы в крауле нет — «откуда» = кто ссылается.
                if ($via === '' && $refs !== []) {
                    $via = 'link';
                    $from = (string) $refs[0];
                }

                $source = SiteAuditLinkReferrers::formatDiscoverySource($via, $from !== '' ? $from : null);
                $meta['origin_label'] = $source['label'];
                $meta['origin_hint'] = '';
                // Нет discovered_* (старый воркер / HEAD-only) — эвристика sitemap/посев.
                if ($meta['origin_label'] === '' && $via === '' && isset($originFallback[$url])) {
                    $fb = $originFallback[$url];
                    $meta['origin_label'] = (string) ($fb['label'] ?? '');
                    $meta['from_sitemap'] = ! empty($fb['from_sitemap']);
                    if (! empty($fb['from_sitemap']) && $sitemapHref) {
                        $meta['sitemap_href'] = $sitemapHref;
                    }
                }
                $meta['discovered_via'] = $via;
                $meta['discovered_from'] = $from !== '' ? $from : null;
                $meta['from_sitemap'] = $via === 'sitemap' || ! empty($meta['from_sitemap']);
                if ($via === 'sitemap') {
                    $meta['sitemap_href'] = $source['from'] ?: $sitemapHref;
                }

                // Старые проверки срезали слэш: в sitemap URL/, а в отчёте без / и 404.
                if (($row->code ?? '') === 'http_4xx' || ($code ?? '') === 'http_4xx') {
                    $path = (string) (parse_url($url, PHP_URL_PATH) ?: '');
                    if ($path !== '' && $path !== '/' && substr($path, -1) !== '/') {
                        $slashAltHint = SiteAuditLinkReferrers::slashVariantPublic($url);
                        if ($slashAltHint) {
                            $meta['slash_hint'] = true;
                            $meta['slash_url'] = $slashAltHint;
                            if ($via === 'sitemap' || ! empty($meta['from_sitemap'])) {
                                $meta['false_404_slash'] = true;
                            }
                        }
                    }
                }

                // via=link — страница-источник всегда первая в списке
                if ($via === 'link' && $from !== '' && ! in_array($from, $refs, true)) {
                    array_unshift($refs, $from);
                }
                $meta['referrers'] = array_slice($refs, 0, 12);
                $meta['referrer_count'] = count($refs);
                $row->meta_json = $meta;

                return $row;
            });
        }

        $serpIndexExtraRows = [];
        if ($code === 'index_count_mismatch') {
            $deepForExtra = is_array($crawl->progress_json['serp_index']['deep'] ?? null)
                ? $crawl->progress_json['serp_index']['deep']
                : [];
            $rawExtra = is_array($deepForExtra['extra_urls'] ?? null) ? $deepForExtra['extra_urls'] : [];
            if ($rawExtra !== []) {
                $serpIndexExtraRows = (new SiteAuditSerpIndexProbe())->enrichExtraUrls($crawl, $rawExtra);
            }
        }

        if (! $isExternalModule && ! SiteAuditInventory::isInventorySource($meta['source'] ?? null)) {
            $rows = $this->enrichFindingsPageColumns((int) $crawl->id, $rows);
        }

        return view('pages.site-audit-report', [
            'crawl' => $crawl,
            'project' => $crawl->project,
            'code' => $code,
            'meta' => $meta,
            'rows' => $rows,
            'groups' => $groups,
            'groupable' => $groupable,
            'viewMode' => $viewMode,
            'groupTotal' => $groupTotal,
            'groupsForcedToList' => $groupsForcedToList,
            'htmlSitewide' => $htmlSitewide,
            'isHtmlErrorReport' => SiteAuditDuplicateGrouper::isHtmlErrors($code),
            'isLinkInvertedReport' => SiteAuditDuplicateGrouper::isLinkInverted($code) || $isCrawlImages,
            'isTextInNoindexReport' => SiteAuditDuplicateGrouper::isTextInNoindex($code),
            'isInsecureFormReport' => SiteAuditDuplicateGrouper::isInsecureForm($code),
            'isCrawlImagesReport' => $isCrawlImages,
            'isImagesWithoutAltReport' => $code === 'images_without_alt',
            'total' => $total,
            'page' => $page,
            'perPage' => $listPerPage,
            'pages' => $pages,
            'bucketLabels' => self::BUCKET_LABELS,
            'filterFields' => $filterFields,
            'filterValues' => $filterValues,
            'filtersActive' => SiteAuditReportFilter::hasActive($filterValues),
            'filterAction' => route('pages.site-audit.report.show', [$crawl->id, $code]),
            'filterClearUrl' => route('pages.site-audit.report.show', [$crawl->id, $code]),
            'filterParams' => $filterParams,
            'showIgnored' => $showIgnored,
            'showFixed' => $showFixed,
            'ignoredMap' => $ignoredMap,
            'probeStatus' => SiteAuditProbeStatus::forCode($crawl, $code),
            'serpIndexDeep' => $code === 'index_count_mismatch'
                ? (is_array($crawl->progress_json['serp_index']['deep'] ?? null)
                    ? $crawl->progress_json['serp_index']['deep']
                    : null)
                : null,
            'serpIndexExtraRows' => $serpIndexExtraRows ?? [],
            'serpIndexWebmaster' => $code === 'index_count_mismatch'
                ? (new SiteAuditSerpIndexProbe())->webmasterStatusPayload($crawl)
                : null,
            'notesMap' => $notesMap,
            'codeWideIgnored' => $codeWideIgnored,
            'sideCounts' => $sideCounts,
            'tree' => $tree,
            'treeSeo' => $treeSeo,
            'treeAll' => $treeAll,
            'buckets' => $buckets,
            'bucketsSeo' => $bucketsSeo,
            'bucketsAll' => $bucketsAll,
            'crawlScale' => $crawl->scaleStats(),
            'activeGroup' => $activeGroup,
            'itemGroup' => $itemGroup,
            'showReferrers' => $showReferrers,
            'isExternalModule' => $isExternalModule,
            'externalHref' => $externalHref,
            'externalRelated' => $isExternalModule
                ? $this->externalModuleRelated($crawl, $code, $meta, $sideCounts)
                : [],
            'canIgnore' => ! $isExternalModule
                && ! DemoCabinet::isCurrentUser()
                && ! SiteAuditInventory::isInventorySource($meta['source'] ?? null),
            'canNote' => ! $isExternalModule
                && ! DemoCabinet::isCurrentUser()
                && ! SiteAuditInventory::isInventorySource($meta['source'] ?? null),
            'crawlPagesSort' => $invSort ?? null,
            'crawlPagesDir' => $invDir ?? null,
            'batchStats' => $batchStats,
        ]);
    }

    /**
     * Связанные отчёты аудита для внешнего модуля (lite-перекрытие).
     *
     * @return list<array{code:string,title:string,count:int,href:string}>
     */
    private function externalModuleRelated(
        SiteAuditCrawl $crawl,
        string $code,
        array $meta,
        array $sideCounts
    ): array {
        $related = $meta['related_codes'] ?? [];
        if (! is_array($related) || $related === []) {
            return [];
        }

        $catalog = $this->findingsCatalogForCrawl($crawl);
        $out = [];
        foreach ($related as $relCode) {
            $relCode = (string) $relCode;
            if ($relCode === '' || ! isset($catalog[$relCode])) {
                continue;
            }
            $relMeta = $catalog[$relCode];
            $count = 0;
            if (! empty($relMeta['virtual']) && is_array($relMeta['codes'] ?? null)) {
                foreach ($relMeta['codes'] as $child) {
                    $count += (int) ($sideCounts[(string) $child] ?? 0);
                }
            } else {
                $count = (int) ($sideCounts[$relCode] ?? 0);
            }
            $out[] = [
                'code' => $relCode,
                'title' => (string) ($relMeta['title'] ?? $relCode),
                'count' => $count,
                'href' => route('pages.site-audit.report.show', [$crawl->id, $relCode]),
            ];
        }

        return $out;
    }

    /**
     * Точечный запуск опциональной пробы (PSI / SERP…) по уже скачанной проверке.
     */
    public function runProbe(Request $request, int $id)
    {
        if (DemoCabinet::isCurrentUser()) {
            if ($request->expectsJson()) {
                return response()->json(['error' => 'demo'], 403);
            }
            abort(403);
        }

        $crawl = $this->ownedCrawl($id);
        $this->assertCrawlOwner($crawl);
        if ($crawl->status !== SiteAuditCrawl::STATUS_DONE
            && $crawl->status !== SiteAuditCrawl::STATUS_AGGREGATING) {
            return redirect()
                ->back(302, [], route('pages.site-audit.crawl.show', $crawl->id))
                ->with('status', 'Сначала дождитесь завершения проверки');
        }

        $probe = trim((string) $request->input('probe', ''));
        if ($probe === '' || ! isset(SiteAuditProbeStatus::catalog()[$probe])) {
            return redirect()->back()->with('status', 'Неизвестная проверка');
        }

        $mode = trim((string) $request->input('mode', ''));
        $engine = trim((string) $request->input('engine', ''));
        $result = (new SiteAuditProbeRunner())->run(
            $crawl,
            $probe,
            true,
            $mode,
            $engine !== '' ? $engine : null
        );
        $code = trim((string) $request->input('code', ''));
        $back = $code !== ''
            ? route('pages.site-audit.report.show', [$crawl->id, $code])
            : route('pages.site-audit.crawl.show', $crawl->id);

        return redirect($back)->with('status', $result['message'] ?? 'Готово');
    }

    public function cancelCrawl(Request $request, int $id)
    {
        if (DemoCabinet::isCurrentUser()) {
            if ($request->expectsJson()) {
                return response()->json(['error' => 'demo'], 403);
            }
            abort(403);
        }

        $crawl = $this->ownedCrawl($id);
        $this->assertCrawlOwner($crawl);
        if ($crawl->isFinished()) {
            if ($request->expectsJson()) {
                return response()->json([
                    'ok' => true,
                    'status' => $crawl->status,
                    'status_label' => $crawl->statusLabelRu(),
                    'finished' => true,
                ]);
            }

            return redirect()
                ->back(302, [], route('pages.site-audit') . '#sa-history')
                ->with('status', 'Проверка уже завершена');
        }

        $crawl->status = SiteAuditCrawl::STATUS_CANCELLED;
        $crawl->error = 'Остановлен пользователем';
        $crawl->finished_at = now();
        // Бакеты пишутся только в aggregate finalize — при стопе снимем снимок из findings,
        // иначе в истории всегда 0.
        $buckets = $crawl->refreshBucketsFromFindings(false);
        $crawl->save();

        SiteAuditUserAgentSession::clear($crawl->id);
        SiteAuditGlobalCap::promoteWaiting();

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'status' => $crawl->status,
                'status_label' => $crawl->statusLabelRu(),
                'finished' => true,
                'can_resume' => (new \App\Services\SiteAudit\SiteAuditCrawlEngine())->canResume($crawl),
                'pages_fetched' => (int) $crawl->pages_fetched,
                'pages_total' => $crawl->displayPagesTotal(),
                'buckets' => $buckets,
                'id' => (int) $crawl->id,
            ]);
        }

        return redirect()
            ->back(302, [], route('pages.site-audit') . '#sa-history')
            ->with('status', 'Проверка остановлена');
    }

    public function destroyCrawl(Request $request, int $id)
    {
        if (DemoCabinet::isCurrentUser()) {
            if ($request->expectsJson()) {
                return response()->json(['error' => 'demo'], 403);
            }
            abort(403);
        }

        $crawl = $this->ownedCrawl($id);
        $this->assertCrawlOwner($crawl);
        if (! $crawl->isFinished()) {
            if ($request->expectsJson()) {
                return response()->json([
                    'error' => 'active',
                    'message' => 'Нельзя удалить незавершённую проверку — сначала остановите',
                ], 422);
            }

            return redirect()
                ->route('pages.site-audit.crawl.show', $crawl->id)
                ->with('status', 'Нельзя удалить незавершённую проверку — сначала остановите');
        }

        (new SiteAuditPruner())->queueDeleteCrawl($crawl);

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'redirect' => route('pages.site-audit'),
            ]);
        }

        return redirect()->route('pages.site-audit')->with('status', 'Проверка удалена (очистка данных в фоне)');
    }

    public function destroyProject(Request $request, int $id)
    {
        if (DemoCabinet::isCurrentUser()) {
            abort(403);
        }

        $user = Auth::user();
        abort_unless($user, 401);

        $project = SiteAuditProject::query()->where('id', $id)->firstOrFail();
        abort_unless($project->canEditSettingsBy((int) $user->id), 403);

        $active = SiteAuditCrawl::query()
            ->where('project_id', $project->id)
            ->whereNotIn('status', [
                SiteAuditCrawl::STATUS_DONE,
                SiteAuditCrawl::STATUS_FAILED,
            ])
            ->exists();

        if ($active) {
            return redirect()
                ->route('pages.site-audit')
                ->with('status', 'Сначала дождитесь завершения активной проверки');
        }

        $pruner = new SiteAuditPruner();
        foreach ($project->crawls()->orderBy('id')->get() as $crawl) {
            $pruner->queueDeleteCrawl($crawl);
        }
        $project->delete();

        return redirect()->route('pages.site-audit')->with('status', 'Проект удалён (очистка данных в фоне)');
    }

    public function saveSchedule(Request $request, int $projectId)
    {
        if (DemoCabinet::isCurrentUser()) {
            abort(403);
        }

        $user = Auth::user();
        abort_unless($user, 401);

        $project = SiteAuditProject::query()
            ->where('id', $projectId)
            ->firstOrFail();
        abort_unless($project->canEditSettingsBy((int) $user->id), 403);

        $user = $project->user;
        abort_unless($user, 404);

        $request->validate(['month_day' => 'nullable|integer|min:1|max:31']);
        $previousSchedule = SiteAuditSchedule::query()->where('project_id', $project->id)->where('user_id', $user->id)->first();
        $monthDay = $request->input('month_day') ?: ($previousSchedule ? $previousSchedule->monthDay() : Carbon::now()->day);

        $enabled = $request->boolean('enabled', false);
        $frequency = SiteAuditSchedule::normalizeFrequency($request->input('frequency', SiteAuditSchedule::FREQ_WEEKLY));
        $weekday = SiteAuditSchedule::normalizeWeekday($request->input('weekday'));
        $hour = SiteAuditSchedule::normalizeHour($request->input('hour', 4));

        if (! $enabled) {
            SiteAuditSchedule::query()
                ->where('user_id', $user->id)
                ->where('project_id', $project->id)
                ->delete();

            return redirect()->route('pages.site-audit')->with('status', 'Расписание отключено');
        }

        if (! SiteAuditSchedule::allowedForUser($user)) {
            return redirect()->route('pages.site-audit')
                ->with('error', 'Авторасписание недоступно на вашем тарифе (на Free — 0 слотов)');
        }

        $existing = SiteAuditSchedule::query()
            ->where('user_id', $user->id)
            ->where('project_id', $project->id)
            ->where('enabled', true)
            ->first();

        if (! $existing && ! SiteAuditLimits::canEnableSchedule($user, $project->id)) {
            $lim = SiteAuditLimits::schedulesLimit($user);

            return redirect()->route('pages.site-audit')
                ->with('error', "Лимит авторасписаний исчерпан ({$lim}). Отключите другое или увеличьте тариф.");
        }

        $concurrency = SiteAuditLimits::resolveConcurrency($user, $request->input('concurrency', 1));
        $pagesLimit = SiteAuditLimits::resolvePagesLimit($user, $request->input('pages_limit'));
        $speed = (string) $request->input('crawl_speed', 'normal');
        $presets = config('site_audit.speed_presets', []);
        if (! isset($presets[$speed])) {
            $speed = 'normal';
        }

        $schedule = SiteAuditSchedule::query()->firstOrNew([
            'user_id' => $user->id,
            'project_id' => $project->id,
        ]);
        $schedule->domain = $project->domain;
        $schedule->enabled = true;
        $schedule->frequency = $frequency;
        $schedule->settings_json = [
            'crawl_speed' => $speed,
            'concurrency' => $concurrency,
            'pages_limit' => $pagesLimit,
            'weekday' => $weekday,
            'month_day' => (int) $monthDay,
            'hour' => $hour,
            'save_html' => 'off',
        ];
        $schedule->next_run_at = $schedule->computeNextRun(Carbon::now());
        $schedule->save();

        $when = $schedule->next_run_at
            ? $schedule->next_run_at->format('d.m.Y H:i')
            : '—';

        return redirect()->route('pages.site-audit')
            ->with('status', 'Расписание сохранено. Следующий запуск: ' . $when);
    }

    /**
     * Немедленный запуск проверки сайта с настройками расписания
     * (скорость, потоки, лимит страниц). Дату следующего автозапуска не сдвигает.
     */
    public function runProjectNow(Request $request, int $projectId): JsonResponse
    {
        $request->headers->set('Accept', 'application/json');
        if (DemoCabinet::isCurrentUser()) {
            return response()->json(['error' => 'demo', 'message' => 'В демо кабинете запуск аудита недоступен'], 403);
        }

        $user = Auth::user();
        abort_unless($user, 401);

        $project = SiteAuditProject::query()->where('id', $projectId)->firstOrFail();
        abort_unless($project->canEditSettingsBy((int) $user->id), 403);

        $owner = $project->user;
        abort_unless($owner, 404);

        if (is_string($request->input('pages_limit'))) {
            $request->merge(['pages_limit' => preg_replace('/[\s\x{00a0}\x{202f}]+/u', '', $request->input('pages_limit'))]);
        }
        $request->validate([
            'crawl_speed' => 'nullable|string|in:' . implode(',', array_keys(config('site_audit.speed_presets', ['normal' => []]))),
            'concurrency' => 'nullable|integer|min:1',
            'pages_limit' => 'nullable|integer|min:1',
            'checklist_sync' => 'nullable|boolean',
        ]);

        // Что не передано — берём из сохранённого расписания, затем из настроек проекта.
        $schedule = SiteAuditSchedule::query()
            ->where('user_id', $owner->id)
            ->where('project_id', $project->id)
            ->first();
        $saved = $schedule && is_array($schedule->settings_json) ? $schedule->settings_json : [];
        $projectSettings = is_array($project->settings_json) ? $project->settings_json : [];
        $pick = function (string $key) use ($request, $saved, $projectSettings) {
            if ($request->filled($key)) {
                return $request->input($key);
            }

            return $saved[$key] ?? ($projectSettings[$key] ?? null);
        };

        $settings = array_merge($projectSettings, [
            'pages_only' => false,
            'seed_urls' => [],
            'save_html' => 'off',
            'crawl_speed' => (string) ($pick('crawl_speed') ?: 'normal'),
            'concurrency' => SiteAuditLimits::resolveConcurrency($owner, $pick('concurrency') ?: 1),
            'pages_limit' => SiteAuditLimits::resolvePagesLimit($owner, $pick('pages_limit')),
        ]);

        try {
            $crawl = (new SiteAuditCrawlStarter())->start($owner, $project->domain, $settings, true);
        } catch (\Throwable $e) {
            return response()->json(['error' => 'limit', 'message' => $e->getMessage()], 422);
        }

        // Ответ на вопрос при запуске храним на самой проверке: синк идёт после её окончания.
        // В настройки проекта и расписания эту метку не пишем.
        $syncChecklist = $request->boolean('checklist_sync');
        $progress = is_array($crawl->progress_json) ? $crawl->progress_json : [];
        $progress['checklist_sync'] = $syncChecklist;
        $crawl->progress_json = $progress;
        $crawl->save();

        $waiting = $crawl->status === SiteAuditCrawl::STATUS_QUEUED_WAIT;
        $message = $waiting
            ? 'Проверка #' . $crawl->id . ' в очереди — прогресс в истории проверок.'
            : 'Проверка #' . $crawl->id . ' запущена. Прогресс — в истории проверок.';
        $message .= $syncChecklist
            ? ' Задачи в чеклист добавятся после окончания проверки.'
            : ' Задачи в чеклист добавляться не будут.';
        if ($waiting) {
            $block = SiteAuditGlobalCap::blockingActiveSummary((int) $owner->id, (int) $crawl->id);
            if ($block) {
                $message .= ' Сейчас: ' . $block;
            }
        }

        return response()->json([
            'ok' => true,
            'crawl_id' => $crawl->id,
            'status' => $crawl->status,
            'status_label' => $crawl->statusLabelRu(),
            'pages_fetched' => (int) $crawl->pages_fetched,
            'pages_total' => (int) $crawl->displayPagesTotal(),
            'crawl_url' => route('pages.site-audit.crawl.show', $crawl->id),
            'redirect' => route('pages.site-audit', ['highlight' => $crawl->id]) . '#sa-history',
            'message' => $message,
        ]);
    }

    public function createShare(Request $request, int $id): JsonResponse
    {
        if (DemoCabinet::isCurrentUser()) {
            return response()->json(['error' => 'demo'], 403);
        }

        $crawl = $this->ownedCrawl($id);
        $this->assertCrawlOwner($crawl);
        if ($crawl->status !== SiteAuditCrawl::STATUS_DONE) {
            return response()->json(['error' => 'status', 'message' => 'Шаринг только для готовой проверки'], 422);
        }

        $wantWhite = $request->boolean('white_label');
        $brandName = trim((string) $request->input('brand_name', ''));
        $brandUrl = trim((string) $request->input('brand_url', ''));
        $clearLogo = $request->boolean('clear_logo');

        if ($wantWhite) {
            $user = Auth::user();
            if (! SiteAuditSchedule::allowedForUser($user)) {
                return response()->json([
                    'error' => 'tariff',
                    'message' => 'White-label доступен только на платных тарифах',
                ], 422);
            }
            $crawl->share_white_label = true;
            $crawl->share_brand_name = $brandName !== '' ? mb_substr($brandName, 0, 120) : null;
            $crawl->share_brand_url = $brandUrl !== '' ? mb_substr($brandUrl, 0, 255) : null;

            if ($clearLogo) {
                $crawl->clearWhiteLabelLogo();
            } elseif ($request->hasFile('brand_logo')) {
                $request->validate([
                    'brand_logo' => 'file|mimes:png,jpg,jpeg,webp,gif,svg|max:1024',
                ]);
                $file = $request->file('brand_logo');
                $ext = strtolower($file->getClientOriginalExtension() ?: 'png');
                if (! in_array($ext, ['png', 'jpg', 'jpeg', 'webp', 'gif', 'svg'], true)) {
                    $ext = 'png';
                }
                $crawl->clearWhiteLabelLogo();
                $path = $file->storeAs(
                    'site-audit-wl',
                    $crawl->id . '.' . $ext,
                    'public'
                );
                $crawl->share_brand_logo = $path ?: null;
            }
        } else {
            $crawl->share_white_label = false;
            $crawl->share_brand_name = null;
            $crawl->share_brand_url = null;
            $crawl->clearWhiteLabelLogo();
        }

        if (! $crawl->share_token) {
            $crawl->share_token = bin2hex(random_bytes(24));
        }
        $crawl->share_enabled_at = now();
        $crawl->save();

        $wl = $crawl->whiteLabelMeta();

        return response()->json([
            'ok' => true,
            'url' => $crawl->publicShareUrl(),
            'token' => $crawl->share_token,
            'white_label' => $wl['enabled'],
            'brand_name' => $wl['brand_name'],
            'brand_url' => $wl['brand_url'],
            'brand_logo_url' => $wl['brand_logo_url'],
        ]);
    }

    public function revokeShare(int $id): JsonResponse
    {
        if (DemoCabinet::isCurrentUser()) {
            return response()->json(['error' => 'demo'], 403);
        }

        $crawl = $this->ownedCrawl($id);
        $this->assertCrawlOwner($crawl);
        $crawl->share_enabled_at = null;
        // token и white-label настройки оставляем — можно снова включить ту же ссылку
        $crawl->save();

        return response()->json(['ok' => true]);
    }

    public function generateActionPlan(Request $request, int $id): JsonResponse
    {
        if (DemoCabinet::isCurrentUser()) {
            return response()->json(['error' => 'demo', 'message' => 'В демо недоступно'], 403);
        }

        $crawl = $this->ownedCrawl($id);
        $this->assertCrawlOwner($crawl);
        if ($crawl->status !== SiteAuditCrawl::STATUS_DONE) {
            return response()->json(['error' => 'status', 'message' => 'План только для готовой проверки'], 422);
        }

        $withAi = $request->boolean('ai');
        if ($withAi && ! SiteAuditSchedule::allowedForUser(Auth::user())) {
            return response()->json([
                'error' => 'tariff',
                'message' => 'ИИ-резюме плана доступно на платных тарифах',
            ], 422);
        }

        $builder = new SiteAuditActionPlanBuilder();
        $plan = $builder->build($crawl, $withAi);

        $progress = is_array($crawl->progress_json) ? $crawl->progress_json : [];
        $progress['action_plan'] = $plan;
        $crawl->progress_json = $progress;
        $crawl->save();

        return response()->json([
            'ok' => true,
            'plan' => $plan,
        ]);
    }

    public function toggleActionPlanItem(Request $request, int $id): JsonResponse
    {
        if (DemoCabinet::isCurrentUser()) {
            return response()->json(['error' => 'demo'], 403);
        }

        $crawl = $this->ownedCrawl($id);
        $code = trim((string) $request->input('code', ''));
        if ($code === '') {
            return response()->json(['error' => 'code'], 422);
        }
        $done = $request->boolean('done');

        $progress = is_array($crawl->progress_json) ? $crawl->progress_json : [];
        $plan = is_array($progress['action_plan'] ?? null) ? $progress['action_plan'] : null;
        if (! $plan) {
            return response()->json(['error' => 'no_plan', 'message' => 'Сначала сформируйте план'], 422);
        }

        $builder = new SiteAuditActionPlanBuilder();
        $plan = $builder->toggleDone($plan, $code, $done);
        $progress['action_plan'] = $plan;
        $crawl->progress_json = $progress;
        $crawl->save();

        return response()->json(['ok' => true, 'plan' => $plan]);
    }

    public function start(Request $request): JsonResponse
    {
        if (! Auth::check()) {
            return response()->json(['error' => 'auth'], 401);
        }

        if (DemoCabinet::isCurrentUser()) {
            return response()->json(['error' => 'demo', 'message' => 'В демо кабинете запуск аудита недоступен'], 403);
        }

        $domains = $this->parseSiteAuditDomains($request->input('domain', ''));

        $seed = trim((string) $request->input('seed_urls', ''));
        $seedUrls = [];
        if ($seed !== '') {
            foreach (preg_split('/\R+/', $seed) as $line) {
                $line = trim($line);
                if ($line !== '') {
                    $seedUrls[] = $line;
                }
            }
        }

        $pagesOnly = in_array((string) $request->input('pages_only', ''), ['1', 'true', 'yes', 'on'], true)
            || ($domains === [] && $seedUrls !== []);

        if ($pagesOnly && $seedUrls === []) {
            return response()->json([
                'error' => 'seeds',
                'message' => 'Режим «только страницы»: укажите URL (по одному на строку) в поле «Страницы / доп. URL»',
            ], 422);
        }
        if (! $pagesOnly && $domains === []) {
            return response()->json([
                'error' => 'domain',
                'message' => 'Укажите домен(ы) или включите «только эти страницы» и перечислите URL',
            ], 422);
        }

        $starter = new SiteAuditCrawlStarter();
        $user = Auth::user();
        $started = [];
        $errors = [];

        /** @var array<int, array{domain:string,settings:array}> $jobs */
        $jobs = [];

        if ($pagesOnly) {
            $groups = \App\Services\SiteAudit\SiteAuditSeedGroups::groupByHost($seedUrls);
            if ($groups === []) {
                return response()->json([
                    'error' => 'seeds',
                    'message' => 'Не удалось разобрать URL. Нужны полные адреса вида https://site.ru/page',
                ], 422);
            }
            // если в «Доменах» что-то указано — ограничиваем группы этими хостами
            if ($domains !== []) {
                $allowed = [];
                foreach ($domains as $d) {
                    $allowed[preg_replace('/^www\./', '', strtolower($d))] = true;
                }
                $groups = array_filter($groups, function ($urls, $host) use ($allowed) {
                    return isset($allowed[$host]);
                }, ARRAY_FILTER_USE_BOTH);
                if ($groups === []) {
                    return response()->json([
                        'error' => 'seeds',
                        'message' => 'URL не совпадают с указанными доменами',
                    ], 422);
                }
            }
            $tariffPages = \App\Support\SiteAuditLimits::pagesPerCrawlLimit($user);
            foreach ($groups as $host => $urls) {
                $urls = array_values(array_slice($urls, 0, max(1, $tariffPages)));
                $jobs[] = [
                    'domain' => $host,
                    'settings' => [
                        'seed_urls' => $urls,
                        'pages_only' => true,
                        'pages_limit' => SiteAuditLimits::resolvePagesLimit(
                            $user,
                            $request->input('pages_limit', count($urls))
                        ),
                        'save_html' => 'off',
                        'crawl_speed' => (string) $request->input('crawl_speed', 'normal'),
                        'concurrency' => SiteAuditLimits::resolveConcurrency($user, $request->input('concurrency', 1)),
                        'exclude_patterns' => '',
                        'virtual_robots' => (string) $request->input('virtual_robots', ''),
                        'html_checker' => (string) $request->input('html_checker', \App\Services\SiteAudit\SiteAuditHtmlChecker::defaultChecker()),
                        'extra_hosts' => [],
                    ],
                ];
            }
        } else {
            foreach ($domains as $domain) {
                $settings = [
                    'seed_urls' => $seedUrls,
                    'pages_only' => false,
                    'save_html' => 'off',
                    'crawl_speed' => (string) $request->input('crawl_speed', 'normal'),
                    'concurrency' => SiteAuditLimits::resolveConcurrency($user, $request->input('concurrency', 1)),
                    'exclude_patterns' => '',
                    'virtual_robots' => (string) $request->input('virtual_robots', ''),
                    'html_checker' => (string) $request->input('html_checker', \App\Services\SiteAudit\SiteAuditHtmlChecker::defaultChecker()),
                    'extra_hosts' => count($domains) === 1
                        ? \App\Services\SiteAudit\SiteAuditUrlNormalizer::parseExtraHosts($request->input('extra_hosts', ''))
                        : [],
                ];
                if ($request->filled('pages_limit')) {
                    $settings['pages_limit'] = SiteAuditLimits::resolvePagesLimit($user, $request->input('pages_limit'));
                }
                $jobs[] = ['domain' => $domain, 'settings' => $settings];
            }
        }

        foreach ($jobs as $index => $job) {
            $domain = $job['domain'];
            $settings = $job['settings'];
            try {
                $crawl = $starter->start(
                    $user,
                    $domain,
                    $settings,
                    true,
                    false,
                    $index > 0
                );
                $started[] = [
                    'crawl_id' => $crawl->id,
                    'domain' => $domain,
                    'status' => $crawl->status,
                    'pages_only' => ! empty($settings['pages_only']),
                ];
            } catch (\Throwable $e) {
                $errors[] = $domain . ': ' . $e->getMessage();
                if ($index === 0 || strpos($e->getMessage(), 'лимит') !== false) {
                    break;
                }
            }
        }

        if ($started === []) {
            return response()->json([
                'error' => 'limit',
                'message' => $errors[0] ?? 'Не удалось запустить проверку',
            ], 422);
        }

        $first = $started[0];
        $n = count($started);
        $waiting = ($first['status'] ?? '') === SiteAuditCrawl::STATUS_QUEUED_WAIT;
        if ($pagesOnly) {
            $msg = $n === 1
                ? ($waiting
                    ? 'Проверка страниц поставлена в очередь — сейчас идёт другая проверка.'
                    : 'Запущена проверка только указанных страниц.')
                : "Запущено проверок: {$n} только по страницам (разные домены → разные проекты).";
        } else {
            $msg = $n === 1
                ? ($waiting
                    ? 'Проверка в очереди — дождётся окончания текущего (или свободного слота на сервере).'
                    : 'Проверка запущена. Прогресс — в истории проверок.')
                : "Запущено проверок: {$n}. Прогресс — в истории проверок.";
        }
        if ($waiting) {
            $block = SiteAuditGlobalCap::blockingActiveSummary((int) $user->id, (int) $first['crawl_id']);
            if ($block) {
                $msg .= ' Сейчас: ' . $block;
            }
        }
        if ($errors !== []) {
            $msg .= ' Не запущено: ' . implode('; ', $errors);
        }

        return response()->json([
            'ok' => true,
            'crawl_id' => $first['crawl_id'],
            'crawl_ids' => array_column($started, 'crawl_id'),
            'started' => $started,
            'errors' => $errors,
            'status' => $first['status'],
            'status_url' => route('pages.site-audit.crawl.status', $first['crawl_id']),
            'redirect' => route('pages.site-audit'),
            'message' => $msg,
        ]);
    }

    /**
     * Домены из textarea: один на строку, без дублей; допускаются URL с протоколом/путём.
     *
     * @param  mixed  $raw
     * @return string[]
     */
    private function parseSiteAuditDomains($raw): array
    {
        $out = [];
        $seen = [];
        foreach (preg_split('/\R+/', (string) $raw) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $line = preg_replace('#^https?://#i', '', $line);
            $line = preg_replace('#/.*$#', '', $line);
            $line = strtolower(rtrim((string) $line, '/'));
            $line = preg_replace('/:\d+$/', '', $line);
            if ($line === '' || isset($seen[$line])) {
                continue;
            }
            $seen[$line] = true;
            $out[] = $line;
        }

        return $out;
    }

    /**
     * Продолжить failed/cancelled проверка с сохранённой очередью (тот же id).
     */
    public function continueCrawl(Request $request, int $id)
    {
        if (DemoCabinet::isCurrentUser()) {
            if ($request->expectsJson()) {
                return response()->json(['error' => 'demo', 'message' => 'В демо недоступно'], 403);
            }
            abort(403);
        }

        $crawl = $this->ownedCrawl($id);
        $this->assertCrawlOwner($crawl);
        $engine = new \App\Services\SiteAudit\SiteAuditCrawlEngine();

        try {
            $crawl = $engine->resume($crawl);
        } catch (\Throwable $e) {
            if ($request->expectsJson()) {
                return response()->json(['error' => 'resume', 'message' => $e->getMessage()], 422);
            }

            return redirect()
                ->route('pages.site-audit.crawl.show', $id)
                ->with('status', $e->getMessage());
        }

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'crawl_id' => $crawl->id,
                'status' => $crawl->status,
                'status_label' => $crawl->statusLabelRu(),
                'finished' => $crawl->isFinished(),
                'can_resume' => false,
                'status_url' => route('pages.site-audit.crawl.status', $crawl->id),
                'redirect' => route('pages.site-audit'),
                'message' => 'Сканирование продолжено с сохранённого места.',
            ]);
        }

        return redirect(
            route('pages.site-audit') . '?highlight=' . $crawl->id . '#sa-history'
        )->with('status', 'Проверка #' . $crawl->id . ' продолжен с ' . (int) $crawl->pages_fetched . ' URL');
    }

    /**
     * Повторная проверка проекта с настройками исходного (скорость, exclude, seed, лимит).
     */
    public function repeatCrawl(Request $request, int $id)
    {
        if (DemoCabinet::isCurrentUser()) {
            if ($request->expectsJson()) {
                return response()->json(['error' => 'demo', 'message' => 'В демо кабинете запуск аудита недоступен'], 403);
            }
            abort(403);
        }

        $source = $this->ownedCrawl($id);
        $this->assertCrawlOwner($source);
        $project = $source->project;
        if (! $project || ! $project->domain) {
            if ($request->expectsJson()) {
                return response()->json(['error' => 'project', 'message' => 'У проверки нет проекта'], 422);
            }

            return redirect()
                ->route('pages.site-audit')
                ->with('status', 'У проверки нет проекта');
        }

        $settings = array_merge(
            is_array($project->settings_json) ? $project->settings_json : [],
            is_array($source->progress_json['settings'] ?? null) ? $source->progress_json['settings'] : []
        );
        $settings['pages_limit'] = max(1, (int) $source->pages_limit);
        if (! empty($source->save_html)) {
            $settings['save_html'] = $source->save_html;
        }

        try {
            $crawl = (new SiteAuditCrawlStarter())->start(
                Auth::user(),
                $project->domain,
                $settings,
                true
            );
            if (! empty($settings['pages_limit'])) {
                $crawl->pages_limit = SiteAuditLimits::resolvePagesLimit(Auth::user(), $settings['pages_limit']);
                $crawl->save();
            }
        } catch (\Throwable $e) {
            if ($request->expectsJson()) {
                return response()->json(['error' => 'limit', 'message' => $e->getMessage()], 422);
            }

            return redirect()
                ->route('pages.site-audit')
                ->with('status', $e->getMessage());
        }

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'crawl_id' => $crawl->id,
                'status' => $crawl->status,
                'status_label' => $crawl->statusLabelRu(),
                'finished' => $crawl->isFinished(),
                'status_url' => route('pages.site-audit.crawl.status', $crawl->id),
                'redirect' => route('pages.site-audit'),
                'message' => 'Повтор запущен. Прогресс — в истории проверок.',
            ]);
        }

        return redirect(
            route('pages.site-audit') . '?highlight=' . $crawl->id . '#sa-history'
        )->with('status', 'Повторная проверка #' . $crawl->id . ' запущенаа');
    }

    public function crawlStatus(int $id): JsonResponse
    {
        $crawl = $this->ownedCrawl($id);

        $counts = $this->countsForCrawlDisplay($crawl);
        $counts = (new SiteAuditIgnoreService())->applyToCounts($counts, $crawl);
        $counts = (new SiteAuditFindingNoteService())->applyFixedToCounts($counts, $crawl);

        $liveCountsMax = max(500, (int) config('site_audit.live_counts_max_pages', 3000));
        $heavyLive = ! $crawl->isFinished() && (int) $crawl->pages_fetched >= $liveCountsMax;

        $buckets = is_array($crawl->buckets_json) ? $crawl->buckets_json : [];
        if ($crawl->isFinished()) {
            if ($buckets === []) {
                $buckets = $this->bucketsFromTree($this->buildReportTree($counts, null));
            }
        } elseif ($heavyLive) {
            // Крупный скан: не GROUP BY code на каждый poll — берём снимок severity.
            if ($crawl->bucketsAreEmpty()) {
                $lockKey = 'site_audit_bucket_snap_poll_' . $crawl->id;
                if (\Illuminate\Support\Facades\Cache::add($lockKey, 1, 45)) {
                    try {
                        $crawl->maybeRefreshBucketSnapshot(true);
                        $crawl->refresh();
                    } catch (\Throwable $e) {
                        // оставляем нули до следующего тика Continue
                    }
                    $buckets = is_array($crawl->buckets_json) ? $crawl->buckets_json : [];
                }
            }
            if ($buckets === []) {
                $buckets = [
                    'critical' => 0,
                    'other' => 0,
                    'important' => 0,
                    'warning' => 0,
                    'info' => 0,
                ];
            }
        } else {
            $buckets = $this->bucketsFromTree($this->buildReportTree($counts, null));
        }

        $queueHint = null;
        if (! $crawl->isFinished()
            && in_array($crawl->status, [
                \App\SiteAuditCrawl::STATUS_QUEUED,
                \App\SiteAuditCrawl::STATUS_DISCOVERING,
                \App\SiteAuditCrawl::STATUS_FETCHING,
            ], true)
            && (int) $crawl->pages_fetched < 1
            && $crawl->updated_at
            && $crawl->updated_at->lt(now()->subSeconds(45))
        ) {
            $guard = \App\Support\SiteAuditLocalQueueGuard::ensureWorkers();
            if (! ($guard['ok'] ?? true)) {
                $queueHint = $guard['message'] ?? 'Очередь аудита не обрабатывается';
            }
        }

        $pagesTotal = $crawl->displayPagesTotal();

        return response()->json([
            'id' => $crawl->id,
            'status' => $crawl->status,
            'status_label' => $crawl->statusLabelRu(),
            'pages_fetched' => (int) $crawl->pages_fetched,
            'pages_total' => $pagesTotal,
            'pages_unchanged' => (int) (($crawl->progress_json['pages_unchanged'] ?? 0)),
            'buckets' => $buckets,
            'buckets_hidden' => (new SiteAuditIgnoreService())->hiddenBucketsForCrawl($crawl),
            'counts' => $counts,
            'error' => $crawl->error,
            'finished' => $crawl->isFinished(),
            'can_resume' => (new \App\Services\SiteAudit\SiteAuditCrawlEngine())->canResume($crawl),
            'progress_pct' => $pagesTotal > 0
                ? (int) round(100 * $crawl->pages_fetched / $pagesTotal)
                : 0,
            'started_at' => optional($crawl->started_at)->format('d.m H:i'),
            'finished_at' => optional($crawl->finished_at)->format('d.m H:i'),
            'eta_at' => $crawl->estimateFinishedAtFormatted(),
            'eta_title' => $crawl->estimateFinishedAtTitle(),
            'queue_hint' => $queueHint,
        ]);
    }

    public function exportIndexExtraUrls(Request $request, int $id)
    {
        $crawl = $this->ownedCrawl($id, true, true);
        $deep = is_array($crawl->progress_json['serp_index']['deep'] ?? null)
            ? $crawl->progress_json['serp_index']['deep']
            : [];
        $rawUrls = [];
        foreach ((array) ($deep['extra_urls'] ?? []) as $url) {
            $url = trim((string) $url);
            if ($url !== '') {
                $rawUrls[] = $url;
            }
        }
        $rows = (new SiteAuditSerpIndexProbe())->enrichExtraUrls($crawl, $rawUrls);
        $format = strtolower((string) $request->input('format', 'txt'));
        if (! in_array($format, ['txt', 'csv'], true)) {
            $format = 'txt';
        }
        $domain = optional($crawl->project)->domain ?: 'site';
        $safeDomain = preg_replace('/[^a-z0-9.\-]+/i', '-', $domain) ?: 'site';
        $filename = 'site-audit-' . $crawl->id . '-index-extra-' . $safeDomain . '.' . $format;

        $reasonLabel = static function (string $reason): string {
            $map = [
                'robots' => 'robots.txt',
                'noindex' => 'noindex',
                'redirect' => 'редирект',
                'non_200' => 'не 200',
                'not_fetched' => 'не в обходе',
                'other' => 'другое',
            ];

            return $map[$reason] ?? $reason;
        };
        $robotsLabel = static function (string $robots): string {
            if ($robots === 'allow') {
                return 'разрешён';
            }
            if ($robots === 'deny') {
                return 'запрещён';
            }

            return 'н/д';
        };

        if ($format === 'csv') {
            return response()->streamDownload(function () use ($rows, $reasonLabel, $robotsLabel) {
                $out = fopen('php://output', 'w');
                if ($out === false) {
                    return;
                }
                fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));
                fputcsv($out, ['url', 'in_crawl', 'http', 'robots', 'reason'], ';');
                foreach ($rows as $row) {
                    fputcsv($out, [
                        $row['url'],
                        ! empty($row['in_crawl']) ? 'yes' : 'no',
                        $row['status'] !== null ? (string) $row['status'] : '',
                        $robotsLabel((string) ($row['robots'] ?? 'unknown')),
                        $reasonLabel((string) ($row['reason'] ?? '')),
                    ], ';');
                }
                fclose($out);
            }, $filename, [
                'Content-Type' => 'text/csv; charset=UTF-8',
            ]);
        }

        $lines = [];
        foreach ($rows as $row) {
            $lines[] = $row['url']
                . "\t" . (! empty($row['in_crawl']) ? 'в_обходе' : 'не_в_обходе')
                . "\t" . ($row['status'] !== null ? (string) $row['status'] : '—')
                . "\t" . $robotsLabel((string) ($row['robots'] ?? 'unknown'))
                . "\t" . $reasonLabel((string) ($row['reason'] ?? ''));
        }
        $body = $lines === [] ? '' : (implode("\n", $lines) . "\n");

        return response($body, 200, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
        ]);
    }

    public function exportReportCsv(Request $request, int $id, string $code): StreamedResponse
    {
        $crawl = $this->ownedCrawl($id);
        $crawl->loadMissing('project');
        $meta = config('site_audit.findings.' . $code, []);
        if (! $meta) {
            abort(404);
        }
        $meta = app(SiteAuditFindingCopyResolver::class)->resolveMeta(
            SiteAuditFindingCopyResolver::ownerUserId($crawl),
            $code,
            $meta
        );
        $filename = 'site-audit-' . $crawl->id . '-' . $code . '.csv';
        $filterValues = SiteAuditReportFilter::valuesFromRequest($request, $code, (int) $crawl->id);

        if (SiteAuditInventory::isInventorySource($meta['source'] ?? null)) {
            $source = (string) $meta['source'];
            [$invSort, $invDir] = \App\Services\SiteAudit\SiteAuditCrawlPagesColumns::normalizeSort(
                $request->input('sort'),
                $request->input('dir')
            );
            if ($source === SiteAuditInventory::SOURCE_IMAGES) {
                [$invSort, $invDir] = \App\Services\SiteAudit\SiteAuditCrawlImagesColumns::normalizeSort(
                    $request->input('sort'),
                    $request->input('dir')
                );
            }

            return response()->streamDownload(function () use ($crawl, $filterValues, $source, $invSort, $invDir) {
                $out = fopen('php://output', 'w');
                fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));
                $useBatch = $source === SiteAuditInventory::SOURCE_PAGES && ! empty($filterValues['batch']);
                if ($source === SiteAuditInventory::SOURCE_IMAGES) {
                    fputcsv($out, [
                        'img_src', 'page_url', 'status', 'ok', 'size_bytes', 'width', 'height',
                        'ext', 'https', 'external', 'alt', 'has_alt', 'loading', 'content_type', 'url_len', 'file',
                    ], ';');
                } elseif ($source === SiteAuditInventory::SOURCE_CANONICAL) {
                    fputcsv($out, ['url', 'canonical'], ';');
                } else {
                    $headers = [
                        'url', 'status', 'title', 'description', 'h1', 'h1_count', 'h2_count',
                        'word_count', 'internal_links', 'external_links', 'img_count',
                        'canonical', 'noindex', 'click_depth', 'size_bytes',
                    ];
                    if ($useBatch) {
                        array_unshift($headers, 'batch_status', 'batch_query');
                    }
                    fputcsv($out, $headers, ';');
                }

                $page = 1;
                $perPage = 200;
                do {
                    if ($useBatch) {
                        [$total, $rows] = SiteAuditBatchUrlLookup::paginate(
                            $crawl,
                            (string) $filterValues['batch'],
                            $page,
                            $perPage,
                            $invSort,
                            $invDir
                        );
                    } else {
                        [$total, $rows] = SiteAuditInventory::paginate(
                            $crawl,
                            $source,
                            $page,
                            $perPage,
                            $filterValues,
                            $invSort,
                            $invDir
                        );
                    }
                    foreach ($rows as $row) {
                        $m = is_array($row->meta_json ?? null) ? $row->meta_json : [];
                        if ($source === SiteAuditInventory::SOURCE_IMAGES) {
                            fputcsv($out, [
                                $row->url,
                                $m['page_url'] ?? '',
                                $m['status'] ?? '',
                                isset($m['ok']) ? ($m['ok'] ? 1 : 0) : '',
                                $m['size_bytes'] ?? '',
                                $m['width'] ?? '',
                                $m['height'] ?? '',
                                $m['ext'] ?? '',
                                ! empty($m['https']) ? 1 : 0,
                                ! empty($m['external']) ? 1 : 0,
                                $m['alt'] ?? '',
                                isset($m['has_alt']) ? ($m['has_alt'] ? 1 : 0) : '',
                                $m['loading'] ?? '',
                                $m['content_type'] ?? '',
                                $m['url_len'] ?? '',
                                $m['file'] ?? '',
                            ], ';');
                        } elseif ($source === SiteAuditInventory::SOURCE_CANONICAL) {
                            fputcsv($out, [$row->url, $m['canonical'] ?? ''], ';');
                        } else {
                            $line = [
                                $row->url,
                                $m['status_code'] ?? '',
                                $m['title'] ?? '',
                                $m['description'] ?? '',
                                $m['h1'] ?? '',
                                $m['h1_count'] ?? '',
                                $m['h2_count'] ?? '',
                                $m['word_count'] ?? '',
                                $m['out_links'] ?? '',
                                $m['ext_links'] ?? '',
                                $m['img_count'] ?? '',
                                $m['canonical'] ?? '',
                                ! empty($m['noindex']) ? 1 : 0,
                                $m['click_depth'] ?? '',
                                $m['size_bytes'] ?? '',
                            ];
                            if ($useBatch) {
                                array_unshift(
                                    $line,
                                    $m['batch_status'] ?? '',
                                    $m['batch_query'] ?? ''
                                );
                            }
                            fputcsv($out, $line, ';');
                        }
                    }
                    $page++;
                } while (($page - 1) * $perPage < $total);

                fclose($out);
            }, $filename, [
                'Content-Type' => 'text/csv; charset=UTF-8',
            ]);
        }

        $codes = $this->reportCodes($code, $meta);
        $includeIgnored = in_array((string) $request->input('ignored', ''), ['1', 'true', 'yes'], true);
        $includeFixed = in_array((string) $request->input('fixed', ''), ['1', 'true', 'yes'], true);
        $projectId = (int) $crawl->project_id;

        return response()->streamDownload(function () use ($crawl, $codes, $filterValues, $includeIgnored, $includeFixed, $projectId, $code) {
            $out = fopen('php://output', 'w');
            fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));
            fputcsv($out, \App\Services\SiteAudit\SiteAuditFindingExportRows::HEADINGS, ';');

            $query = SiteAuditFinding::query()
                ->where('crawl_id', $crawl->id)
                ->whereIn('code', $codes)
                ->orderBy('url')
                ->orderBy('code')
                ->orderBy('id');
            SiteAuditReportFilter::applyToFindings($query, $crawl->id, $filterValues);
            if (! $includeIgnored) {
                (new SiteAuditIgnoreService())->excludeIgnored($query, $projectId);
            }
            if (! $includeFixed) {
                (new SiteAuditFindingNoteService())->excludeFixed($query, $projectId);
            }
            // $code from outer scope — filter entity junk for ngram spam reports
            $this->excludeEntityJunkNgramFindings($query, $code);
            $query->chunk(200, function ($rows) use ($out) {
                foreach ($rows as $row) {
                    foreach (\App\Services\SiteAudit\SiteAuditFindingExportRows::rowsForFinding($row) as $line) {
                        fputcsv($out, $line, ';');
                    }
                }
            });

            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    public function exportReportXlsx(Request $request, int $id, string $code)
    {
        $crawl = $this->ownedCrawl($id);
        $crawl->loadMissing('project');
        $meta = config('site_audit.findings.' . $code, []);
        if (! $meta) {
            abort(404);
        }
        $meta = app(SiteAuditFindingCopyResolver::class)->resolveMeta(
            SiteAuditFindingCopyResolver::ownerUserId($crawl),
            $code,
            $meta
        );

        $filename = 'site-audit-' . $crawl->id . '-' . $code . '.xlsx';
        $title = (string) ($meta['title'] ?? $code);
        $filterValues = SiteAuditReportFilter::valuesFromRequest($request, $code, (int) $crawl->id);

        if (SiteAuditInventory::isInventorySource($meta['source'] ?? null)) {
            [$invSort, $invDir] = \App\Services\SiteAudit\SiteAuditCrawlPagesColumns::normalizeSort(
                $request->input('sort'),
                $request->input('dir')
            );
            if ((string) $meta['source'] === SiteAuditInventory::SOURCE_IMAGES) {
                [$invSort, $invDir] = \App\Services\SiteAudit\SiteAuditCrawlImagesColumns::normalizeSort(
                    $request->input('sort'),
                    $request->input('dir')
                );
            }

            return Excel::download(
                new \App\Exports\SiteAuditInventorySheet(
                    $crawl->id,
                    (string) $meta['source'],
                    $filterValues,
                    $title,
                    $invSort,
                    $invDir
                ),
                $filename
            );
        }

        $codes = $this->reportCodes($code, $meta);
        $includeIgnored = in_array((string) $request->input('ignored', ''), ['1', 'true', 'yes'], true);
        $includeFixed = in_array((string) $request->input('fixed', ''), ['1', 'true', 'yes'], true);

        return \App\Services\SiteAudit\SiteAuditStreamXlsx::download($filename, [[
            'title' => $title,
            'headings' => \App\Services\SiteAudit\SiteAuditFindingExportRows::HEADINGS,
            'rows' => \App\Services\SiteAudit\SiteAuditFindingExportRows::streamForCrawl(
                (int) $crawl->id,
                $codes,
                $filterValues,
                $includeIgnored,
                $includeFixed
            ),
        ]]);
    }

    public function exportCrawlXlsx(int $id)
    {
        $crawl = $this->ownedCrawl($id);
        $sheets = [[
            'title' => 'Сводка',
            'headings' => [],
            'rows' => \App\Exports\SiteAuditSummarySheet::rowsForCrawl($crawl),
        ]];

        $counts = is_array($crawl->counts_json) ? $crawl->counts_json : [];
        $hasFindings = (bool) array_filter($counts, static function ($c, $code) {
            return (int) $c > 0 && $code !== 'pages_with_canonical';
        }, ARRAY_FILTER_USE_BOTH);
        if ($hasFindings) {
            $sheets[] = [
                'title' => 'Все находки',
                'headings' => \App\Services\SiteAudit\SiteAuditFindingExportRows::HEADINGS,
                'rows' => \App\Services\SiteAudit\SiteAuditFindingExportRows::streamForCrawl((int) $crawl->id),
            ];
        }
        if (! empty($counts['pages_with_canonical'])) {
            $sheets[] = [
                'title' => 'Canonical',
                'headings' => ['URL', 'Canonical'],
                'rows' => (static function () use ($crawl) {
                    $q = \App\SiteAuditPage::query()
                        ->where('crawl_id', $crawl->id)
                        ->whereNotNull('canonical')
                        ->where('canonical', '!=', '')
                        ->orderBy('id')
                        ->select(['url', 'canonical']);
                    foreach ($q->cursor() as $p) {
                        yield [$p->url, $p->canonical];
                    }
                })(),
            ];
        }

        return \App\Services\SiteAudit\SiteAuditStreamXlsx::download(
            'site-audit-' . $crawl->id . '-summary.xlsx',
            $sheets
        );
    }

    public function exportCrawlDocx(int $id)
    {
        $crawl = $this->ownedCrawl($id);
        $path = (new \App\Services\SiteAudit\SiteAuditDocxBuilder())->buildToTemp($crawl);

        return response()->download(
            $path,
            'site-audit-' . $crawl->id . '-summary.docx',
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document']
        )->deleteFileAfterSend(true);
    }

    public function showDiff(Request $request, int $id): View
    {
        $crawl = $this->ownedCrawl($id);
        $crawl->load('project');

        abort_unless($crawl->status === SiteAuditCrawl::STATUS_DONE, 404);

        $withId = (int) $request->input('with', 0);
        $candidates = SiteAuditCrawl::query()
            ->where('project_id', $crawl->project_id)
            ->where('status', SiteAuditCrawl::STATUS_DONE)
            ->where('id', '!=', $crawl->id)
            ->orderByDesc('id')
            ->limit(20)
            ->get(['id', 'pages_total', 'finished_at', 'created_at', 'buckets_json']);

        abort_unless($candidates->isNotEmpty(), 404, 'Нет другой завершённой проверки для сравнения');

        if ($withId < 1) {
            $baseline = $candidates->first();
        } else {
            $baseline = $candidates->firstWhere('id', $withId);
            abort_unless($baseline, 404);
        }

        // baseline = более старый по умолчанию; если выбрали новее текущего — всё равно diff current vs with
        $diff = (new \App\Services\SiteAudit\SiteAuditCrawlDiff())->compare($crawl, $baseline);

        return view('pages.site-audit-diff', [
            'crawl' => $crawl,
            'project' => $crawl->project,
            'baseline' => $baseline,
            'candidates' => $candidates,
            'diff' => $diff,
            'bucketLabels' => self::BUCKET_LABELS,
            'findingsCatalog' => $this->findingsCatalogForCrawl($crawl),
        ]);
    }

    public function ignoreFinding(Request $request, int $id)
    {
        if (DemoCabinet::isCurrentUser()) {
            return $this->ignoreJsonOrRedirect($request, 403, 'demo');
        }

        $crawl = $this->ownedCrawl($id);
        $findingId = (int) $request->input('finding_id', 0);
        $code = (string) $request->input('code', '');
        $scope = (string) $request->input('scope', 'url'); // url|code
        $note = $request->input('note');
        $note = is_string($note) ? mb_substr(trim($note), 0, 500) : null;

        $svc = new SiteAuditIgnoreService();
        $projectId = (int) $crawl->project_id;

        if ($scope === 'code') {
            if ($code === '' || ! config('site_audit.findings.' . $code)) {
                return $this->ignoreJsonOrRedirect($request, 422, 'bad_code');
            }
            $svc->ignore($projectId, (int) Auth::id(), $code, '', null, $note);
        } else {
            $finding = SiteAuditFinding::query()
                ->where('id', $findingId)
                ->where('crawl_id', $crawl->id)
                ->first();
            if (! $finding) {
                return $this->ignoreJsonOrRedirect($request, 404, 'not_found');
            }
            $svc->ignoreFinding($finding, $projectId, (int) Auth::id(), $note);
            $code = $finding->code;
        }

        if ($request->expectsJson()) {
            return response()->json(['ok' => true, 'code' => $code]);
        }

        $flash = $scope === 'code'
            ? 'Весь отчёт добавлен в игнор (для следующих проверок тоже)'
            : 'Находка добавлена в игнор (для следующих проверок тоже)';

        return $this->redirectAfterFindingAction(
            $request,
            (int) $crawl->id,
            $code,
            $flash
        );
    }

    public function recheckFinding(Request $request, int $id)
    {
        if (DemoCabinet::isCurrentUser()) {
            return redirect()->back()->with('error', 'В демо-кабинете перепроверка страницы недоступна.');
        }

        $crawl = $this->ownedCrawl($id);
        $crawl->load('project');
        $findingId = (int) $request->input('finding_id', 0);
        $finding = SiteAuditFinding::query()
            ->where('id', $findingId)
            ->where('crawl_id', $crawl->id)
            ->first();
        if (! $finding) {
            return redirect()->back()->with('error', 'Замечание не найдено.');
        }

        @set_time_limit(120);

        try {
            $result = (new SiteAuditPageRecheck())->recheck($crawl, $finding);
        } catch (\Throwable $e) {
            report($e);

            return $this->redirectAfterFindingAction(
                $request,
                (int) $crawl->id,
                (string) $finding->code,
                ''
            )->with('error', 'Не удалось перепроверить страницу. Попробуйте ещё раз.');
        }

        $message = (string) ($result['message'] ?? 'Готово');
        $level = (string) ($result['level'] ?? 'status');
        $redirect = $this->redirectAfterFindingAction(
            $request,
            (int) $crawl->id,
            (string) $finding->code,
            $level === 'status' ? $message : ''
        );
        if ($level === 'error' || empty($result['ok'])) {
            return $redirect->with('error', $message);
        }
        if ($level === 'warning') {
            return $redirect->with('warning', $message);
        }

        return $redirect;
    }

    public function restoreIgnore(Request $request, int $id)
    {
        if (DemoCabinet::isCurrentUser()) {
            return $this->ignoreJsonOrRedirect($request, 403, 'demo');
        }

        $crawl = $this->ownedCrawl($id);
        $findingId = (int) $request->input('finding_id', 0);
        $code = (string) $request->input('code', '');
        $scope = (string) $request->input('scope', 'url');
        $projectId = (int) $crawl->project_id;
        $svc = new SiteAuditIgnoreService();

        if ($scope === 'code') {
            if ($code === '') {
                return $this->ignoreJsonOrRedirect($request, 422, 'bad_code');
            }
            $svc->restore($projectId, $code, '');
        } elseif ($scope === 'pattern') {
            $groupHash = trim((string) $request->input('group_hash', ''));
            if ($code === '' || $groupHash === '') {
                return $this->ignoreJsonOrRedirect($request, 422, 'bad_pattern');
            }
            $svc->restorePattern($projectId, $code, $groupHash);
        } else {
            $finding = SiteAuditFinding::query()
                ->where('id', $findingId)
                ->where('crawl_id', $crawl->id)
                ->first();
            if (! $finding) {
                return $this->ignoreJsonOrRedirect($request, 404, 'not_found');
            }
            $svc->restoreFinding($finding, $projectId);
            $code = $finding->code;
        }

        if ($request->expectsJson()) {
            return response()->json(['ok' => true, 'code' => $code]);
        }

        $flash = $scope === 'code'
            ? 'Игнор всего отчёта снят'
            : 'Игнор снят';

        return $this->redirectAfterFindingAction(
            $request,
            (int) $crawl->id,
            $code,
            $flash,
            ['ignored' => 1]
        );
    }

    /**
     * Игнор всех находок с текущей страницы списка (пагинация)
     * или одного блока в режиме «По ошибкам» (group_hash).
     */
    public function bulkIgnoreFindings(Request $request, int $id)
    {
        if (DemoCabinet::isCurrentUser()) {
            return $this->ignoreJsonOrRedirect($request, 403, 'demo');
        }

        $crawl = $this->ownedCrawl($id);
        $svc = new SiteAuditIgnoreService();
        $projectId = (int) $crawl->project_id;
        $userId = (int) Auth::id();
        $code = trim((string) $request->input('code', ''));
        $groupHash = trim((string) $request->input('group_hash', ''));

        // Блок с общими finding (HTML/формы/ссылки): игнор паттерна, не всех ошибок страницы.
        if ($request->input('bulk_scope') === 'group'
            && $groupHash !== ''
            && $code !== ''
            && SiteAuditDuplicateGrouper::usesSharedFindings($code)
        ) {
            $label = trim((string) $request->input('group_label', ''));
            $svc->ignorePattern($projectId, $userId, $code, $groupHash, $label !== '' ? $label : null);

            if ($request->expectsJson()) {
                return response()->json(['ok' => true, 'code' => $code, 'count' => 1, 'scope' => 'pattern']);
            }

            return $this->redirectAfterFindingAction(
                $request,
                (int) $crawl->id,
                $code,
                'В игнор: блок «' . ($label !== '' ? \Illuminate\Support\Str::limit($label, 60) : 'паттерн') . '»'
            );
        }

        $ids = $this->bulkFindingIdsFromRequest($request);
        if ($ids === []) {
            return $this->ignoreJsonOrRedirect($request, 422, 'empty');
        }

        $findings = SiteAuditFinding::query()
            ->where('crawl_id', $crawl->id)
            ->whereIn('id', $ids)
            ->get();
        if ($findings->isEmpty()) {
            return $this->ignoreJsonOrRedirect($request, 404, 'not_found');
        }

        $n = 0;
        foreach ($findings as $finding) {
            $svc->ignoreFinding($finding, $projectId, $userId, null);
            $n++;
            if ($code === '') {
                $code = (string) $finding->code;
            }
        }

        if ($request->expectsJson()) {
            return response()->json(['ok' => true, 'code' => $code, 'count' => $n]);
        }

        return $this->redirectAfterFindingAction(
            $request,
            (int) $crawl->id,
            $code !== '' ? $code : (string) $request->input('code', ''),
            'В игнор: ' . number_format($n, 0, '', ' ')
                . ($request->input('bulk_scope') === 'group' ? ' в блоке' : ' на странице')
        );
    }

    /**
     * «Исправлено» для страницы списка или одного блока (group_hash).
     */
    public function bulkMarkFixedFindings(Request $request, int $id)
    {
        if (DemoCabinet::isCurrentUser()) {
            return $this->ignoreJsonOrRedirect($request, 403, 'demo');
        }

        $crawl = $this->ownedCrawl($id);
        $noteSvc = new SiteAuditFindingNoteService();
        $projectId = (int) $crawl->project_id;
        $userId = (int) Auth::id();
        $code = trim((string) $request->input('code', ''));
        $groupHash = trim((string) $request->input('group_hash', ''));

        if ($request->input('bulk_scope') === 'group'
            && $groupHash !== ''
            && $code !== ''
            && SiteAuditDuplicateGrouper::usesSharedFindings($code)
        ) {
            $label = trim((string) $request->input('group_label', ''));
            $noteSvc->markPatternFixed($projectId, $userId, $code, $groupHash, $label !== '' ? $label : null);

            if ($request->expectsJson()) {
                return response()->json(['ok' => true, 'code' => $code, 'count' => 1, 'scope' => 'pattern']);
            }

            return $this->redirectAfterFindingAction(
                $request,
                (int) $crawl->id,
                $code,
                'Исправлено: блок «' . ($label !== '' ? \Illuminate\Support\Str::limit($label, 60) : 'паттерн') . '»'
            );
        }

        $ids = $this->bulkFindingIdsFromRequest($request);
        if ($ids === []) {
            return $this->ignoreJsonOrRedirect($request, 422, 'empty');
        }

        $findings = SiteAuditFinding::query()
            ->where('crawl_id', $crawl->id)
            ->whereIn('id', $ids)
            ->get();
        if ($findings->isEmpty()) {
            return $this->ignoreJsonOrRedirect($request, 404, 'not_found');
        }

        $n = 0;
        foreach ($findings as $finding) {
            $urlHash = (string) ($finding->url_hash ?: '');
            $existingComment = null;
            if ($urlHash !== '') {
                $existing = SiteAuditFindingNote::query()
                    ->where('project_id', $projectId)
                    ->where('code', $finding->code)
                    ->where('url_hash', $urlHash)
                    ->first();
                if ($existing && is_string($existing->comment) && $existing->comment !== '') {
                    $existingComment = $existing->comment;
                }
            }
            $noteSvc->upsertForFinding(
                $finding,
                $projectId,
                $userId,
                SiteAuditFindingNote::STATUS_FIXED,
                $existingComment
            );
            $n++;
            if ($code === '') {
                $code = (string) $finding->code;
            }
        }

        if ($request->expectsJson()) {
            return response()->json(['ok' => true, 'code' => $code, 'count' => $n]);
        }

        return $this->redirectAfterFindingAction(
            $request,
            (int) $crawl->id,
            $code !== '' ? $code : (string) $request->input('code', ''),
            'Исправлено: ' . number_format($n, 0, '', ' ')
                . ($request->input('bulk_scope') === 'group' ? ' в блоке' : ' на странице')
        );
    }

    /**
     * @param  list<array>  $groups
     * @return list<array>
     */
    private function filterSharedFindingGroups(
        array $groups,
        SiteAuditIgnoreService $ignoreSvc,
        SiteAuditFindingNoteService $noteSvc,
        int $projectId,
        string $code,
        bool $showIgnored,
        bool $showFixed
    ): array {
        $patternIgnored = $ignoreSvc->patternHashesForCode($projectId, $code);
        $patternFixed = $noteSvc->fixedPatternHashesForCode($projectId, $code);
        if ($showIgnored) {
            return SiteAuditDuplicateGrouper::filterGroupsByPatternHashes($groups, [], $patternIgnored);
        }
        if ($showFixed) {
            return SiteAuditDuplicateGrouper::filterGroupsByPatternHashes($groups, [], $patternFixed);
        }
        $hide = $patternIgnored;
        foreach ($patternFixed as $h => $_) {
            $hide[$h] = true;
        }

        return SiteAuditDuplicateGrouper::filterGroupsByPatternHashes($groups, $hide, []);
    }

    /**
     * @return list<int>
     */
    private function bulkFindingIdsFromRequest(Request $request): array
    {
        $ids = [];
        $csv = trim((string) $request->input('finding_ids_csv', ''));
        if ($csv !== '') {
            foreach (preg_split('/\s*,\s*/', $csv) ?: [] as $v) {
                $id = (int) $v;
                if ($id > 0) {
                    $ids[$id] = $id;
                }
            }
        }
        $raw = $request->input('finding_ids', []);
        if (is_array($raw)) {
            foreach ($raw as $v) {
                $id = (int) $v;
                if ($id > 0) {
                    $ids[$id] = $id;
                }
            }
        }
        $ids = array_values($ids);

        // Группы (сквозные HTML-ошибки) могут быть на тысячи URL; страница списка — обычно ≤50.
        return array_slice($ids, 0, 10000);
    }

    public function saveFindingNote(Request $request, int $id)
    {
        if (DemoCabinet::isCurrentUser()) {
            return $this->ignoreJsonOrRedirect($request, 403, 'demo');
        }

        $crawl = $this->ownedCrawl($id);
        $findingId = (int) $request->input('finding_id', 0);
        $finding = SiteAuditFinding::query()
            ->where('id', $findingId)
            ->where('crawl_id', $crawl->id)
            ->first();
        if (! $finding) {
            return $this->ignoreJsonOrRedirect($request, 404, 'not_found');
        }

        $status = (string) $request->input('status', SiteAuditFindingNote::STATUS_OPEN);
        $comment = $request->input('comment');
        $comment = is_string($comment) ? $comment : null;

        (new SiteAuditFindingNoteService())->upsertForFinding(
            $finding,
            (int) $crawl->project_id,
            (int) Auth::id(),
            $status,
            $comment
        );

        if ($request->expectsJson()) {
            return response()->json(['ok' => true, 'code' => $finding->code, 'status' => $status]);
        }

        $msg = $status === SiteAuditFindingNote::STATUS_FIXED
            ? 'Помечено как исправлено'
            : 'Комментарий сохранён';

        return $this->redirectAfterFindingAction(
            $request,
            (int) $crawl->id,
            $finding->code,
            $msg
        );
    }

    public function clearFindingNote(Request $request, int $id)
    {
        if (DemoCabinet::isCurrentUser()) {
            return $this->ignoreJsonOrRedirect($request, 403, 'demo');
        }

        $crawl = $this->ownedCrawl($id);
        $findingId = (int) $request->input('finding_id', 0);
        $finding = SiteAuditFinding::query()
            ->where('id', $findingId)
            ->where('crawl_id', $crawl->id)
            ->first();
        if (! $finding) {
            return $this->ignoreJsonOrRedirect($request, 404, 'not_found');
        }

        (new SiteAuditFindingNoteService())->delete(
            (int) $crawl->project_id,
            $finding->code,
            (string) ($finding->url_hash ?: '')
        );

        if ($request->expectsJson()) {
            return response()->json(['ok' => true, 'code' => $finding->code]);
        }

        return $this->redirectAfterFindingAction(
            $request,
            (int) $crawl->id,
            $finding->code,
            'Статус/комментарий сброшен',
            ['fixed' => 1]
        );
    }

    public function clearPatternNote(Request $request, int $id)
    {
        if (DemoCabinet::isCurrentUser()) {
            return $this->ignoreJsonOrRedirect($request, 403, 'demo');
        }

        $crawl = $this->ownedCrawl($id);
        $code = trim((string) $request->input('code', ''));
        $groupHash = trim((string) $request->input('group_hash', ''));
        if ($code === '' || $groupHash === '') {
            return $this->ignoreJsonOrRedirect($request, 422, 'bad_pattern');
        }

        (new SiteAuditFindingNoteService())->clearPatternFixed(
            (int) $crawl->project_id,
            $code,
            $groupHash
        );

        if ($request->expectsJson()) {
            return response()->json(['ok' => true, 'code' => $code]);
        }

        return $this->redirectAfterFindingAction(
            $request,
            (int) $crawl->id,
            $code,
            'Блок снова открыт',
            ['fixed' => 1]
        );
    }

    /**
     * Вернуться на тот же отчёт с фильтрами (URL / ignored / fixed / sort…),
     * а не на «голый» report.show без query.
     *
     * @param  array<string,scalar>  $fallbackQuery
     */
    private function redirectAfterFindingAction(
        Request $request,
        int $crawlId,
        string $code,
        string $flash,
        array $fallbackQuery = []
    ) {
        $expectedPath = parse_url(
            route('pages.site-audit.report.show', [$crawlId, $code]),
            PHP_URL_PATH
        );
        $candidates = [
            (string) $request->input('return_url', ''),
            (string) $request->headers->get('referer', ''),
        ];
        foreach ($candidates as $candidate) {
            $candidate = trim($candidate);
            if ($candidate === '' || ! $this->isSafeReportReturnUrl($candidate, $expectedPath, $request)) {
                continue;
            }

            return redirect()->to($candidate)->with('status', $flash);
        }

        $url = route('pages.site-audit.report.show', [$crawlId, $code]);
        if ($fallbackQuery !== []) {
            $url .= '?' . http_build_query($fallbackQuery);
        }

        return redirect()->to($url)->with('status', $flash);
    }

    private function isSafeReportReturnUrl(string $url, $expectedPath, Request $request): bool
    {
        if (! is_string($expectedPath) || $expectedPath === '') {
            return false;
        }
        $parts = parse_url($url);
        if (! is_array($parts) || empty($parts['path'])) {
            return false;
        }
        if ((string) $parts['path'] !== (string) $expectedPath) {
            return false;
        }
        if (! empty($parts['host'])) {
            $host = strtolower((string) $parts['host']);
            $allowed = [
                strtolower((string) $request->getHost()),
            ];
            $appHost = parse_url((string) config('app.url'), PHP_URL_HOST);
            if (is_string($appHost) && $appHost !== '') {
                $allowed[] = strtolower($appHost);
            }
            if (! in_array($host, $allowed, true)) {
                return false;
            }
        }

        return true;
    }

    private function ignoreJsonOrRedirect(Request $request, int $status, string $error)
    {
        if ($request->expectsJson()) {
            return response()->json(['error' => $error], $status);
        }
        abort($status);
    }

    /**
     * Старые проверки: &amp;amp; → токен «amp» → ложный bigram/trigram spam.
     * Прячем из UI/CSV; новые краулы уже без этого (decodeHtmlText).
     */
    private function excludeEntityJunkNgramFindings($query, string $code): void
    {
        $field = null;
        if ($code === 'text_trigram_spam') {
            $field = 'trigram';
        } elseif ($code === 'text_bigram_spam') {
            $field = 'bigram';
        }
        if ($field === null) {
            return;
        }
        $junk = 'amp|nbsp|quot|apos|lt|gt|ndash|mdash|hellip|laquo|raquo';
        $pattern = '^(' . $junk . ')( (' . $junk . '))*$';
        $query->whereRaw(
            'LOWER(TRIM(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(meta_json, ?)), \'\'))) NOT REGEXP ?',
            ['$.' . $field, $pattern]
        );
    }

    private function ownedCrawl(int $id, bool $withProgress = true, bool $slimProgress = false): SiteAuditCrawl
    {
        $user = Auth::user();
        abort_unless($user, 401);

        $base = [
            'id', 'project_id', 'user_id', 'status',
            'pages_total', 'pages_fetched', 'pages_limit',
            'counts_json', 'buckets_json',
            'finished_at', 'created_at', 'started_at', 'error',
            'save_html',
            'share_token', 'share_enabled_at',
            'share_white_label', 'share_brand_name', 'share_brand_url', 'share_brand_logo',
        ];

        $query = SiteAuditCrawl::query()->where('id', $id);

        // Полный progress_json тянет landings/sitemap (100+ KB) — на remote DB это секунды.
        if ($withProgress && $slimProgress) {
            $cols = implode(', ', array_map(static function ($c) {
                return 'site_audit_crawls.' . $c;
            }, $base));

            $crawl = $query
                ->selectRaw("{$cols}, JSON_REMOVE(site_audit_crawls.progress_json, '\$.landings', '\$.sitemap', '\$.robots') as progress_json")
                ->firstOrFail();
        } elseif (! $withProgress) {
            $crawl = $query->firstOrFail($base);
        } else {
            $crawl = $query->firstOrFail();
        }

        $this->assertCrawlAccessible($crawl, (int) $user->id);

        return $crawl;
    }

    private function assertCrawlAccessible(SiteAuditCrawl $crawl, int $userId): void
    {
        if ((int) $crawl->user_id === $userId) {
            return;
        }

        // Админы модуля смотрят чужие отчёты из «Администрирование».
        if (User::isUserAdmin()) {
            return;
        }

        $project = $crawl->relationLoaded('project')
            ? $crawl->project
            : SiteAuditProject::query()->find($crawl->project_id);

        abort_unless($project && $project->isAccessibleBy($userId), 403);
    }

    /**
     * Для отчёта «нет в индексе»: подтянуть discovered_via / click_depth / title из site_audit_pages.
     *
     * @param  \Illuminate\Support\Collection  $rows
     * @return \Illuminate\Support\Collection
     */
    private function enrichIndexMismatchRows(int $crawlId, $rows)
    {
        $hashes = [];
        foreach ($rows as $row) {
            $h = (string) ($row->url_hash ?? '');
            if ($h !== '') {
                $hashes[$h] = true;
            }
        }
        if ($hashes === []) {
            return $rows;
        }

        $pages = SiteAuditPage::query()
            ->where('crawl_id', $crawlId)
            ->whereIn('url_hash', array_keys($hashes))
            ->get(['url_hash', 'discovered_via', 'discovered_from', 'click_depth', 'status_code', 'title']);
        $byHash = [];
        foreach ($pages as $p) {
            $byHash[(string) $p->url_hash] = $p;
        }

        return $rows->map(function ($row) use ($byHash) {
            $hash = (string) ($row->url_hash ?? '');
            $page = $byHash[$hash] ?? null;
            $meta = is_array($row->meta_json ?? null) ? $row->meta_json : [];
            if ($page) {
                $meta['page_via'] = (string) ($page->discovered_via ?? '');
                $meta['page_from'] = (string) ($page->discovered_from ?? '');
                $meta['page_depth'] = $page->click_depth !== null ? (int) $page->click_depth : null;
                $meta['page_status'] = $page->status_code !== null ? (int) $page->status_code : null;
                $meta['page_title'] = trim((string) ($page->title ?? ''));
            }
            $url = (string) ($row->url ?? '');
            $meta['has_query'] = strpos($url, '?') !== false;
            $path = parse_url($url, PHP_URL_PATH);
            $meta['path_section'] = self::indexMismatchPathSection(is_string($path) ? $path : '');
            $row->meta_json = $meta;

            return $row;
        });
    }

    /**
     * Подтянуть TITLE/Description/H1 и др. со страницы обхода для столбцов отчёта.
     *
     * @param  \Illuminate\Support\Collection  $rows
     * @return \Illuminate\Support\Collection
     */
    private function enrichFindingsPageColumns(int $crawlId, $rows)
    {
        if ($rows === null || (is_countable($rows) && count($rows) === 0)) {
            return $rows;
        }

        $hashes = [];
        foreach ($rows as $row) {
            $h = (string) ($row->url_hash ?? '');
            if ($h !== '') {
                $hashes[$h] = true;
            }
        }
        if ($hashes === []) {
            return $rows->map(function ($row) {
                $row->page_cols = [];

                return $row;
            });
        }

        $pages = SiteAuditPage::query()
            ->where('crawl_id', $crawlId)
            ->whereIn('url_hash', array_keys($hashes))
            ->get([
                'url_hash', 'status_code', 'final_url', 'content_type', 'size_bytes', 'charset',
                'title', 'description', 'keywords_meta', 'robots_meta', 'noindex', 'canonical',
                'h1', 'h1_count', 'h2_count', 'headings_json',
                'word_count', 'text_len', 'img_count', 'img_without_alt',
                'click_depth', 'discovered_via',
            ]);
        $byHash = [];
        foreach ($pages as $p) {
            $byHash[(string) $p->url_hash] = $p;
        }

        return $rows->map(function ($row) use ($byHash) {
            $page = $byHash[(string) ($row->url_hash ?? '')] ?? null;
            $row->page_cols = $page
                ? SiteAuditReportColumns::pageToCols($page)
                : [];

            // multiple_h1: старые finding без samples — подтянуть тексты H1 из headings_json страницы.
            if ($page && (string) ($row->code ?? '') === 'multiple_h1') {
                $meta = is_array($row->meta_json ?? null) ? $row->meta_json : [];
                $hasSamples = (! empty($meta['samples']) && is_array($meta['samples']))
                    || (! empty($meta['h1s']) && is_array($meta['h1s']));
                if (! $hasSamples) {
                    $headings = is_array($page->headings_json ?? null) ? $page->headings_json : [];
                    $samples = [];
                    if (! empty($headings['h1']) && is_array($headings['h1'])) {
                        foreach (array_slice($headings['h1'], 0, 8) as $t) {
                            $t = trim((string) $t);
                            if ($t !== '') {
                                $samples[] = mb_substr($t, 0, 160);
                            }
                        }
                    }
                    if ($samples === [] && trim((string) ($page->h1 ?? '')) !== '') {
                        // Хотя бы первый H1, если полный список ещё не сохраняли.
                        $samples[] = mb_substr(trim((string) $page->h1), 0, 160);
                    }
                    if ($samples !== []) {
                        $meta['samples'] = $samples;
                        if (! isset($meta['count']) || (int) $meta['count'] < count($samples)) {
                            $meta['count'] = max((int) ($page->h1_count ?? 0), count($samples));
                        }
                        $row->meta_json = $meta;
                    }
                }
            }

            // multiple_title_or_description: все TITLE/Description с страницы (не «первый + и ещё N»).
            if ($page && (string) ($row->code ?? '') === 'multiple_title_or_description') {
                $meta = is_array($row->meta_json ?? null) ? $row->meta_json : [];
                $titleCount = (int) ($meta['title_count'] ?? 0);
                $descCount = (int) ($meta['description_count'] ?? 0);
                $titles = (! empty($meta['titles']) && is_array($meta['titles'])) ? array_values($meta['titles']) : [];
                $descs = (! empty($meta['descriptions']) && is_array($meta['descriptions'])) ? array_values($meta['descriptions']) : [];
                $needTitles = $titleCount > 1 && count($titles) < $titleCount;
                $needDescs = $descCount > 1 && count($descs) < $descCount;
                $changed = false;

                if ($needTitles || $needDescs) {
                    $parsed = $this->parseMultipleMetaFromUrl((string) ($row->url ?? $page->url ?? ''));
                    if ($parsed !== null) {
                        if ($needTitles && ! empty($parsed['titles'])) {
                            $meta['titles'] = $parsed['titles'];
                            $meta['title_count'] = max($titleCount, (int) ($parsed['title_count'] ?? 0), count($parsed['titles']));
                            $changed = true;
                        }
                        if ($needDescs && ! empty($parsed['descriptions'])) {
                            $meta['descriptions'] = $parsed['descriptions'];
                            $meta['description_count'] = max($descCount, (int) ($parsed['description_count'] ?? 0), count($parsed['descriptions']));
                            $changed = true;
                        }
                    }
                }

                if ((empty($meta['titles']) || ! is_array($meta['titles'])) && trim((string) ($page->title ?? '')) !== '') {
                    $meta['titles'] = [mb_substr(trim((string) $page->title), 0, 300)];
                    $changed = true;
                }
                if ((empty($meta['descriptions']) || ! is_array($meta['descriptions'])) && trim((string) ($page->description ?? '')) !== '') {
                    $meta['descriptions'] = [mb_substr(trim((string) $page->description), 0, 400)];
                    $changed = true;
                }

                if ($changed) {
                    $row->meta_json = $meta;
                    $findingId = (int) ($row->id ?? 0);
                    if ($findingId > 0) {
                        try {
                            SiteAuditFinding::query()
                                ->where('crawl_id', $crawlId)
                                ->where('id', $findingId)
                                ->update([
                                    'meta_json' => json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                                ]);
                        } catch (\Throwable $e) {
                            // UI важнее персиста
                        }
                    }
                }
            }

            // multiple_canonical: все href из link rel=canonical (не только count / первый).
            if ($page && (string) ($row->code ?? '') === 'multiple_canonical') {
                $meta = is_array($row->meta_json ?? null) ? $row->meta_json : [];
                $count = (int) ($meta['count'] ?? 0);
                $canonicals = (! empty($meta['canonicals']) && is_array($meta['canonicals']))
                    ? array_values($meta['canonicals'])
                    : [];
                $need = $count > 1 && count($canonicals) < $count;
                if ($need || ($count > 1 && $canonicals === [])) {
                    $parsed = $this->parseMultipleCanonicalsFromUrl((string) ($row->url ?? $page->url ?? ''));
                    if ($parsed !== null && ! empty($parsed['canonicals'])) {
                        $meta['canonicals'] = $parsed['canonicals'];
                        $meta['count'] = max($count, (int) ($parsed['count'] ?? 0), count($parsed['canonicals']));
                        if (trim((string) ($meta['canonical'] ?? '')) === '' && ! empty($parsed['canonicals'][0])) {
                            $meta['canonical'] = $parsed['canonicals'][0];
                        }
                        $row->meta_json = $meta;
                        $findingId = (int) ($row->id ?? 0);
                        if ($findingId > 0) {
                            try {
                                SiteAuditFinding::query()
                                    ->where('crawl_id', $crawlId)
                                    ->where('id', $findingId)
                                    ->update([
                                        'meta_json' => json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                                    ]);
                            } catch (\Throwable $e) {
                                // UI важнее персиста
                            }
                        }
                    }
                }
            }

            // Дубли TITLE/Description: цитата всегда с страницы обхода (не из чужой/демо meta).
            $dupCode = (string) ($row->code ?? '');
            if ($page && in_array($dupCode, ['duplicate_title', 'duplicate_description'], true)) {
                $meta = is_array($row->meta_json ?? null) ? $row->meta_json : [];
                if ($dupCode === 'duplicate_title') {
                    $pageTitle = trim((string) ($page->title ?? ''));
                    if ($pageTitle !== '') {
                        $meta['title'] = $pageTitle;
                        $meta['label'] = $pageTitle;
                        $row->meta_json = $meta;
                    }
                } else {
                    $pageDesc = trim((string) ($page->description ?? ''));
                    if ($pageDesc !== '') {
                        $meta['description'] = $pageDesc;
                        $meta['label'] = $pageDesc;
                        $row->meta_json = $meta;
                    }
                }
            }

            return $row;
        });
    }

    /**
     * Дозапрос HTML, когда в finding нет полного списка rel=canonical.
     *
     * @return array{canonicals:list<string>,count:int}|null
     */
    private function parseMultipleCanonicalsFromUrl(string $url): ?array
    {
        $url = trim($url);
        if ($url === '' || ! preg_match('#^https?://#i', $url)) {
            return null;
        }

        try {
            $fetcher = new \App\Services\SiteAudit\SiteAuditFetcher();
            $result = $fetcher->fetch($url);
            $body = (string) ($result['body'] ?? '');
            if ($body === '' && ! empty($result['body_path']) && is_readable((string) $result['body_path'])) {
                $body = (string) file_get_contents((string) $result['body_path']);
            }
            \App\Services\SiteAudit\SiteAuditBodyTemp::release($result['body_path'] ?? null);
            if ($body === '') {
                return null;
            }
            $parsed = (new \App\Services\SiteAudit\SiteAuditHtmlParser())->parse($body, (string) ($result['final_url'] ?? $url));
            $canonicals = [];
            foreach (($parsed['canonicals'] ?? []) as $c) {
                $c = trim((string) $c);
                if ($c !== '') {
                    $canonicals[] = mb_substr($c, 0, 500);
                }
            }
            if ($canonicals === []) {
                return null;
            }

            return [
                'canonicals' => $canonicals,
                'count' => max((int) ($parsed['canonical_count'] ?? 0), count($canonicals)),
            ];
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Дозапрос HTML, когда в finding нет полного списка TITLE/Description.
     *
     * @return array{titles?:list<string>,descriptions?:list<string>,title_count?:int,description_count?:int}|null
     */
    private function parseMultipleMetaFromUrl(string $url): ?array
    {
        $url = trim($url);
        if ($url === '' || ! preg_match('#^https?://#i', $url)) {
            return null;
        }

        try {
            $fetcher = new \App\Services\SiteAudit\SiteAuditFetcher();
            $result = $fetcher->fetch($url);
            $body = (string) ($result['body'] ?? '');
            if ($body === '' && ! empty($result['body_path']) && is_readable((string) $result['body_path'])) {
                $body = (string) file_get_contents((string) $result['body_path']);
            }
            \App\Services\SiteAudit\SiteAuditBodyTemp::release($result['body_path'] ?? null);
            if ($body === '') {
                return null;
            }
            $parsed = (new \App\Services\SiteAudit\SiteAuditHtmlParser())->parse($body, (string) ($result['final_url'] ?? $url));
            $titles = [];
            foreach (($parsed['titles'] ?? []) as $t) {
                $t = trim((string) $t);
                if ($t !== '') {
                    $titles[] = mb_substr($t, 0, 300);
                }
            }
            $descs = [];
            foreach (($parsed['descriptions'] ?? []) as $d) {
                $d = trim((string) $d);
                if ($d !== '') {
                    $descs[] = mb_substr($d, 0, 400);
                }
            }

            return [
                'titles' => $titles,
                'descriptions' => $descs,
                'title_count' => (int) ($parsed['title_count'] ?? count($titles)),
                'description_count' => (int) ($parsed['description_count'] ?? count($descs)),
            ];
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Старые findings без title/description в meta — подтянуть текст со страницы обхода.
     *
     * @param  \Illuminate\Support\Collection  $rows
     * @return \Illuminate\Support\Collection
     */
    private function enrichMetaLengthTexts(int $crawlId, string $code, $rows)
    {
        $field = strpos($code, 'description_') === 0 ? 'description' : 'title';
        $need = [];
        foreach ($rows as $row) {
            $meta = is_array($row->meta_json ?? null) ? $row->meta_json : [];
            if (trim((string) ($meta[$field] ?? '')) !== '') {
                continue;
            }
            $h = (string) ($row->url_hash ?? '');
            if ($h !== '') {
                $need[$h] = true;
            }
        }
        if ($need === []) {
            return $rows;
        }

        $pages = SiteAuditPage::query()
            ->where('crawl_id', $crawlId)
            ->whereIn('url_hash', array_keys($need))
            ->get(['url_hash', 'title', 'description']);
        $byHash = [];
        foreach ($pages as $p) {
            $byHash[(string) $p->url_hash] = $p;
        }

        return $rows->map(function ($row) use ($byHash, $field) {
            $meta = is_array($row->meta_json ?? null) ? $row->meta_json : [];
            if (trim((string) ($meta[$field] ?? '')) !== '') {
                return $row;
            }
            $page = $byHash[(string) ($row->url_hash ?? '')] ?? null;
            if (! $page) {
                return $row;
            }
            $text = trim((string) ($page->{$field} ?? ''));
            if ($text === '') {
                return $row;
            }
            $meta[$field] = $text;
            if (! isset($meta['length'])) {
                $meta['length'] = mb_strlen($text);
            }
            $row->meta_json = $meta;

            return $row;
        });
    }

    private static function indexMismatchPathSection(string $path): string
    {
        $path = trim($path);
        if ($path === '' || $path === '/') {
            return 'главная';
        }
        $parts = array_values(array_filter(explode('/', $path), static function ($p) {
            return $p !== '';
        }));
        if ($parts === []) {
            return 'главная';
        }
        $first = rawurldecode((string) $parts[0]);
        $first = mb_substr($first, 0, 32);

        return $first !== '' ? $first : 'прочее';
    }

    /**
     * Число слов + общие токены для similar_pages (старые findings / без token_top).
     *
     * @param  \Illuminate\Support\Collection  $rows
     * @return \Illuminate\Support\Collection
     */
    private function enrichSimilarPagesWordCounts(int $crawlId, $rows)
    {
        $needHashes = [];
        $needUrls = [];
        foreach ($rows as $row) {
            $meta = is_array($row->meta_json ?? null) ? $row->meta_json : [];
            $words = (int) ($meta['word_count'] ?? 0);
            $simWords = (int) ($meta['similar_word_count'] ?? 0);
            $hasShared = ! empty($meta['shared_words']) && is_array($meta['shared_words']);
            $hash = (string) ($row->url_hash ?? '');
            $simUrl = trim((string) ($meta['similar_url'] ?? ''));
            if ($hash !== '' && ($words <= 0 || ! $hasShared)) {
                $needHashes[$hash] = true;
            }
            if ($simUrl !== '' && ($simWords <= 0 || ! $hasShared)) {
                $needUrls[$simUrl] = true;
            }
        }
        if ($needHashes === [] && $needUrls === []) {
            return $rows;
        }

        $cols = [
            'url_hash', 'url', 'word_count', 'title', 'h1', 'description',
            'top_word', 'top_bigram', 'top_trigram',
        ];
        if (\Illuminate\Support\Facades\Schema::hasColumn('site_audit_pages', 'token_top_json')) {
            $cols[] = 'token_top_json';
        }

        $byHash = [];
        $byUrl = [];
        if ($needHashes !== []) {
            foreach (SiteAuditPage::query()
                ->where('crawl_id', $crawlId)
                ->whereIn('url_hash', array_keys($needHashes))
                ->get($cols) as $page) {
                $byHash[(string) $page->url_hash] = $page;
                $byUrl[(string) $page->url] = $page;
            }
        }
        if ($needUrls !== []) {
            $missing = array_diff_key($needUrls, $byUrl);
            if ($missing !== []) {
                foreach (SiteAuditPage::query()
                    ->where('crawl_id', $crawlId)
                    ->whereIn('url', array_keys($missing))
                    ->get($cols) as $page) {
                    $byUrl[(string) $page->url] = $page;
                }
            }
        }

        return $rows->map(function ($row) use ($byHash, $byUrl) {
            $meta = is_array($row->meta_json ?? null) ? $row->meta_json : [];
            $changed = false;
            $pageA = $byHash[(string) ($row->url_hash ?? '')] ?? null;
            $simUrl = trim((string) ($meta['similar_url'] ?? ''));
            $pageB = $simUrl !== '' ? ($byUrl[$simUrl] ?? null) : null;

            if ((int) ($meta['word_count'] ?? 0) <= 0 && $pageA) {
                $meta['word_count'] = (int) ($pageA->word_count ?? 0);
                $changed = true;
            }
            if ((int) ($meta['similar_word_count'] ?? 0) <= 0 && $pageB) {
                $meta['similar_word_count'] = (int) ($pageB->word_count ?? 0);
                $changed = true;
            }
            if ((empty($meta['shared_words']) || ! is_array($meta['shared_words'])) && $pageA && $pageB) {
                $tokensA = $this->similarPageTokenBag($pageA);
                $tokensB = $this->similarPageTokenBag($pageB);
                $shared = \App\Services\SiteAudit\SiteAuditTextMetrics::sharedTokenList($tokensA, $tokensB, 24);
                $chrome = [];
                foreach (\App\Services\SiteAudit\SiteAuditTitleChrome::fillerTokens() as $t) {
                    $chrome[$t] = true;
                }
                $domain = (string) optional(
                    \App\SiteAuditCrawl::query()->with('project:id,domain')->find($crawlId)
                )->project->domain;
                foreach (\App\Services\SiteAudit\SiteAuditTitleChrome::domainBrandTokens($domain) as $t) {
                    $chrome[$t] = true;
                }
                foreach ([$pageA->title ?? '', $pageB->title ?? ''] as $pairTitle) {
                    foreach (\App\Services\SiteAudit\SiteAuditTitleChrome::tokensFromTitle((string) $pairTitle) as $tw) {
                        $chrome[$tw] = true;
                    }
                }
                $shared = \App\Services\SiteAudit\SiteAuditTitleChrome::withoutChrome($shared, $chrome);
                if ($shared !== []) {
                    $meta['shared_words'] = $shared;
                    $meta['shared_source'] = (! empty($pageA->token_top_json) && ! empty($pageB->token_top_json))
                        ? 'body'
                        : 'meta';
                    $changed = true;
                }
            }
            if ($changed) {
                $row->meta_json = $meta;
            }

            return $row;
        });
    }

    /**
     * @param  \App\SiteAuditPage  $page
     * @return list<string>
     */
    private function similarPageTokenBag($page): array
    {
        $raw = $page->token_top_json ?? null;
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            $raw = is_array($decoded) ? $decoded : null;
        }
        if (is_array($raw) && $raw !== []) {
            $out = [];
            foreach ($raw as $item) {
                if (is_string($item) && trim($item) !== '') {
                    $out[] = mb_strtolower(trim($item));
                }
            }
            if ($out !== []) {
                return array_values(array_unique($out));
            }
        }

        return \App\Services\SiteAudit\SiteAuditTextMetrics::weakTokenBagFromPage($page);
    }

    /**
     * Подтянуть samples img без alt из img_srcs_json (старые findings без сэмплов).
     *
     * @param  \Illuminate\Support\Collection  $rows
     * @return \Illuminate\Support\Collection
     */
    private function enrichImagesWithoutAltRows(int $crawlId, $rows)
    {
        $needHashes = [];
        foreach ($rows as $row) {
            $meta = is_array($row->meta_json ?? null) ? $row->meta_json : [];
            $samples = is_array($meta['samples'] ?? null) ? $meta['samples'] : [];
            if ($samples !== []) {
                continue;
            }
            $hash = (string) ($row->url_hash ?? '');
            if ($hash !== '') {
                $needHashes[$hash] = true;
            }
        }
        if ($needHashes === []) {
            return $rows;
        }

        $pages = SiteAuditPage::query()
            ->where('crawl_id', $crawlId)
            ->whereIn('url_hash', array_keys($needHashes))
            ->get(['url_hash', 'img_srcs_json']);
        $byHash = [];
        foreach ($pages as $page) {
            $byHash[(string) $page->url_hash] = $page;
        }

        return $rows->map(function ($row) use ($byHash) {
            $meta = is_array($row->meta_json ?? null) ? $row->meta_json : [];
            $samples = is_array($meta['samples'] ?? null) ? $meta['samples'] : [];
            if ($samples !== []) {
                return $row;
            }
            $hash = (string) ($row->url_hash ?? '');
            $page = $byHash[$hash] ?? null;
            if ($page === null) {
                return $row;
            }
            $missing = [];
            foreach (\App\Services\SiteAudit\SiteAuditImageItem::normalizeList($page->img_srcs_json) as $item) {
                if (($item['has_alt'] ?? null) !== false) {
                    continue;
                }
                $missing[] = [
                    'src' => $item['src'],
                    'url' => $item['src'],
                    'width' => $item['width'] ?? null,
                    'height' => $item['height'] ?? null,
                    'loading' => $item['loading'] ?? null,
                ];
                if (count($missing) >= 15) {
                    break;
                }
            }
            if ($missing === []) {
                return $row;
            }
            $meta['samples'] = $missing;
            if (! isset($meta['count'])) {
                $meta['count'] = (int) ($meta['img_without_alt'] ?? count($missing));
            }
            $row->meta_json = $meta;

            return $row;
        });
    }

    /**
     * Старые deep_pages без meta.path — досчитываем путь BFS на лету для текущей страницы отчёта.
     *
     * @param  \Illuminate\Support\Collection  $rows
     * @return \Illuminate\Support\Collection
     */
    private function enrichDeepPagesPaths(int $crawlId, $rows)
    {
        $need = false;
        foreach ($rows as $row) {
            $meta = is_array($row->meta_json ?? null) ? $row->meta_json : [];
            if (empty($meta['path']) || ! is_array($meta['path'])) {
                $need = true;
                break;
            }
        }
        if (! $need) {
            return $rows;
        }

        $pathByUrl = SiteAuditClickDepth::compute($crawlId)['path_by_url'] ?? [];
        if ($pathByUrl === []) {
            return $rows;
        }

        return $rows->map(function ($row) use ($pathByUrl) {
            $meta = is_array($row->meta_json ?? null) ? $row->meta_json : [];
            if (! empty($meta['path']) && is_array($meta['path'])) {
                return $row;
            }
            $url = (string) ($row->url ?? '');
            if ($url !== '' && ! empty($pathByUrl[$url]) && is_array($pathByUrl[$url])) {
                $meta['path'] = array_values($pathByUrl[$url]);
                $row->meta_json = $meta;
            }

            return $row;
        });
    }

    private function assertCrawlOwner(SiteAuditCrawl $crawl): void
    {
        $user = Auth::user();
        abort_unless($user, 401);

        if ((int) $crawl->user_id === (int) $user->id) {
            return;
        }

        $project = $crawl->relationLoaded('project')
            ? $crawl->project
            : SiteAuditProject::query()->find($crawl->project_id);

        abort_unless($project && $project->canManageBy((int) $user->id), 403);
    }

    /**
     * @param array $meta
     * @return string[]
     */
    private function reportCodes(string $code, array $meta): array
    {
        if (! empty($meta['virtual']) && ! empty($meta['codes']) && is_array($meta['codes'])) {
            return array_values($meta['codes']);
        }

        return [$code];
    }

    /**
     * @param array|object $counts
     * @param string|null $group tech|seo|null(=all)
     */
    /**
     * @return array<string, array<string, mixed>>
     */
    private function findingsCatalogForUser(int $userId): array
    {
        return app(SiteAuditFindingCopyResolver::class)->mergeCatalog(
            config('site_audit.findings', []),
            $userId
        );
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function findingsCatalogForCrawl(SiteAuditCrawl $crawl): array
    {
        return $this->findingsCatalogForUser(SiteAuditFindingCopyResolver::ownerUserId($crawl));
    }

    private function buildReportTree($counts, ?string $group = null, ?SiteAuditCrawl $crawl = null): array
    {
        $counts = (array) $counts;
        $catalog = $crawl
            ? $this->findingsCatalogForCrawl($crawl)
            : config('site_audit.findings', []);
        $seoCodes = config('site_audit.seo_codes', []);
        $bySeverity = [
            'critical' => [],
            'other' => [],
            'important' => [],
            'warning' => [],
            'info' => [],
        ];

        foreach ($catalog as $code => $meta) {
            $phase = $meta['phase'] ?? '';
            // Волна 5: в меню все фазы A–D (раньше только A/B — C/D-находки пропадали из дерева и корзин UI).
            if (! in_array($phase, ['A', 'B', 'C', 'D'], true)) {
                continue;
            }
            if (! empty($meta['hidden'])) {
                continue;
            }

            $itemGroup = $meta['group'] ?? (in_array($code, $seoCodes, true) ? 'seo' : 'tech');
            if ($group !== null && $itemGroup !== $group) {
                continue;
            }

            $severity = $meta['severity'] ?? 'info';
            if (! isset($bySeverity[$severity])) {
                $severity = 'info';
            }

            $isExternal = ! empty($meta['external']);
            if ($isExternal) {
                $count = 0;
            } elseif (! empty($meta['virtual']) && ! empty($meta['codes']) && is_array($meta['codes'])) {
                $count = 0;
                foreach ($meta['codes'] as $c) {
                    $count += (int) ($counts[$c] ?? 0);
                }
            } elseif (($meta['source'] ?? '') === 'pages_canonical') {
                $count = (int) ($counts['pages_with_canonical'] ?? 0);
            } else {
                $count = (int) ($counts[$code] ?? 0);
            }

            $href = null;
            if ($isExternal && ! empty($meta['route'])) {
                try {
                    $href = route($meta['route'], $meta['route_params'] ?? []);
                } catch (\Throwable $e) {
                    $href = null;
                }
            }
            // Без рабочего URL не показываем пункт (на public share external тоже отфильтруем отдельно).
            if ($isExternal && $href === null) {
                continue;
            }

            $probe = null;
            if (! $isExternal && $crawl !== null) {
                $probe = SiteAuditProbeStatus::forCode($crawl, $code);
            }

            $bySeverity[$severity][] = [
                'code' => $code,
                'title' => $meta['title'] ?? $code,
                'description' => $meta['description'] ?? '',
                'count' => $count,
                'phase' => $phase,
                'group' => $itemGroup,
                'external' => $isExternal,
                'href' => $href,
                'probe' => $probe,
                'uses_xml' => ! empty($meta['uses_xml']),
            ];
        }

        foreach ($bySeverity as $sev => $items) {
            usort($items, function ($a, $b) use ($sev) {
                if ($sev === 'important') {
                    $pin = static function (string $code): int {
                        if ($code === 'similar_pages') {
                            return 0;
                        }
                        if ($code === 'sitemap_missing') {
                            return 1;
                        }
                        if ($code === 'broken_external_link') {
                            return 2;
                        }

                        return 3;
                    };
                    $aPin = $pin((string) ($a['code'] ?? ''));
                    $bPin = $pin((string) ($b['code'] ?? ''));
                    if ($aPin !== $bPin) {
                        return $aPin <=> $bPin;
                    }
                }
                if ($a['count'] === $b['count']) {
                    return strcmp($a['title'], $b['title']);
                }

                return $b['count'] <=> $a['count'];
            });
            $bySeverity[$sev] = $items;
        }

        return $bySeverity;
    }

    /**
     * Крупный незавершённый краул: без counts_json сводка/отчёты пустые (live GROUP BY
     * на poll отключён). Один раз дотягиваем снимок под Cache-lock.
     */
    private function ensureLiveCrawlDisplaySnapshot(SiteAuditCrawl $crawl): void
    {
        if ($crawl->isFinished()) {
            return;
        }
        $liveCountsMax = max(500, (int) config('site_audit.live_counts_max_pages', 3000));
        if ((int) $crawl->pages_fetched < $liveCountsMax) {
            return;
        }
        $counts = is_array($crawl->counts_json) ? $crawl->counts_json : [];
        if ($counts !== []) {
            return;
        }
        $lockKey = 'site_audit_display_snap_' . $crawl->id;
        if (! \Illuminate\Support\Facades\Cache::add($lockKey, 1, 90)) {
            return;
        }
        try {
            $crawl->maybeRefreshBucketSnapshot(true);
            $crawl->refresh();
        } catch (\Throwable $e) {
            // пустая сводка лучше 500
        }
    }

    /**
     * Счётчики по кодам: после агрегации — counts_json, во время проверки — live из findings.
     * Иначе на отчётах нули, хотя строки findings уже есть.
     *
     * @return array<string,int>
     */
    private function countsForCrawlDisplay(SiteAuditCrawl $crawl): array
    {
        $stored = is_array($crawl->counts_json) ? $crawl->counts_json : [];
        // Крупные незавершённые краулы: полный GROUP BY findings.code на каждый poll
        // кладёт MySQL. Сводка/дерево берут counts_json со снимков (Continue + ensure*).
        $liveCountsMax = max(500, (int) config('site_audit.live_counts_max_pages', 3000));
        $heavyLive = ! $crawl->isFinished() && (int) $crawl->pages_fetched >= $liveCountsMax;
        if ($heavyLive) {
            return $stored;
        }

        $live = SiteAuditFinding::query()
            ->where('crawl_id', $crawl->id)
            ->selectRaw('code, count(*) as c')
            ->groupBy('code')
            ->pluck('c', 'code')
            ->all();

        $catalog = config('site_audit.findings', []);
        // Не из findings: витрины/агрегаты, которые пишет финализация.
        $computed = [
            'pages_with_canonical' => true,
            'click_depth_max' => true,
        ];

        if ($crawl->isFinished() && $stored !== []) {
            $out = $stored;
            // Live всегда побеждает для реальных кодов: пробы после done,
            // ужесточение детекторов, ручные чистки findings (иначе soft_404: 51 в дереве при 1 строке).
            foreach ($live as $code => $c) {
                if (! empty($catalog[$code]['virtual'])) {
                    continue;
                }
                $out[$code] = (int) $c;
            }
            foreach ($out as $code => $_) {
                if (isset($computed[$code]) || ! empty($catalog[$code]['virtual'])) {
                    continue;
                }
                if (! isset($live[$code])) {
                    $out[$code] = 0;
                }
            }
            $out['serp_title_mismatch'] = SiteAuditSerpSnippetsProbe::countMismatchFindings((int) $crawl->id);

            return $out;
        }

        if (isset($live['serp_title_mismatch'])) {
            $live['serp_title_mismatch'] = SiteAuditSerpSnippetsProbe::countMismatchFindings((int) $crawl->id);
        }

        return $live;
    }

    private function bucketsFromTree(array $tree): array
    {
        $catalog = config('site_audit.findings', []);
        $out = ['critical' => 0, 'other' => 0, 'important' => 0, 'warning' => 0, 'info' => 0];
        foreach ($tree as $sev => $items) {
            foreach ($items as $item) {
                if (! empty($item['external'])) {
                    continue;
                }
                // Virtual-паки (security_headers и т.п.) — сумма children; не дублируем в корзине.
                $code = (string) ($item['code'] ?? '');
                if (! empty($catalog[$code]['virtual'])) {
                    continue;
                }
                $out[$sev] = ($out[$sev] ?? 0) + (int) ($item['count'] ?? 0);
            }
        }

        return $out;
    }
}
