<?php

namespace App\Http\Controllers;

use App\DomainMonitoring;
use App\Jobs\GenerateSeoReportJob;
use App\Mail\SeoReportProjectShareMail;
use App\Mail\SeoReportShareMail;
use App\ProjectRelevanceHistory;
use App\SeoChecklist\SeoChecklistProject;
use App\SeoReports\SeoReport;
use App\SeoReports\SeoReportBindings;
use App\SeoReports\SeoReportBrandColor;
use App\SeoReports\SeoReportContract;
use App\SeoReports\SeoReportKpiGoals;
use App\SeoReports\SeoReportPeriodResolver;
use App\SeoReports\SeoReportPhraseLibrary;
use App\SeoReports\SeoReportProject;
use App\SeoReports\SeoReportSectionRegistry;
use App\SeoReports\SeoReportTemplate;
use App\SiteAuditProject;
use App\User;
use Illuminate\Support\Str;
use App\Services\SeoChecklist\SeoChecklistService;
use App\Services\SeoReports\SeoReportExportService;
use App\Services\SeoReports\SeoReportExternalAdsCollector;
use App\Services\SeoReports\SeoReportPresetDemoFactory;
use App\Services\SeoReports\SeoReportTemplateService;
use App\Services\GoogleSearchConsole\GoogleSearchConsoleService;
use App\Services\YandexMetrika\YandexMetrikaService;
use App\Services\YandexWebmaster\YandexWebmasterService;
use App\Support\HomeUserSites;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class SeoReportsController extends Controller
{
    /** @var SeoReportExportService */
    private $export;

    /** @var YandexMetrikaService */
    private $metrika;

    /** @var YandexWebmasterService */
    private $webmaster;

    /** @var GoogleSearchConsoleService */
    private $gsc;

    public function __construct(
        SeoReportExportService $export,
        YandexMetrikaService $metrika,
        YandexWebmasterService $webmaster,
        GoogleSearchConsoleService $gsc
    ) {
        $this->export = $export;
        $this->metrika = $metrika;
        $this->webmaster = $webmaster;
        $this->gsc = $gsc;
    }

    /**
     * @return View|RedirectResponse
     */
    public function index(Request $request)
    {
        $userId = (int) Auth::id();

        $withTeam = SeoReportProject::teamColumnReady() ? ['team.members.user'] : [];

        $owned = SeoReportProject::query()
            ->where('user_id', $userId)
            ->where('status', 'active')
            ->with($withTeam)
            ->withCount('reports')
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->get();

        $sharedIds = [];
        if (\Illuminate\Support\Facades\Schema::hasTable('seo_report_project_user')) {
            $sharedIds = DB::table('seo_report_project_user')
                ->where('user_id', $userId)
                ->pluck('seo_report_project_id')
                ->all();
        }
        $shared = $sharedIds === []
            ? collect()
            : SeoReportProject::query()
                ->whereIn('id', $sharedIds)
                ->where('status', 'active')
                ->with($withTeam)
                ->withCount('reports')
                ->orderByDesc('updated_at')
                ->get();

        $teamProjects = collect();
        $teamIds = SeoReportProject::teamIdsForMember($userId);
        if ($teamIds !== [] && SeoReportProject::teamColumnReady()) {
            $teamProjects = SeoReportProject::query()
                ->whereIn('team_id', $teamIds)
                ->where('status', 'active')
                ->where('user_id', '!=', $userId)
                ->with($withTeam)
                ->withCount('reports')
                ->orderByDesc('updated_at')
                ->get();
        }

        $projects = $owned->concat($shared)->concat($teamProjects)->unique('id')->values();

        $archived = SeoReportProject::query()
            ->where('user_id', $userId)
            ->where('status', 'archived')
            ->withCount('reports')
            ->orderByDesc('updated_at')
            ->get();

        $ownDomains = $owned->pluck('domain')->all();
        // Свежий список доменов: кэш HomeUserSites мог не успеть подтянуть мониторинг.
        HomeUserSites::forgetSitesCache($userId);
        $availableDomains = $this->availableDomains($userId, $ownDomains);

        $metrikaByDomain = [];
        foreach (SeoReportBindings::metrikaBindingsForUser($userId) as $binding) {
            $metrikaByDomain[(string) $binding->domain] = $binding;
        }
        $monitoringById = [];
        foreach (SeoReportBindings::monitoringOptionsForUser($userId) as $option) {
            $monitoringById[(int) $option['id']] = $option;
        }
        $webmasterByDomain = [];
        foreach (SeoReportBindings::webmasterBindingsForUser($userId) as $binding) {
            $webmasterByDomain[(string) $binding->domain] = $binding;
        }
        $gscByDomain = [];
        foreach (SeoReportBindings::gscBindingsForUser($userId) as $binding) {
            $gscByDomain[(string) $binding->domain] = $binding;
        }

        $domainHints = [];
        foreach ($availableDomains as $domain) {
            $metrikaId = SeoReportBindings::resolveMetrikaCounterId($userId, $domain);
            $monitoringId = SeoReportBindings::resolveMonitoringProjectId($userId, $domain);
            $webmasterId = SeoReportBindings::resolveWebmasterHost($userId, $domain);
            $gscId = SeoReportBindings::resolveGscProperty($userId, $domain);
            $metrikaLabel = '';
            if ($metrikaId) {
                $binding = $metrikaByDomain[$domain] ?? null;
                $counterName = $binding ? trim((string) ($binding->counter_name ?? '')) : '';
                $metrikaLabel = $counterName !== ''
                    ? $counterName . ' · ' . $domain
                    : $domain;
                $metrikaLabel .= ' · #' . $metrikaId;
            }
            $monitoringLabel = '';
            if ($monitoringId && isset($monitoringById[$monitoringId])) {
                $monitoringLabel = (string) $monitoringById[$monitoringId]['label'];
            } elseif ($monitoringId) {
                $monitoringLabel = $domain;
            }
            $webmasterLabel = '';
            if ($webmasterId) {
                $wmBinding = $webmasterByDomain[$domain] ?? null;
                if ($wmBinding) {
                    $hostUrl = trim((string) ($wmBinding->host_url ?? ''));
                    $webmasterLabel = $hostUrl !== ''
                        ? ((string) $wmBinding->domain) . ' · ' . $hostUrl
                        : ((string) $wmBinding->domain) . ' · ' . $webmasterId;
                } else {
                    $webmasterLabel = $domain . ' · ' . $webmasterId;
                }
            }
            $gscLabel = '';
            if ($gscId) {
                $gscBinding = $gscByDomain[$domain] ?? null;
                if ($gscBinding) {
                    $propUrl = trim((string) ($gscBinding->property_url ?? ''));
                    $gscLabel = $propUrl !== ''
                        ? ((string) $gscBinding->domain) . ' · ' . $propUrl
                        : ((string) $gscBinding->domain) . ' · ' . $gscId;
                } else {
                    $gscLabel = $domain . ' · ' . $gscId;
                }
            }
            $domainHints[$domain] = [
                'metrika' => $metrikaId,
                'metrika_label' => $metrikaLabel,
                'monitoring' => $monitoringId,
                'monitoring_label' => $monitoringLabel,
                'webmaster' => $webmasterId,
                'webmaster_label' => $webmasterLabel,
                'gsc' => $gscId,
                'gsc_label' => $gscLabel,
            ];
        }

        $missingMonth = Carbon::today()->subMonthNoOverflow()->startOfMonth();
        $missingTo = $missingMonth->copy()->endOfMonth()->startOfDay();
        $missingReports = [];
        foreach ($projects as $project) {
            $settings = method_exists($project, 'reportSettings') ? $project->reportSettings() : (is_array($project->settings_json) ? $project->settings_json : []);
            if (empty($settings['remind_missing'])) {
                continue;
            }
            $has = SeoReport::query()
                ->where('project_id', $project->id)
                ->whereDate('period_from', $missingMonth->toDateString())
                ->whereDate('period_to', $missingTo->toDateString())
                ->whereNull('archived_from_report_id')
                ->whereIn('status', [SeoReport::STATUS_READY, SeoReport::STATUS_APPROVED])
                ->exists();
            if (!$has) {
                $missingReports[] = $project;
            }
        }

        $reportTemplates = [];
        if (Schema::hasTable('seo_report_templates')) {
            app(SeoReportTemplateService::class)->ensureDefaultForUser($userId);
            $reportTemplates = SeoReportTemplate::query()
                ->where('user_id', $userId)
                ->orderByDesc('is_default')
                ->orderBy('title')
                ->orderBy('id')
                ->get();
        }

        return view('pages.seo-reports', [
            'projects' => $projects,
            'archived' => $archived,
            'availableDomains' => $availableDomains,
            'domainHints' => $domainHints,
            'moduleChips' => $this->moduleConnectionChipsForProjects($projects),
            'sectionCatalog' => SeoReportSectionRegistry::mvpSections(),
            'kpiGoalTypes' => SeoReportKpiGoals::TYPES,
            'missingReports' => $missingReports,
            'missingMonthLabel' => $missingMonth->format('Y-m'),
            'sharedProjectIds' => $shared->pluck('id')->all(),
            'teamProjectIds' => $teamProjects->pluck('id')->all(),
            'presetCards' => SeoReportSectionRegistry::presetCards(),
            'reportTemplates' => $reportTemplates,
            'metrikaBindings' => SeoReportBindings::metrikaBindingsForUser($userId),
            'metrikaConfigured' => $this->metrika->isConfigured(),
            'metrikaConnected' => $this->metrika->isConnected($userId),
            'monitoringOptions' => SeoReportBindings::monitoringOptionsForUser($userId),
            'webmasterBindings' => SeoReportBindings::webmasterBindingsForUser($userId),
            'webmasterConfigured' => $this->webmaster->isConfigured(),
            'webmasterConnected' => $this->webmaster->isConnected($userId),
            'gscBindings' => SeoReportBindings::gscBindingsForUser($userId),
            'gscConfigured' => $this->gsc->isConfigured(),
            'gscConnected' => $this->gsc->isConnected($userId),
        ]);
    }

    /**
     * Чипы «Аудит» / «Чеклист» на карточках списка отчётов.
     * audit: off | warn (есть проект, но нет автосъёма) | on
     * checklist: off | on
     *
     * @param  \Illuminate\Support\Collection<int, SeoReportProject>  $projects
     * @return array<int, array{audit:string,checklist:string}>
     */
    private function moduleConnectionChipsForProjects($projects): array
    {
        $out = [];
        if ($projects->isEmpty()) {
            return $out;
        }

        $meta = [];
        $ownerIds = [];
        $teamIds = [];
        $domains = [];
        foreach ($projects as $project) {
            $pid = (int) $project->id;
            $ownerId = (int) $project->user_id;
            $teamId = (int) ($project->team_id ?? 0);
            $domain = HomeUserSites::normalizeDomain((string) $project->domain);
            $out[$pid] = ['audit' => 'off', 'checklist' => 'off'];
            if ($domain === '') {
                continue;
            }
            $meta[$pid] = [
                'owner_id' => $ownerId,
                'team_id' => $teamId,
                'domain' => $domain,
            ];
            $domains[$domain] = true;
            if ($ownerId > 0) {
                $ownerIds[$ownerId] = true;
            }
            if ($teamId > 0) {
                $teamIds[$teamId] = true;
            }
        }

        if ($domains === []) {
            return $out;
        }

        $domainList = array_keys($domains);
        $ownerIdList = array_map('intval', array_keys($ownerIds));
        $teamIdList = array_map('intval', array_keys($teamIds));

        try {
            if (Schema::hasTable('site_audit_projects')) {
                $auditQuery = SiteAuditProject::query()
                    ->whereIn('domain', $domainList)
                    ->orderByDesc('id');
                $auditQuery->where(function ($q) use ($ownerIdList, $teamIdList) {
                    if ($ownerIdList !== []) {
                        $q->whereIn('user_id', $ownerIdList);
                    }
                    if ($teamIdList !== [] && SiteAuditProject::teamColumnReady()) {
                        $q->orWhereIn('team_id', $teamIdList);
                    }
                    if ($ownerIdList === [] && ($teamIdList === [] || ! SiteAuditProject::teamColumnReady())) {
                        $q->whereRaw('0 = 1');
                    }
                });
                $auditCols = ['id', 'user_id', 'domain'];
                if (SiteAuditProject::teamColumnReady()) {
                    $auditCols[] = 'team_id';
                }
                $auditRows = $auditQuery->get($auditCols);

                $auditsByDomain = [];
                foreach ($auditRows as $row) {
                    $d = HomeUserSites::normalizeDomain((string) $row->domain);
                    $auditsByDomain[$d][] = $row;
                }

                $auditIds = $auditRows->pluck('id')->map(static function ($id) {
                    return (int) $id;
                })->all();
                $scheduled = [];
                if ($auditIds !== [] && Schema::hasTable('site_audit_schedules')) {
                    $scheduled = \App\SiteAuditSchedule::query()
                        ->whereIn('project_id', $auditIds)
                        ->where('enabled', true)
                        ->whereNotNull('next_run_at')
                        ->pluck('project_id')
                        ->map(static function ($id) {
                            return (int) $id;
                        })
                        ->flip()
                        ->all();
                }

                foreach ($meta as $pid => $info) {
                    $candidates = $auditsByDomain[$info['domain']] ?? [];
                    if ($candidates === []) {
                        continue;
                    }
                    $picked = null;
                    foreach ($candidates as $row) {
                        if ($info['team_id'] > 0 && (int) ($row->team_id ?? 0) === $info['team_id']) {
                            $picked = $row;
                            break;
                        }
                    }
                    if (! $picked) {
                        foreach ($candidates as $row) {
                            if ((int) $row->user_id === $info['owner_id']) {
                                $picked = $row;
                                break;
                            }
                        }
                    }
                    if (! $picked) {
                        $picked = $candidates[0];
                    }
                    $out[$pid]['audit'] = isset($scheduled[(int) $picked->id]) ? 'on' : 'warn';
                }
            }

            if (Schema::hasTable('seo_checklist_projects')) {
                $checklistQuery = SeoChecklistProject::query()
                    ->whereIn('domain', $domainList)
                    ->orderByDesc('id');
                $checklistQuery->where(function ($q) use ($ownerIdList, $teamIdList) {
                    if ($ownerIdList !== []) {
                        $q->whereIn('user_id', $ownerIdList)
                            ->orWhereIn('owner_user_id', $ownerIdList)
                            ->orWhereIn('pm_user_id', $ownerIdList);
                    }
                    if ($teamIdList !== [] && \App\Support\SchemaMemo::hasColumn('seo_checklist_projects', 'team_id')) {
                        $q->orWhereIn('team_id', $teamIdList);
                    }
                    if ($ownerIdList === [] && ($teamIdList === [] || ! \App\Support\SchemaMemo::hasColumn('seo_checklist_projects', 'team_id'))) {
                        $q->whereRaw('0 = 1');
                    }
                });
                $checklistCols = ['id', 'user_id', 'domain'];
                if (\App\Support\SchemaMemo::hasColumn('seo_checklist_projects', 'team_id')) {
                    $checklistCols[] = 'team_id';
                }
                $checklistRows = $checklistQuery->get($checklistCols);

                $checklistsByDomain = [];
                foreach ($checklistRows as $row) {
                    $d = HomeUserSites::normalizeDomain((string) $row->domain);
                    $checklistsByDomain[$d][] = $row;
                }

                foreach ($meta as $pid => $info) {
                    $candidates = $checklistsByDomain[$info['domain']] ?? [];
                    if ($candidates === []) {
                        continue;
                    }
                    $picked = null;
                    foreach ($candidates as $row) {
                        if ($info['team_id'] > 0 && (int) ($row->team_id ?? 0) === $info['team_id']) {
                            $picked = $row;
                            break;
                        }
                    }
                    if (! $picked) {
                        foreach ($candidates as $row) {
                            if ((int) $row->user_id === $info['owner_id']) {
                                $picked = $row;
                                break;
                            }
                        }
                    }
                    if (! $picked) {
                        $picked = $candidates[0];
                    }
                    if ($picked) {
                        $out[$pid]['checklist'] = 'on';
                    }
                }
            }
        } catch (\Throwable $e) {
            report($e);
        }

        return $out;
    }

    public function templates(SeoReportTemplateService $templates)
    {
        $userId = (int) Auth::id();
        $templates->ensureDefaultForUser($userId);

        $list = SeoReportTemplate::query()
            ->where('user_id', $userId)
            ->withCount('projects')
            ->orderByDesc('is_default')
            ->orderBy('title')
            ->orderBy('id')
            ->get();

        $ownedCount = SeoReportProject::query()
            ->where('user_id', $userId)
            ->where('status', 'active')
            ->count();

        return view('pages.seo-reports-templates', [
            'templates' => $list,
            'presets' => SeoReportSectionRegistry::presetCards(),
            'projectsCount' => $ownedCount,
        ]);
    }

    public function storeTemplate(Request $request, SeoReportTemplateService $templates): RedirectResponse
    {
        $userId = (int) Auth::id();
        // Extra templates are never the default — default is ensured separately with full catalog.
        $templates->ensureDefaultForUser($userId);
        $preset = (string) $request->input('preset', 'complex');
        if (!in_array($preset, ['seo_only', 'seo_ads', 'complex'], true)) {
            $preset = 'complex';
        }
        $title = trim((string) $request->input('title', '')) ?: null;
        $template = $templates->createFromPreset($userId, $preset, $title, false);

        return redirect()
            ->route('pages.seo-reports.templates.edit', ['id' => $template->id])
            ->with('success', __('Report template created'));
    }

    /**
     * @return View|RedirectResponse
     */
    public function editTemplate(int $id)
    {
        $template = $this->findOwnedTemplate($id);
        if (!$template) {
            return redirect()->route('pages.seo-reports.templates')->with('error', __('Template not found'));
        }

        $settings = $template->reportSettings();

        return view('pages.seo-reports-template-edit', [
            'template' => $template,
            'toggles' => $template->resolvedSectionToggles(),
            'sectionCatalog' => SeoReportSectionRegistry::all(),
            'settings' => $settings,
            'kpiGoals' => SeoReportKpiGoals::fromSettings($settings),
            'projectsCount' => $template->projects()->count(),
        ]);
    }

    public function updateTemplate(Request $request, int $id, SeoReportTemplateService $templates): RedirectResponse
    {
        $template = $this->findOwnedTemplate($id);
        if (!$template) {
            return redirect()->route('pages.seo-reports.templates')->with('error', __('Template not found'));
        }

        $templates->applyRequest($template, $request);

        return redirect()
            ->route('pages.seo-reports.templates.edit', ['id' => $template->id])
            ->with('success', __('Saved'));
    }

    public function duplicateTemplate(int $id, SeoReportTemplateService $templates): RedirectResponse
    {
        $template = $this->findOwnedTemplate($id);
        if (!$template) {
            return redirect()->route('pages.seo-reports.templates')->with('error', __('Template not found'));
        }

        $copy = $templates->duplicate($template);

        return redirect()
            ->route('pages.seo-reports.templates.edit', ['id' => $copy->id])
            ->with('success', __('Report template copied'));
    }

    public function destroyTemplate(int $id, SeoReportTemplateService $templates): RedirectResponse
    {
        $template = $this->findOwnedTemplate($id);
        if (!$template) {
            return redirect()->route('pages.seo-reports.templates')->with('error', __('Template not found'));
        }

        $userId = (int) Auth::id();
        $linked = $template->projects()->count();
        if ($linked > 0) {
            return redirect()
                ->route('pages.seo-reports.templates')
                ->with('error', __('Cannot delete template used by projects'));
        }

        $wasDefault = (bool) $template->is_default;
        $template->delete();
        if ($wasDefault) {
            $templates->ensureDefaultForUser($userId);
        }

        return redirect()
            ->route('pages.seo-reports.templates')
            ->with('success', __('Deleted'));
    }

    public function store(Request $request, SeoReportTemplateService $templates): RedirectResponse
    {
        $userId = (int) Auth::id();

        if ($blocked = $this->tariffBlocksNewProject($userId)) {
            return $blocked;
        }

        $domain = HomeUserSites::normalizeDomain((string) $request->input('domain', ''));
        if ($domain === '') {
            return redirect()
                ->route('pages.seo-reports')
                ->with('error', __('Enter a domain'));
        }

        $exists = SeoReportProject::query()
            ->where('user_id', $userId)
            ->where('domain', $domain)
            ->exists();
        if ($exists) {
            return redirect()
                ->route('pages.seo-reports')
                ->with('error', __('SEO report project already exists'));
        }

        $reportTemplate = null;
        $templateId = (int) $request->input('template_id', 0);
        $forceNewTemplate = $request->boolean('force_new_template');

        if (!$forceNewTemplate && $templateId > 0) {
            $reportTemplate = SeoReportTemplate::query()
                ->where('user_id', $userId)
                ->where('id', $templateId)
                ->first();
        }

        if (!$reportTemplate) {
            $preset = (string) $request->input('template', 'seo_only');
            if (!in_array($preset, ['mvp', 'seo_only', 'seo_ads', 'complex', 'full'], true)) {
                $preset = 'seo_only';
            }
            if ($preset === 'mvp') {
                $preset = 'seo_only';
            }
            if ($preset === 'full') {
                $preset = 'complex';
            }

            if ($forceNewTemplate) {
                $reportTemplate = $templates->createFromPreset(
                    $userId,
                    $preset,
                    'Шаблон · ' . $domain,
                    false
                );
            } else {
                $reportTemplate = $templates->ensureDefaultForUser($userId);
            }
        }

        // Project-only settings (integrations / delivery); report shape lives on template.
        $projectSettings = [
            'metrika_goal_ids' => [],
            'auto_email' => false,
            'auto_email_to' => null,
            'auto_email_message' => null,
            'auto_email_cc_manager' => false,
            'mirror_domains' => [],
            'contract' => SeoReportContract::fromInput($request->all()),
        ];

        $projectTitle = trim((string) $request->input('title', ''));
        $project = SeoReportProject::query()->create([
            'user_id' => $userId,
            'template_id' => $reportTemplate ? $reportTemplate->id : null,
            'domain' => $domain,
            'title' => $projectTitle !== '' ? $projectTitle : $domain,
            'status' => 'active',
            'section_toggles' => null,
            'settings_json' => $projectSettings,
        ]);

        SeoReportBindings::applyAutoBindings($project);

        if ($request->filled('metrika_counter_id')) {
            $project->metrika_counter_id = (int) $request->input('metrika_counter_id') ?: null;
        }
        if ($request->filled('monitoring_project_id')) {
            $project->monitoring_project_id = (int) $request->input('monitoring_project_id') ?: null;
        }
        $webmasterHost = trim((string) $request->input('webmaster_host', ''));
        if ($webmasterHost !== '') {
            $settings = is_array($project->settings_json) ? $project->settings_json : [];
            $settings['webmaster_host'] = $webmasterHost;
            $project->settings_json = $settings;
        }
        $gscProperty = trim((string) $request->input('gsc_property', ''));
        if ($gscProperty !== '') {
            $settings = is_array($project->settings_json) ? $project->settings_json : [];
            $settings['gsc_property'] = $gscProperty;
            $project->settings_json = $settings;
        }
        $project->save();

        return redirect()
            ->route('pages.seo-reports.show', ['id' => $project->id])
            ->with('success', __('SEO report project created'));
    }

    /**
     * @return View|RedirectResponse
     */
    public function show(int $id)
    {
        $project = $this->findAccessibleProject($id);
        if (!$project) {
            return redirect()->route('pages.seo-reports')->with('error', __('Project not found'));
        }

        $userId = (int) Auth::id();
        $canEdit = $project->canEditBy($userId);
        $isOwner = $project->isOwnedBy($userId);

        $reports = SeoReport::query()
            ->where('project_id', $project->id)
            ->orderByDesc('period_to')
            // Актуальная версия (без archived_from) выше архивных копий с большим id
            ->orderByRaw('CASE WHEN archived_from_report_id IS NULL THEN 0 ELSE 1 END')
            ->orderByDesc('generated_at')
            ->orderByDesc('id')
            ->limit(50)
            ->get();

        $toggles = $project->resolvedSectionToggles();
        $settings = method_exists($project, 'reportSettings') ? $project->reportSettings() : (is_array($project->settings_json) ? $project->settings_json : []);
        $catalog = SeoReportSectionRegistry::all();
        $sections = [];
        foreach (SeoReportSectionRegistry::orderedKeys($settings) as $key) {
            $meta = $catalog[$key] ?? null;
            if (!$meta) {
                continue;
            }
            $enabled = !empty($toggles[$key]);
            $sourceStatus = $this->guessSourceStatus($project, (string) $meta['source']);
            $sections[] = [
                'key' => $key,
                'title' => $meta['title'],
                'origin' => $meta['origin'] ?? SeoReportSectionRegistry::origin($key),
                'origin_kind' => $meta['origin_kind'] ?? SeoReportSectionRegistry::originKind($key),
                'group' => $meta['group'],
                'source' => $meta['source'],
                'enabled' => $enabled,
                'source_status' => $sourceStatus,
                'client_visible' => SeoReportSectionRegistry::visibleForClient($enabled, $sourceStatus),
                'mvp' => !empty($meta['mvp']),
                'connect' => $this->sourceConnectAction($project, (string) $meta['source'], $isOwner),
            ];
        }

        $checklistTeams = collect();
        $assignedTeam = null;
        if ($isOwner && SeoReportProject::teamColumnReady()) {
            $checklistTeams = app(SeoChecklistService::class)->teamsForUser($userId);
            if ((int) $project->team_id > 0) {
                $assignedTeam = $project->relationLoaded('team')
                    ? $project->team
                    : $project->team()->with('members.user')->first();
            }
        } elseif ((int) $project->team_id > 0) {
            $assignedTeam = $project->team()->with('members.user')->first();
        }

        return view('pages.seo-reports-show', [
            'project' => $project,
            'reports' => $reports,
            'sections' => $sections,
            'generationWarnings' => $this->generationWarnings($project),
            'canEdit' => $canEdit,
            'isOwner' => $isOwner,
            'shareRole' => $project->shareRoleFor($userId),
            'sharedUsers' => ($isOwner && \Illuminate\Support\Facades\Schema::hasTable('seo_report_project_user'))
                ? $project->sharedUsers()->orderBy('email')->get()
                : collect(),
            'checklistTeams' => $checklistTeams,
            'assignedTeam' => $assignedTeam,
            'teamAccessReady' => SeoReportProject::teamColumnReady(),
        ]);
    }

    /**
     * @return View|RedirectResponse
     */
    public function settings(int $id, SeoReportTemplateService $templates)
    {
        $project = $this->findOwnedProject($id);
        if (!$project) {
            return redirect()->route('pages.seo-reports')->with('error', __('Project not found'));
        }

        $userId = (int) Auth::id();
        $templates->ensureDefaultForUser($userId);
        if (!$project->template_id) {
            $default = $templates->ensureDefaultForUser($userId);
            if ($default) {
                $project->template_id = $default->id;
                $project->save();
            }
        }

        // Подтянуть Метрику / мониторинг / Вебмастер с главной, если ещё не сохранены в проекте.
        SeoReportBindings::applyAutoBindings($project);
        if ($project->isDirty()) {
            $project->save();
        }

        $settings = is_array($project->settings_json) ? $project->settings_json : [];
        $goals = [];
        if ($project->metrika_counter_id && $this->metrika->isConnected($userId)) {
            $goals = $this->metrika->listGoals($userId, (int) $project->metrika_counter_id) ?: [];
        }

        $templateList = SeoReportTemplate::query()
            ->where('user_id', $userId)
            ->orderByDesc('is_default')
            ->orderBy('title')
            ->get();

        return view('pages.seo-reports-settings', [
            'project' => $project,
            'settings' => $settings,
            'templates' => $templateList,
            'attachedTemplate' => $project->resolvedTemplate(),
            'metrikaBindings' => SeoReportBindings::metrikaBindingsForUser($userId),
            'metrikaConfigured' => $this->metrika->isConfigured(),
            'metrikaConnected' => $this->metrika->isConnected($userId),
            'webmasterBindings' => SeoReportBindings::webmasterBindingsForUser($userId),
            'webmasterConfigured' => $this->webmaster->isConfigured(),
            'webmasterConnected' => $this->webmaster->isConnected($userId),
            'gscBindings' => SeoReportBindings::gscBindingsForUser($userId),
            'gscConfigured' => $this->gsc->isConfigured(),
            'gscConnected' => $this->gsc->isConnected($userId),
            'monitoringOptions' => SeoReportBindings::monitoringOptionsForUser($userId),
            'metrikaGoals' => $goals,
            'selectedGoalIds' => isset($settings['metrika_goal_ids']) && is_array($settings['metrika_goal_ids'])
                ? array_map('intval', $settings['metrika_goal_ids'])
                : [],
        ]);
    }

    public function updateSettings(Request $request, int $id): RedirectResponse
    {
        $project = $this->findOwnedProject($id);
        if (!$project) {
            return redirect()->route('pages.seo-reports')->with('error', __('Project not found'));
        }

        $userId = (int) Auth::id();
        $templateId = (int) $request->input('template_id', 0);
        $template = $templateId > 0
            ? SeoReportTemplate::query()->where('user_id', $userId)->where('id', $templateId)->first()
            : null;

        $settings = is_array($project->settings_json) ? $project->settings_json : [];
        $goalIds = $request->input('metrika_goal_ids', []);
        $settings['metrika_goal_ids'] = is_array($goalIds)
            ? array_values(array_filter(array_map('intval', $goalIds)))
            : [];
        $settings['webmaster_host'] = trim((string) $request->input('webmaster_host', '')) ?: null;
        $settings['gsc_property'] = trim((string) $request->input('gsc_property', '')) ?: null;
        $settings['auto_email'] = $request->boolean('auto_email');
        $settings['auto_email_to'] = trim((string) $request->input('auto_email_to', '')) ?: null;
        $settings['auto_email_message'] = trim((string) $request->input('auto_email_message', '')) ?: null;
        $settings['auto_email_cc_manager'] = $request->boolean('auto_email_cc_manager');
        if ($request->has('contract_type')) {
            $settings['contract'] = SeoReportContract::fromInput($request->all());
        }
        // VK Ads / SMM пока в разработке: не принимаем ввод, сохраняем уже записанные значения.
        $mirrors = preg_split('/[\s,;]+/', (string) $request->input('mirror_domains', '')) ?: [];
        $settings['mirror_domains'] = array_values(array_filter(array_map(static function ($d) {
            $d = HomeUserSites::normalizeDomain((string) $d);

            return $d !== '' ? $d : null;
        }, $mirrors)));

        // Drop legacy template keys from project settings (live on template now).
        foreach (SeoReportProject::TEMPLATE_SETTING_KEYS as $key) {
            unset($settings[$key]);
        }
        unset($settings['agency_default_template']);

        $title = trim((string) $request->input('title', ''));
        if ($title === '') {
            $title = (string) $project->domain;
        }
        $project->fill([
            'title' => $title,
            'template_id' => $template ? $template->id : $project->template_id,
            'metrika_counter_id' => $request->filled('metrika_counter_id') ? (int) $request->input('metrika_counter_id') : null,
            'monitoring_project_id' => $request->filled('monitoring_project_id') ? (int) $request->input('monitoring_project_id') : null,
            'settings_json' => $settings,
        ]);
        $project->save();

        return redirect()
            ->route('pages.seo-reports.settings', ['id' => $project->id])
            ->with('success', __('Saved'));
    }

    public function storeReport(Request $request, int $id): RedirectResponse
    {
        $project = $this->findAccessibleProject($id);
        if (!$project) {
            return redirect()->route('pages.seo-reports')->with('error', __('Project not found'));
        }
        if ($deny = $this->denyReadOnly($project)) {
            return $deny;
        }
        if ($blocked = $this->tariffBlocksGeneration((int) Auth::id())) {
            return $blocked;
        }

        $settings = method_exists($project, 'reportSettings')
            ? $project->reportSettings()
            : (is_array($project->settings_json) ? $project->settings_json : []);
        [$from, $to, $cFrom, $cTo] = SeoReportPeriodResolver::resolve($settings, [
            'period_preset' => $request->input('period_preset'),
            'period_month' => $request->input('period_month'),
            'period_from' => $request->input('period_from'),
            'period_to' => $request->input('period_to'),
            'auto_compare' => $request->has('auto_compare')
                ? $request->boolean('auto_compare')
                : ($settings['auto_compare'] ?? true),
            'compare_mode' => $request->input('compare_mode'),
            'compare_month' => $request->input('compare_month'),
            'compare_from' => $request->input('compare_from'),
            'compare_to' => $request->input('compare_to'),
        ]);

        $report = SeoReport::query()->create([
            'project_id' => $project->id,
            'user_id' => (int) Auth::id(),
            'status' => SeoReport::STATUS_GENERATING,
            'period_from' => $from,
            'period_to' => $to,
            'compare_from' => $cFrom,
            'compare_to' => $cTo,
            'section_states' => $this->buildInitialSectionStates($project),
            'public_pin' => $this->normalizePin($request->input('public_pin')),
        ]);
        $report->ensurePublicToken();

        // Mark older reports of the exact same period as previous versions.
        SeoReport::query()
            ->where('project_id', $project->id)
            ->where('id', '!=', $report->id)
            ->whereDate('period_from', $from->toDateString())
            ->whereDate('period_to', $to->toDateString())
            ->whereNull('archived_from_report_id')
            ->update(['archived_from_report_id' => (int) $report->id]);

        $project->touch();

        $this->dispatchGenerate($report);

        return redirect()
            ->route('pages.seo-reports.report', ['id' => $project->id, 'reportId' => $report->id])
            ->with('success', __('SEO report generation started'));
    }

    public function regenerate(int $id, int $reportId): RedirectResponse
    {
        $project = $this->findAccessibleProject($id);
        if (!$project) {
            return redirect()->route('pages.seo-reports')->with('error', __('Project not found'));
        }
        if ($deny = $this->denyReadOnly($project)) {
            return $deny;
        }
        if ($blocked = $this->tariffBlocksGeneration((int) Auth::id())) {
            return $blocked;
        }

        $report = SeoReport::query()
            ->where('project_id', $project->id)
            ->where('id', $reportId)
            ->first();
        if (!$report) {
            return redirect()
                ->route('pages.seo-reports.show', ['id' => $project->id])
                ->with('error', __('Report not found'));
        }

        // Keep previous snapshot as an archived version before overwrite.
        if ($this->isReportReady($report) && !empty($report->snapshot_json)) {
            $archive = $report->replicate(['public_token', 'approved_at']);
            $archive->archived_from_report_id = (int) $report->id;
            $archive->public_token = Str::random(40);
            $archive->public_pin = $report->public_pin;
            $archive->status = SeoReport::STATUS_READY;
            $snap = is_array($archive->snapshot_json) ? $archive->snapshot_json : [];
            $snap['version_meta'] = [
                'archived_from' => (int) $report->id,
                'archived_at' => now()->toIso8601String(),
            ];
            $archive->snapshot_json = $snap;
            $archive->save();
        }

        $report->status = SeoReport::STATUS_GENERATING;
        $report->fail_reason = null;
        $report->approved_at = null;
        $report->save();
        $this->dispatchGenerate($report);

        return redirect()
            ->route('pages.seo-reports.report', ['id' => $project->id, 'reportId' => $report->id])
            ->with('success', __('SEO report generation started'));
    }

    /**
     * @return View|RedirectResponse
     */
    public function compare(Request $request, int $id)
    {
        $project = $this->findAccessibleProject($id);
        if (!$project) {
            return redirect()->route('pages.seo-reports')->with('error', __('Project not found'));
        }

        $ready = SeoReport::query()
            ->where('project_id', $project->id)
            ->whereIn('status', [SeoReport::STATUS_READY, SeoReport::STATUS_APPROVED])
            ->whereNull('archived_from_report_id')
            ->orderByDesc('period_to')
            ->orderByDesc('id')
            ->limit(40)
            ->get();

        $leftId = (int) $request->input('a');
        $rightId = (int) $request->input('b');
        $left = $leftId > 0 ? $ready->firstWhere('id', $leftId) : null;
        $right = $rightId > 0 ? $ready->firstWhere('id', $rightId) : null;
        if (!$left && $ready->count() >= 1) {
            $left = $ready->get(0);
        }
        if (!$right && $ready->count() >= 2) {
            $right = $ready->get(1);
        }

        return view('pages.seo-reports-compare', [
            'project' => $project,
            'readyReports' => $ready,
            'left' => $left,
            'right' => $right,
            'leftSnapshot' => $left && is_array($left->snapshot_json) ? $left->snapshot_json : [],
            'rightSnapshot' => $right && is_array($right->snapshot_json) ? $right->snapshot_json : [],
        ]);
    }

    /**
     * @return BinaryFileResponse|RedirectResponse|\Illuminate\Http\Response
     */
    public function positionsCsv(int $id, int $reportId)
    {
        $project = $this->findAccessibleProject($id);
        if (!$project) {
            return redirect()->route('pages.seo-reports')->with('error', __('Project not found'));
        }
        $report = $this->findReportOrFail($project, $reportId);
        if (!$report || !$this->isReportReady($report)) {
            return redirect()
                ->route('pages.seo-reports.report', ['id' => $project->id, 'reportId' => $reportId])
                ->with('error', __('Report is not ready yet'));
        }

        $snapshot = is_array($report->snapshot_json) ? $report->snapshot_json : [];
        $positions = is_array($snapshot['positions'] ?? null) ? $snapshot['positions'] : [];

        $fh = fopen('php://temp', 'r+');
        fputcsv($fh, ['bucket', 'query', 'engine', 'pos_from', 'pos_to', 'delta', 'url']);
        foreach ($positions['phrases']['improved'] ?? [] as $row) {
            fputcsv($fh, [
                'improved',
                $row['query'] ?? '',
                $row['engine'] ?? '',
                $row['pos_from'] ?? '',
                $row['pos_to'] ?? '',
                $row['delta'] ?? '',
                $row['url'] ?? '',
            ]);
        }
        foreach ($positions['phrases']['worsened'] ?? [] as $row) {
            fputcsv($fh, [
                'worsened',
                $row['query'] ?? '',
                $row['engine'] ?? '',
                $row['pos_from'] ?? '',
                $row['pos_to'] ?? '',
                $row['delta'] ?? '',
                $row['url'] ?? '',
            ]);
        }
        rewind($fh);
        $csv = stream_get_contents($fh) ?: '';
        fclose($fh);

        $filename = 'positions-' . preg_replace('/[^a-z0-9\-\.]+/i', '-', $project->domain)
            . '-' . optional($report->period_to)->format('Y-m') . '.csv';

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
        ]);
    }

    public function reportStatus(int $id, int $reportId): JsonResponse
    {
        $project = $this->findAccessibleProject($id);
        if (!$project) {
            return response()->json(['ok' => false], 404);
        }

        $report = SeoReport::query()
            ->where('project_id', $project->id)
            ->where('id', $reportId)
            ->first();
        if (!$report) {
            return response()->json(['ok' => false], 404);
        }

        $snapshot = is_array($report->snapshot_json) ? $report->snapshot_json : [];

        return response()->json([
            'ok' => true,
            'status' => $report->status,
            'label' => $report->statusLabel(),
            'fail_reason' => $report->fail_reason,
            'progress' => $snapshot['progress'] ?? new \stdClass(),
            'ready' => in_array($report->status, [SeoReport::STATUS_READY, SeoReport::STATUS_APPROVED], true),
            'failed' => $report->status === SeoReport::STATUS_FAILED,
        ]);
    }

    /**
     * @return Response|RedirectResponse
     */
    public function pdf(int $id, int $reportId)
    {
        $project = $this->findAccessibleProject($id);
        if (!$project) {
            return redirect()->route('pages.seo-reports')->with('error', __('Project not found'));
        }

        $report = $this->findReportOrFail($project, $reportId);
        if (!$report) {
            return redirect()
                ->route('pages.seo-reports.show', ['id' => $project->id])
                ->with('error', __('Report not found'));
        }
        if (!$this->isReportReady($report)) {
            return redirect()
                ->route('pages.seo-reports.report', ['id' => $project->id, 'reportId' => $report->id])
                ->with('error', __('Report is not ready yet'));
        }

        $pdf = $this->export->makePdf($project, $report);

        return $pdf->download($this->export->pdfFilename($project, $report));
    }

    /**
     * @return BinaryFileResponse|RedirectResponse
     */
    public function downloadPack(int $id, int $reportId)
    {
        $project = $this->findAccessibleProject($id);
        if (!$project) {
            return redirect()->route('pages.seo-reports')->with('error', __('Project not found'));
        }

        $report = $this->findReportOrFail($project, $reportId);
        if (!$report || !$this->isReportReady($report)) {
            return redirect()
                ->route('pages.seo-reports.report', ['id' => $project->id, 'reportId' => $reportId])
                ->with('error', __('Report is not ready yet'));
        }

        try {
            $pack = $this->export->buildPack($project, $report);
        } catch (\Throwable $e) {
            return redirect()
                ->route('pages.seo-reports.report', ['id' => $project->id, 'reportId' => $reportId])
                ->with('error', __('Could not build report pack'));
        }

        return response()
            ->download($pack['path'], $pack['filename'], ['Content-Type' => 'application/zip'])
            ->deleteFileAfterSend(true);
    }

    public function sendEmail(Request $request, int $id, int $reportId): RedirectResponse
    {
        $project = $this->findAccessibleProject($id);
        if (!$project) {
            return redirect()->route('pages.seo-reports')->with('error', __('Project not found'));
        }
        if ($deny = $this->denyReadOnly($project)) {
            return $deny;
        }

        $report = $this->findReportOrFail($project, $reportId);
        if (!$report || !$this->isReportReady($report)) {
            return redirect()
                ->route('pages.seo-reports.report', ['id' => $project->id, 'reportId' => $reportId])
                ->with('error', __('Report is not ready yet'));
        }

        $emailsRaw = (string) $request->input('emails', '');
        $emails = preg_split('/[\s,;]+/', $emailsRaw) ?: [];
        $emails = array_values(array_unique(array_filter(array_map(static function ($e) {
            $e = trim(mb_strtolower((string) $e));

            return filter_var($e, FILTER_VALIDATE_EMAIL) ? $e : null;
        }, $emails))));

        if ($emails === []) {
            return redirect()
                ->route('pages.seo-reports.report', ['id' => $project->id, 'reportId' => $report->id])
                ->with('error', __('Enter at least one email'));
        }

        $report->ensurePublicToken();
        $publicUrl = route('seo-reports.public', ['token' => $report->public_token]);
        $messageText = trim((string) $request->input('message', '')) ?: null;
        $sender = Auth::user();
        $senderName = $sender
            ? (trim(($sender->name ?? '') . ' ' . ($sender->last_name ?? '')) ?: $sender->email)
            : null;

        foreach ($emails as $email) {
            Mail::to($email)->send(new SeoReportShareMail(
                $project,
                $report,
                $publicUrl,
                $messageText,
                $senderName
            ));
        }

        return redirect()
            ->route('pages.seo-reports.report', ['id' => $project->id, 'reportId' => $report->id])
            ->with('success', __('Report link sent'));
    }

    private function findReportOrFail(SeoReportProject $project, int $reportId): ?SeoReport
    {
        return SeoReport::query()
            ->where('project_id', $project->id)
            ->where('id', $reportId)
            ->first();
    }

    private function isReportReady(SeoReport $report): bool
    {
        return in_array($report->status, [SeoReport::STATUS_READY, SeoReport::STATUS_APPROVED], true);
    }

    private function dispatchGenerate(SeoReport $report): void
    {
        $job = new GenerateSeoReportJob((int) $report->id);
        if (config('seo-reports.sync') || config('queue.default') === 'sync') {
            // Локально / без воркера — сразу в запросе
            $this->dispatchNow($job);
            return;
        }

        $this->dispatch($job);
    }

    public function updateTexts(Request $request, int $id, int $reportId): RedirectResponse
    {
        $project = $this->findAccessibleProject($id);
        if (!$project) {
            return redirect()->route('pages.seo-reports')->with('error', __('Project not found'));
        }
        if ($deny = $this->denyReadOnly($project)) {
            return $deny;
        }

        $report = SeoReport::query()
            ->where('project_id', $project->id)
            ->where('id', $reportId)
            ->first();
        if (!$report) {
            return redirect()
                ->route('pages.seo-reports.show', ['id' => $project->id])
                ->with('error', __('Report not found'));
        }

        $report->summary_text = trim((string) $request->input('summary_text', '')) ?: null;
        $report->work_done_text = trim((string) $request->input('work_done_text', '')) ?: null;
        $report->work_plan_text = trim((string) $request->input('work_plan_text', '')) ?: null;
        $report->include_audit_pages = $request->boolean('include_audit_pages');

        $comments = is_array($report->comments_json) ? $report->comments_json : [];
        $comments['traffic'] = trim((string) $request->input('comment_traffic', '')) ?: null;
        $comments['positions'] = trim((string) $request->input('comment_positions', '')) ?: null;
        $comments['conversions'] = trim((string) $request->input('comment_conversions', '')) ?: null;
        $comments['gsc'] = trim((string) $request->input('comment_gsc', '')) ?: null;
        $comments['webmaster'] = trim((string) $request->input('comment_webmaster', '')) ?: null;
        $comments['recommendations'] = trim((string) $request->input('recommendations_text', '')) ?: null;
        $workflow = (string) $request->input('workflow_status', '');
        if (in_array($workflow, ['draft', 'review', 'client'], true)) {
            $comments['workflow_status'] = $workflow;
        }
        $report->comments_json = $comments;
        $report->save();

        return redirect()
            ->route('pages.seo-reports.report', ['id' => $project->id, 'reportId' => $report->id])
            ->with('success', __('Saved'));
    }

    public function batchGenerate(Request $request): RedirectResponse
    {
        $userId = (int) Auth::id();
        if ($blocked = $this->tariffBlocksGeneration($userId)) {
            return $blocked;
        }
        $ids = $request->input('project_ids', []);
        if (!is_array($ids) || $ids === []) {
            return redirect()->route('pages.seo-reports')->with('error', __('Select projects'));
        }
        $ids = array_values(array_filter(array_map('intval', $ids)));

        $count = 0;
        $projects = SeoReportProject::query()
            ->where('user_id', $userId)
            ->where('status', 'active')
            ->whereIn('id', $ids)
            ->get();

        foreach ($projects as $project) {
            $settings = method_exists($project, 'reportSettings') ? $project->reportSettings() : (is_array($project->settings_json) ? $project->settings_json : []);
            // Batch: always previous calendar month as report period; compare from template settings.
            [$from, $to, $cFrom, $cTo] = SeoReportPeriodResolver::resolve($settings, [
                'period_preset' => SeoReportPeriodResolver::PERIOD_PREV_MONTH,
            ]);
            $exists = SeoReport::query()
                ->where('project_id', $project->id)
                ->whereDate('period_from', $from->toDateString())
                ->whereDate('period_to', $to->toDateString())
                ->whereNull('archived_from_report_id')
                ->whereIn('status', [
                    SeoReport::STATUS_READY,
                    SeoReport::STATUS_APPROVED,
                    SeoReport::STATUS_GENERATING,
                ])
                ->exists();
            if ($exists && !$request->boolean('force')) {
                continue;
            }

            $report = SeoReport::query()->create([
                'project_id' => $project->id,
                'user_id' => $userId,
                'status' => SeoReport::STATUS_GENERATING,
                'period_from' => $from,
                'period_to' => $to,
                'compare_from' => $cFrom,
                'compare_to' => $cTo,
                'section_states' => $this->buildInitialSectionStates($project),
            ]);
            $report->ensurePublicToken();
            $this->dispatchGenerate($report);
            $count++;
        }

        return redirect()
            ->route('pages.seo-reports')
            ->with('success', __('Batch generate started') . ': ' . $count);
    }

    public function createDemo(Request $request): RedirectResponse
    {
        $userId = (int) Auth::id();
        $projectId = (int) $request->input('project_id');
        $project = $this->findOwnedProject($projectId);
        if (!$project) {
            return redirect()->route('pages.seo-reports')->with('error', __('Project not found'));
        }

        $preset = (string) $request->input('template', 'seo_only');
        if (!in_array($preset, ['seo_only', 'seo_ads', 'complex'], true)) {
            $preset = 'seo_only';
        }
        $demo = app(SeoReportPresetDemoFactory::class)->make($preset);

        $from = Carbon::today()->subMonthNoOverflow()->startOfMonth();
        $to = $from->copy()->endOfMonth()->startOfDay();
        $report = SeoReport::query()->create([
            'project_id' => $project->id,
            'user_id' => $userId,
            'status' => SeoReport::STATUS_READY,
            'period_from' => $from,
            'period_to' => $to,
            'compare_from' => $from->copy()->subMonthNoOverflow()->startOfMonth(),
            'compare_to' => $from->copy()->subMonthNoOverflow()->endOfMonth()->startOfDay(),
            'section_states' => $this->buildInitialSectionStates($project),
            'summary_text' => $demo['report']->summary_text,
            'work_done_text' => $demo['report']->work_done_text,
            'work_plan_text' => $demo['report']->work_plan_text,
            'generated_at' => now(),
            'comments_json' => ['workflow_status' => 'client'],
        ]);
        $report->ensurePublicToken();
        $snap = $demo['snapshot'];
        $snap['cover']['title'] = 'SEO-отчёт · ' . $project->domain;
        $snap['cover']['domain'] = $project->domain;
        $snap['published_at'] = now()->toIso8601String();
        $snap['is_demo'] = true;
        $report->snapshot_json = $snap;
        $report->save();

        return redirect()
            ->route('pages.seo-reports.report', ['id' => $project->id, 'reportId' => $report->id])
            ->with('success', __('Demo report created'));
    }

    /**
     * Полноценный HTML демо-отчёт по пресету (без записи в БД).
     */
    public function presetDemo(string $preset): View
    {
        if (!in_array($preset, ['seo_only', 'seo_ads', 'complex'], true)) {
            abort(404);
        }

        $demo = app(SeoReportPresetDemoFactory::class)->make($preset);

        return view('pages.seo-reports-preset-demo', [
            'project' => $demo['project'],
            'report' => $demo['report'],
            'snapshot' => $demo['snapshot'],
            'sections' => $demo['sections'],
            'preset' => $demo['preset'],
            'presetTitle' => $demo['preset_title'],
            'templateId' => null,
        ]);
    }

    /**
     * HTML демо по конкретному шаблону (секции + брендинг шаблона).
     *
     * @return View|RedirectResponse
     */
    public function templateDemo(int $id)
    {
        $template = $this->findOwnedTemplate($id);
        if (!$template) {
            return redirect()->route('pages.seo-reports.templates')->with('error', __('Template not found'));
        }

        $demo = app(SeoReportPresetDemoFactory::class)->makeFromTemplate($template);

        return view('pages.seo-reports-preset-demo', [
            'project' => $demo['project'],
            'report' => $demo['report'],
            'snapshot' => $demo['snapshot'],
            'sections' => $demo['sections'],
            'preset' => $demo['preset'],
            'presetTitle' => $demo['preset_title'],
            'templateId' => $demo['template_id'],
        ]);
    }

    public function updateShare(Request $request, int $id, int $reportId): RedirectResponse
    {
        $project = $this->findAccessibleProject($id);
        if (!$project) {
            return redirect()->route('pages.seo-reports')->with('error', __('Project not found'));
        }
        if ($deny = $this->denyReadOnly($project)) {
            return $deny;
        }

        $report = SeoReport::query()
            ->where('project_id', $project->id)
            ->where('id', $reportId)
            ->first();
        if (!$report) {
            return redirect()
                ->route('pages.seo-reports.show', ['id' => $project->id])
                ->with('error', __('Report not found'));
        }

        $report->ensurePublicToken();
        $report->public_pin = $this->normalizePin($request->input('public_pin'));
        $report->save();

        return redirect()
            ->route('pages.seo-reports.report', ['id' => $project->id, 'reportId' => $report->id])
            ->with('success', __('Public link settings saved'));
    }

    /**
     * @return View|RedirectResponse
     */
    public function showReport(int $id, int $reportId)
    {
        $project = $this->findAccessibleProject($id);
        if (!$project) {
            return redirect()->route('pages.seo-reports')->with('error', __('Project not found'));
        }

        $report = SeoReport::query()
            ->where('project_id', $project->id)
            ->where('id', $reportId)
            ->first();
        if (!$report) {
            return redirect()
                ->route('pages.seo-reports.show', ['id' => $project->id])
                ->with('error', __('Report not found'));
        }

        $states = is_array($report->section_states) ? $report->section_states : [];
        $settings = method_exists($project, 'reportSettings') ? $project->reportSettings() : (is_array($project->settings_json) ? $project->settings_json : []);
        $catalog = SeoReportSectionRegistry::all();
        $sections = [];
        foreach (SeoReportSectionRegistry::orderedKeys($settings) as $key) {
            $meta = $catalog[$key] ?? null;
            if (!$meta) {
                continue;
            }
            $state = isset($states[$key]) && is_array($states[$key]) ? $states[$key] : [];
            $enabled = array_key_exists('enabled', $state)
                ? (bool) $state['enabled']
                : !empty($project->resolvedSectionToggles()[$key]);
            $sourceStatus = (string) ($state['source_status'] ?? SeoReportSectionRegistry::SOURCE_STATUS_NOT_CONNECTED);
            $sections[] = [
                'key' => $key,
                'title' => $meta['title'],
                'group' => $meta['group'],
                'enabled' => $enabled,
                'source_status' => $sourceStatus,
                'client_visible' => SeoReportSectionRegistry::visibleForClient($enabled, $sourceStatus),
                'message' => $state['message'] ?? null,
            ];
        }

        $kpiHistoryReports = SeoReport::query()
            ->where('project_id', $project->id)
            ->whereIn('status', [SeoReport::STATUS_READY, SeoReport::STATUS_APPROVED])
            ->whereNull('archived_from_report_id')
            ->orderByDesc('period_to')
            ->limit(6)
            ->get(['id', 'period_to', 'snapshot_json']);

        return view('pages.seo-reports-report', [
            'project' => $project,
            'report' => $report,
            'sections' => $sections,
            'snapshot' => is_array($report->snapshot_json) ? $report->snapshot_json : [],
            'kpiHistoryReports' => $kpiHistoryReports,
            'canEdit' => $project->canEditBy((int) Auth::id()),
            'isOwner' => $project->isOwnedBy((int) Auth::id()),
            'publicUrl' => $report->public_token
                ? route('seo-reports.public', ['token' => $report->public_token])
                : null,
            'presentUrl' => $report->public_token
                ? route('seo-reports.public.present', ['token' => $report->public_token])
                : null,
            'statusUrl' => route('pages.seo-reports.report.status', [
                'id' => $project->id,
                'reportId' => $report->id,
            ]),
            'pdfUrl' => route('pages.seo-reports.report.pdf', [
                'id' => $project->id,
                'reportId' => $report->id,
            ]),
            'qrUrl' => $report->public_token
                ? ('https://api.qrserver.com/v1/create-qr-code/?size=140x140&data='
                    . rawurlencode(route('seo-reports.public', ['token' => $report->public_token])))
                : null,
            'packUrl' => route('pages.seo-reports.report.pack', [
                'id' => $project->id,
                'reportId' => $report->id,
            ]),
            'phraseLibrary' => SeoReportPhraseLibrary::groups(),
        ]);
    }

    public function publish(int $id, int $reportId): RedirectResponse
    {
        $project = $this->findAccessibleProject($id);
        if (!$project) {
            return redirect()->route('pages.seo-reports')->with('error', __('Project not found'));
        }
        if ($deny = $this->denyReadOnly($project)) {
            return $deny;
        }
        $report = $this->findReportOrFail($project, $reportId);
        if (!$report || !$this->isReportReady($report)) {
            return redirect()
                ->route('pages.seo-reports.report', ['id' => $project->id, 'reportId' => $reportId])
                ->with('error', __('Report is not ready yet'));
        }

        $snap = is_array($report->snapshot_json) ? $report->snapshot_json : [];
        $snap['published_at'] = now()->toIso8601String();
        $report->snapshot_json = $snap;
        $report->ensurePublicToken();
        $report->save();

        return redirect()
            ->route('pages.seo-reports.report', ['id' => $project->id, 'reportId' => $report->id])
            ->with('success', __('Report published'));
    }

    public function cloneReport(int $id, int $reportId): RedirectResponse
    {
        $project = $this->findAccessibleProject($id);
        if (!$project) {
            return redirect()->route('pages.seo-reports')->with('error', __('Project not found'));
        }
        if ($deny = $this->denyReadOnly($project)) {
            return $deny;
        }
        $source = $this->findReportOrFail($project, $reportId);
        if (!$source) {
            return redirect()
                ->route('pages.seo-reports.show', ['id' => $project->id])
                ->with('error', __('Report not found'));
        }

        $settings = method_exists($project, 'reportSettings')
            ? $project->reportSettings()
            : (is_array($project->settings_json) ? $project->settings_json : []);
        [$from, $to, $cFrom, $cTo] = SeoReportPeriodResolver::resolve($settings);

        $report = SeoReport::query()->create([
            'project_id' => $project->id,
            'user_id' => (int) Auth::id(),
            'status' => SeoReport::STATUS_GENERATING,
            'period_from' => $from,
            'period_to' => $to,
            'compare_from' => $cFrom,
            'compare_to' => $cTo,
            'section_states' => $this->buildInitialSectionStates($project),
            'summary_text' => $source->summary_text,
            'work_done_text' => $source->work_done_text,
            'work_plan_text' => $source->work_plan_text,
            'include_audit_pages' => (bool) $source->include_audit_pages,
            'comments_json' => $source->comments_json,
            'public_pin' => $source->public_pin,
        ]);
        $report->ensurePublicToken();
        $project->touch();
        $this->dispatchGenerate($report);

        return redirect()
            ->route('pages.seo-reports.report', ['id' => $project->id, 'reportId' => $report->id])
            ->with('success', __('Report cloned with new period'));
    }

    public function archive(int $id): RedirectResponse
    {
        $project = $this->findOwnedProject($id);
        if (!$project) {
            return redirect()->route('pages.seo-reports')->with('error', __('Project not found'));
        }

        $project->status = 'archived';
        $project->save();

        return redirect()
            ->route('pages.seo-reports')
            ->with('success', __('SEO report project archived'));
    }

    public function restore(int $id): RedirectResponse
    {
        $project = $this->findOwnedProject($id);
        if (!$project) {
            return redirect()->route('pages.seo-reports')->with('error', __('Project not found'));
        }

        $project->status = 'active';
        $project->save();

        return redirect()
            ->route('pages.seo-reports.show', ['id' => $project->id])
            ->with('success', __('SEO report project restored'));
    }

    /**
     * @return list<string>
     */
    private function generationWarnings(SeoReportProject $project): array
    {
        $warnings = [];
        $settings = method_exists($project, 'reportSettings') ? $project->reportSettings() : (is_array($project->settings_json) ? $project->settings_json : []);
        if (!$project->metrika_counter_id) {
            $warnings[] = __('Yandex Metrika is not connected');
        }
        if (!$project->monitoring_project_id) {
            $warnings[] = __('Monitoring project is not linked');
        }
        $goalIds = isset($settings['metrika_goal_ids']) && is_array($settings['metrika_goal_ids'])
            ? $settings['metrika_goal_ids']
            : [];
        if ($project->metrika_counter_id && $goalIds === [] && !empty($project->resolvedSectionToggles()['conversions'])) {
            $warnings[] = __('Select Metrika goals in project settings');
        }
        $kpi = SeoReportKpiGoals::fromSettings($settings);
        $hasKpi = false;
        foreach ($kpi as $g) {
            if (!empty($g['enabled'])) {
                $hasKpi = true;
                break;
            }
        }
        if (!$hasKpi) {
            $warnings[] = __('No KPI goals');
        }
        $toggles = $project->resolvedSectionToggles();
        foreach (['direct' => __('Yandex Direct is not connected — open settings after OAuth is available'),
            'google_ads' => __('Google Ads is not connected — cabinet OAuth will be added later'),
            'vk_ads' => __('VK Ads is not connected')] as $key => $msg) {
            if (!empty($toggles[$key])) {
                $warnings[] = $msg;
            }
        }

        return $warnings;
    }

    /**
     * @return array<string,mixed>
     */
    private function demoSnapshot(SeoReportProject $project, SeoReport $report): array
    {
        $series = [];
        $day = optional($report->period_from)->copy() ?: Carbon::today()->startOfMonth();
        $end = optional($report->period_to)->copy() ?: Carbon::today();
        $i = 0;
        while ($day->lte($end) && $i < 31) {
            $series[$day->format('Y-m-d')] = 120 + ($i % 7) * 18 + ($i * 3);
            $day->addDay();
            $i++;
        }

        return [
            'cover' => [
                'title' => 'SEO-отчёт · ' . $project->domain,
                'period_label' => optional($report->period_from)->format('d.m.Y')
                    . ' — ' . optional($report->period_to)->format('d.m.Y'),
                'agency' => [
                    'name' => $project->brandingAgencyName(),
                    'brand_color' => SeoReportBrandColor::normalize($project->brandingColor()),
                ],
                'manager' => [
                    'name' => $project->brandingManagerName(),
                    'email' => $project->brandingManagerEmail(),
                    'phone' => $project->brandingManagerPhone(),
                ],
            ],
            'quality' => 'partial',
            'progress' => ['metrika' => 'ok', 'monitoring' => 'ok'],
            'traffic' => [
                'mode' => 'all',
                'kpis' => [
                    'visits' => ['value' => 12450, 'delta_pct' => 8.4],
                    'users' => ['value' => 9820, 'delta_pct' => 6.1],
                    'bounce_rate' => ['value' => 34.2, 'delta_pct' => -2.1],
                    'page_depth' => ['value' => 2.4, 'delta_pct' => 1.2],
                    'avg_visit_duration' => ['value' => 145, 'delta_pct' => 3.0],
                ],
                'series_users' => $series,
                'channels' => [
                    ['name' => 'Search engine traffic', 'visits' => 7200],
                    ['name' => 'Direct traffic', 'visits' => 2100],
                    ['name' => 'Social network traffic', 'visits' => 980],
                ],
                'landings' => [
                    ['name' => '/', 'visits' => 3200, 'visits_delta_pct' => 12],
                    ['name' => '/services', 'visits' => 1450, 'visits_delta_pct' => 28],
                ],
                'landings_social' => [
                    ['name' => '/promo', 'visits' => 420],
                ],
                'ecommerce' => [
                    'available' => false,
                    'note' => __('Ecommerce metrics require Metrika ecommerce tracking'),
                ],
            ],
            'positions' => [
                'summary' => ['top3' => 12, 'top10' => 48, 'top30' => 120, 'top100' => 210, 'diff_top10' => '+6'],
                'dynamics' => ['improved' => 34, 'unchanged' => 80, 'worsened' => 18, 'pairs' => true],
                'top_baskets' => [
                    ['label' => 'TOP-10', 'value' => 48, 'diff' => '+6'],
                    ['label' => 'TOP-30', 'value' => 120, 'diff' => '+11'],
                ],
                'groups' => [
                    ['id' => 1, 'name' => 'Коммерция', 'words' => 80, 'top3' => 12, 'top10' => 28, 'top30' => 55, 'top100' => 72],
                    ['id' => 2, 'name' => 'Инфо', 'words' => 40, 'top3' => 6, 'top10' => 14, 'top30' => 26, 'top100' => 35],
                ],
                'competitors' => [
                    'count' => 2,
                    'urls' => ['competitor-a.example', 'competitor-b.example'],
                ],
                'note' => __('Demo data'),
            ],
            'conversions' => [
                'goals' => [[
                    'id' => 1,
                    'name' => 'Заявка',
                    'reaches' => ['value' => 186, 'delta_pct' => 4.2],
                    'conversion_rate' => ['value' => 1.5, 'delta_pct' => -0.2],
                    'cost_per_conversion' => null,
                ]],
                'social_goals' => [[
                    'id' => 1,
                    'name' => 'Заявка',
                    'reaches' => 12,
                    'conversion_rate' => 1.1,
                ]],
            ],
            'insights' => [
                'Визиты за период: 12 450 (+8,4% к прошлому периоду)',
                'Позиции: ↑34 / →80 / ↓18 запросов',
            ],
            'recommendations' => [
                ['priority' => 'P2', 'text' => 'Быстрые победы: усилить title на запросах 8–20.'],
                ['priority' => 'P3', 'text' => 'Проверить конверсию посадочной /services.'],
            ],
            'scorecard' => [
                ['key' => 'visits', 'label' => __('Visits'), 'value' => '12 450', 'delta' => '+8,4%', 'delta_class' => 'is-up'],
                ['key' => 'top10', 'label' => 'TOP-10', 'value' => '48', 'delta' => '+6', 'delta_class' => 'is-up'],
            ],
            'requires_publish' => false,
        ];
    }

    private function findOwnedProject(int $id): ?SeoReportProject
    {
        return SeoReportProject::query()
            ->where('id', $id)
            ->where('user_id', (int) Auth::id())
            ->first();
    }

    private function findOwnedTemplate(int $id): ?SeoReportTemplate
    {
        return SeoReportTemplate::query()
            ->where('id', $id)
            ->where('user_id', (int) Auth::id())
            ->first();
    }

    private function findAccessibleProject(int $id): ?SeoReportProject
    {
        $userId = (int) Auth::id();
        $project = SeoReportProject::query()->where('id', $id)->first();
        if (!$project || !$project->isAccessibleBy($userId)) {
            return null;
        }

        return $project;
    }

    private function denyReadOnly(SeoReportProject $project): ?RedirectResponse
    {
        if ($project->canEditBy((int) Auth::id())) {
            return null;
        }

        return redirect()
            ->route('pages.seo-reports.show', ['id' => $project->id])
            ->with('error', __('Read-only access'));
    }

    public function share(Request $request, int $id): RedirectResponse
    {
        $project = $this->findOwnedProject($id);
        if (!$project) {
            return redirect()->route('pages.seo-reports')->with('error', __('Project not found'));
        }

        $email = trim(mb_strtolower((string) $request->input('email', '')));
        $role = $request->input('role') === SeoReportProject::SHARE_ROLE_EDIT
            ? SeoReportProject::SHARE_ROLE_EDIT
            : SeoReportProject::SHARE_ROLE_READ;

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return redirect()
                ->route('pages.seo-reports.show', ['id' => $project->id])
                ->with('error', __('Enter a valid email'));
        }

        $user = User::query()->where('email', $email)->first();
        if (!$user) {
            return redirect()
                ->route('pages.seo-reports.show', ['id' => $project->id])
                ->with('error', __('User with this email not found'));
        }
        if ((int) $user->id === (int) $project->user_id) {
            return redirect()
                ->route('pages.seo-reports.show', ['id' => $project->id])
                ->with('error', __('Cannot share with project owner'));
        }

        if (!\Illuminate\Support\Facades\Schema::hasTable('seo_report_project_user')) {
            return redirect()
                ->route('pages.seo-reports.show', ['id' => $project->id])
                ->with('error', __('Sharing is unavailable until migration is applied'));
        }

        $project->sharedUsers()->syncWithoutDetaching([
            $user->id => ['role' => $role],
        ]);
        Mail::to($user)->send(new SeoReportProjectShareMail($project, $role));

        return redirect()
            ->route('pages.seo-reports.show', ['id' => $project->id])
            ->with('success', __('Access granted'));
    }

    public function unshare(Request $request, int $id): RedirectResponse
    {
        $project = $this->findOwnedProject($id);
        if (!$project) {
            return redirect()->route('pages.seo-reports')->with('error', __('Project not found'));
        }
        $userId = (int) $request->input('user_id');
        if ($userId > 0 && \Illuminate\Support\Facades\Schema::hasTable('seo_report_project_user')) {
            $project->sharedUsers()->detach($userId);
        }

        return redirect()
            ->route('pages.seo-reports.show', ['id' => $project->id])
            ->with('success', __('Access revoked'));
    }

    public function assignTeam(Request $request, int $id): \Symfony\Component\HttpFoundation\Response
    {
        $authId = (int) Auth::id();
        $wantsJson = $request->expectsJson() || $request->ajax();
        $project = $this->findAccessibleProject($id);
        if (!$project || !$project->canEditBy($authId)) {
            if ($wantsJson) {
                return response()->json(['ok' => false, 'message' => __('Project not found')], 422);
            }

            return redirect()->route('pages.seo-reports')->with('error', __('Project not found'));
        }
        if (!SeoReportProject::teamColumnReady()) {
            if ($wantsJson) {
                return response()->json(['ok' => false, 'message' => __('Teams are not available')], 422);
            }

            return redirect()
                ->route('pages.seo-reports.show', ['id' => $project->id])
                ->with('error', __('Teams are not available'));
        }

        $teamId = (int) $request->input('team_id', 0);
        $toProfile = (string) $request->input('return_to') === 'profile';
        $back = $toProfile
            ? redirect()->to(route('profile.index') . '#team')
            : redirect()->route('pages.seo-reports.show', ['id' => $project->id]);

        if ($teamId < 1) {
            $project->team_id = null;
            $project->save();
            $msg = __('Team detached from report project');
            if ($wantsJson) {
                return response()->json(['ok' => true, 'message' => $msg]);
            }

            return $back->with($toProfile ? 'status' : 'success', $msg);
        }

        $team = app(SeoChecklistService::class)->findAccessibleTeam($authId, $teamId);
        if (!$team) {
            if ($wantsJson) {
                return response()->json(['ok' => false, 'message' => __('Team not found')], 422);
            }

            return $back->with('error', __('Team not found'));
        }

        $project->team_id = $team->id;
        $project->save();
        $msg = __('Team assigned to report project');
        if ($wantsJson) {
            return response()->json(['ok' => true, 'message' => $msg]);
        }

        return $back->with($toProfile ? 'status' : 'success', $msg);
    }

    /**
     * @param array<int, string> $exclude
     * @return array<int, string>
     */
    private function availableDomains(int $userId, array $exclude): array
    {
        $excludeMap = [];
        foreach ($exclude as $raw) {
            $d = HomeUserSites::normalizeDomain((string) $raw);
            if ($d !== '') {
                $excludeMap[$d] = true;
            }
        }

        $seen = [];
        $out = [];
        $add = static function (string $raw) use (&$seen, &$out, $excludeMap): void {
            $domain = HomeUserSites::normalizeDomain($raw);
            if ($domain === '' || isset($seen[$domain]) || isset($excludeMap[$domain])) {
                return;
            }
            $seen[$domain] = true;
            $out[] = $domain;
        };

        // Активные + скрытые/архив с главной — иначе домен из мониторинга «пропадает» из селекта.
        $sitesPayload = HomeUserSites::forUser($userId, false);
        foreach (['sites', 'archived', 'hidden'] as $bucket) {
            foreach (($sitesPayload[$bucket] ?? []) as $site) {
                $add((string) ($site['domain'] ?? ''));
            }
        }

        // Явно домены проектов мониторинга (даже если HomeUserSites их отфильтровал).
        foreach (SeoReportBindings::monitoringOptionsForUser($userId) as $option) {
            $add((string) ($option['domain'] ?? ''));
        }

        natcasesort($out);

        return array_values($out);
    }

    private function guessSourceStatus(SeoReportProject $project, string $source): string
    {
        if ($source === 'manual' || $source === 'computed') {
            return SeoReportSectionRegistry::SOURCE_STATUS_MANUAL;
        }
        if ($source === 'metrika') {
            return $project->metrika_counter_id
                ? SeoReportSectionRegistry::SOURCE_STATUS_OK
                : SeoReportSectionRegistry::SOURCE_STATUS_NOT_CONNECTED;
        }
        if ($source === 'monitoring') {
            return $project->monitoring_project_id
                ? SeoReportSectionRegistry::SOURCE_STATUS_OK
                : SeoReportSectionRegistry::SOURCE_STATUS_NOT_CONNECTED;
        }
        if (in_array($source, ['seo_checklist', 'site_audit', 'relevance', 'site_monitoring'], true)) {
            return $this->guessTitloModuleStatus($project, $source);
        }
        if ($source === 'gsc' || $source === 'webmaster') {
            $settings = method_exists($project, 'reportSettings') ? $project->reportSettings() : (is_array($project->settings_json) ? $project->settings_json : []);
            $import = $settings[$source . '_import'] ?? null;
            if (is_array($import) && (!empty($import['queries']) || !empty($import['pages']) || !empty($import['kpis']))) {
                return SeoReportSectionRegistry::SOURCE_STATUS_OK;
            }
            $property = $source === 'gsc'
                ? trim((string) ($settings['gsc_property'] ?? ''))
                : trim((string) ($settings['webmaster_host'] ?? ''));
            if ($property === '' && $source === 'webmaster') {
                $property = (string) (SeoReportBindings::resolveWebmasterHost(
                    (int) $project->user_id,
                    (string) $project->domain
                ) ?: '');
            }
            if ($property === '' && $source === 'gsc') {
                $property = (string) (SeoReportBindings::resolveGscProperty(
                    (int) $project->user_id,
                    (string) $project->domain
                ) ?: '');
            }
            if ($property !== '') {
                return SeoReportSectionRegistry::SOURCE_STATUS_OK;
            }
        }
        if (in_array($source, ['vk_ads', 'vk_smm'], true)) {
            $settings = method_exists($project, 'reportSettings') ? $project->reportSettings() : (is_array($project->settings_json) ? $project->settings_json : []);
            $import = $settings[$source . '_import'] ?? null;
            if (is_array($import) && (
                !empty($import['kpis'])
                || !empty($import['campaigns'])
                || !empty($import['ads'])
                || !empty($import['top_posts'])
            )) {
                return SeoReportSectionRegistry::SOURCE_STATUS_OK;
            }
            if ($source === 'vk_smm'
                && trim((string) ($settings['vk_smm_token'] ?? '')) !== ''
                && trim((string) ($settings['vk_smm_group_id'] ?? '')) !== ''
            ) {
                return SeoReportSectionRegistry::SOURCE_STATUS_OK;
            }
        }

        return SeoReportSectionRegistry::SOURCE_STATUS_NOT_CONNECTED;
    }

    /**
     * Статус модулей Titlo на карточке проекта: есть ли проект по тому же домену.
     */
    private function guessTitloModuleStatus(SeoReportProject $project, string $source): string
    {
        $userId = (int) $project->user_id;
        $domain = HomeUserSites::normalizeDomain((string) $project->domain);
        if ($userId < 1 || $domain === '') {
            return SeoReportSectionRegistry::SOURCE_STATUS_NOT_CONNECTED;
        }

        try {
            if ($source === 'seo_checklist') {
                $exists = SeoChecklistProject::query()
                    ->where('user_id', $userId)
                    ->where('domain', $domain)
                    ->exists();

                return $exists
                    ? SeoReportSectionRegistry::SOURCE_STATUS_OK
                    : SeoReportSectionRegistry::SOURCE_STATUS_NOT_CONNECTED;
            }

            if ($source === 'site_audit') {
                $audit = SiteAuditProject::query()
                    ->where('user_id', $userId)
                    ->where('domain', $domain)
                    ->orderByDesc('id')
                    ->first();
                if (!$audit) {
                    return SeoReportSectionRegistry::SOURCE_STATUS_NOT_CONNECTED;
                }
                $hasDoneCrawl = $audit->crawls()
                    ->where('status', 'done')
                    ->exists();

                return $hasDoneCrawl
                    ? SeoReportSectionRegistry::SOURCE_STATUS_OK
                    : SeoReportSectionRegistry::SOURCE_STATUS_EMPTY;
            }

            if ($source === 'relevance') {
                $rel = ProjectRelevanceHistory::query()
                    ->where('user_id', $userId)
                    ->where('name', $domain)
                    ->orderByDesc('id')
                    ->first();
                if (!$rel) {
                    return SeoReportSectionRegistry::SOURCE_STATUS_NOT_CONNECTED;
                }

                return ((int) ($rel->count_checks ?? 0) >= 1)
                    ? SeoReportSectionRegistry::SOURCE_STATUS_OK
                    : SeoReportSectionRegistry::SOURCE_STATUS_EMPTY;
            }

            if ($source === 'site_monitoring') {
                $monitors = DomainMonitoring::query()
                    ->where('user_id', $userId)
                    ->orderByDesc('id')
                    ->limit(200)
                    ->get(['id', 'link']);
                foreach ($monitors as $row) {
                    if (HomeUserSites::normalizeDomain((string) $row->link) === $domain) {
                        return SeoReportSectionRegistry::SOURCE_STATUS_OK;
                    }
                }

                return SeoReportSectionRegistry::SOURCE_STATUS_NOT_CONNECTED;
            }
        } catch (\Throwable $e) {
            return SeoReportSectionRegistry::SOURCE_STATUS_ERROR;
        }

        return SeoReportSectionRegistry::SOURCE_STATUS_NOT_CONNECTED;
    }

    /**
     * Куда вести пользователя, чтобы подключить источник.
     *
     * @return array{kind:string,label:string,url?:string,hint?:string}|null
     */
    private function sourceConnectAction(SeoReportProject $project, string $source, bool $canManage): ?array
    {
        $settingsUrl = static function (int $step) use ($project): string {
            return route('pages.seo-reports.settings', ['id' => $project->id]) . '?step=' . $step;
        };

        if (in_array($source, ['manual', 'computed'], true)) {
            return null;
        }

        // Ещё не готовые интеграции — не притворяемся, что «не подключено» можно починить сейчас.
        if (in_array($source, ['direct', 'google_ads', 'vk_ads', 'vk_smm', 'calls'], true)) {
            return [
                'kind' => 'dev',
                'label' => __('In development'),
                'hint' => __('Connection will be available later'),
            ];
        }

        if (!$canManage) {
            return null;
        }

        if ($source === 'metrika' || $source === 'conversions' || $source === 'ecommerce') {
            $hasMetrika = (int) ($project->metrika_counter_id ?? 0) > 0;

            return [
                'kind' => 'link',
                'label' => $hasMetrika ? __('Change') : __('Connect'),
                'url' => $settingsUrl(3),
            ];
        }
        if ($source === 'monitoring') {
            return [
                'kind' => 'link',
                'label' => $project->monitoring_project_id ? __('Change') : __('Connect'),
                'url' => $settingsUrl(3),
            ];
        }
        if ($source === 'webmaster') {
            $settings = is_array($project->settings_json) ? $project->settings_json : [];
            $has = trim((string) ($settings['webmaster_host'] ?? '')) !== '';

            return [
                'kind' => 'link',
                'label' => $has ? __('Change') : __('Connect'),
                'url' => $settingsUrl(4),
            ];
        }
        if ($source === 'gsc') {
            $settings = is_array($project->settings_json) ? $project->settings_json : [];
            $has = trim((string) ($settings['gsc_property'] ?? '')) !== '';

            return [
                'kind' => 'link',
                'label' => $has ? __('Change') : __('Connect'),
                'url' => $settingsUrl(4),
            ];
        }
        if ($source === 'site_audit') {
            return [
                'kind' => 'link',
                'label' => __('Open module'),
                'url' => route('pages.site-audit'),
            ];
        }
        if ($source === 'seo_checklist') {
            return [
                'kind' => 'link',
                'label' => __('Open module'),
                'url' => route('pages.seo-checklist'),
            ];
        }
        if ($source === 'relevance') {
            return [
                'kind' => 'link',
                'label' => __('Open module'),
                'url' => route('relevance-analysis'),
            ];
        }
        if ($source === 'site_monitoring') {
            return [
                'kind' => 'link',
                'label' => __('Open module'),
                'url' => route('site.monitoring'),
            ];
        }

        return [
            'kind' => 'link',
            'label' => __('Change'),
            'url' => $settingsUrl(3),
        ];
    }

    /**
     * @return array<string, array{enabled:bool,source_status:string}>
     */
    private function buildInitialSectionStates(SeoReportProject $project): array
    {
        $toggles = $project->resolvedSectionToggles();
        $out = [];
        foreach (SeoReportSectionRegistry::all() as $key => $meta) {
            $enabled = !empty($toggles[$key]);
            $out[$key] = [
                'enabled' => $enabled,
                'source_status' => $this->guessSourceStatus($project, (string) $meta['source']),
            ];
        }

        return $out;
    }

    private function normalizePin($value): ?string
    {
        $pin = preg_replace('/\D+/', '', (string) $value);
        if ($pin === null || $pin === '') {
            return null;
        }

        return substr($pin, 0, 8);
    }

    private function deletePublicFile(?string $path): void
    {
        $path = is_string($path) ? trim($path) : '';
        if ($path === '') {
            return;
        }

        try {
            Storage::disk('public')->delete($path);
        } catch (\Throwable $e) {
            // ignore
        }
    }

    private function tariffBlocksNewProject(int $userId): ?RedirectResponse
    {
        $user = Auth::user();
        if (!$user || (int) $user->id !== $userId) {
            return null;
        }

        $tariff = $user->tariff();
        if (!$tariff) {
            return null;
        }

        $asArray = $tariff->getAsArray();
        if (!isset($asArray['settings']['SeoReportProjects'])) {
            return null;
        }

        $limit = (int) ($asArray['settings']['SeoReportProjects']['value'] ?? 0);
        $count = SeoReportProject::query()
            ->where('user_id', $userId)
            ->where('status', 'active')
            ->count();

        if ($count < $limit) {
            return null;
        }

        $message = $asArray['settings']['SeoReportProjects']['message']
            ?? __('SEO report projects tariff limit reached');

        return redirect()
            ->route('pages.seo-reports')
            ->with('error', $message);
    }

    private function tariffBlocksGeneration(int $userId): ?RedirectResponse
    {
        $user = Auth::user();
        if (!$user || (int) $user->id !== $userId) {
            return null;
        }
        $tariff = $user->tariff();
        if (!$tariff) {
            return null;
        }
        $asArray = $tariff->getAsArray();
        if (!isset($asArray['settings']['SeoReportGenerations'])) {
            return null;
        }
        $limit = (int) ($asArray['settings']['SeoReportGenerations']['value'] ?? 0);
        $used = SeoReport::query()
            ->where('user_id', $userId)
            ->whereNull('archived_from_report_id')
            ->where('created_at', '>=', Carbon::now()->startOfMonth())
            ->where(function ($q) {
                $q->whereNull('snapshot_json')
                    ->orWhere('snapshot_json', 'not like', '%"is_demo":true%');
            })
            ->count();

        if ($used < $limit) {
            return null;
        }

        $message = $asArray['settings']['SeoReportGenerations']['message']
            ?? __('SEO report generations tariff limit reached');

        return redirect()
            ->route('pages.seo-reports')
            ->with('error', $message);
    }

    /**
     * @return \Symfony\Component\HttpFoundation\BinaryFileResponse|RedirectResponse
     */
    public function docx(int $id, int $reportId)
    {
        $project = $this->findAccessibleProject($id);
        if (!$project) {
            return redirect()->route('pages.seo-reports')->with('error', __('Project not found'));
        }
        $report = $this->findReportOrFail($project, $reportId);
        if (!$report || !$this->isReportReady($report)) {
            return redirect()
                ->route('pages.seo-reports.report', ['id' => $project->id, 'reportId' => $reportId])
                ->with('error', __('Report is not ready yet'));
        }

        $path = $this->export->makeDocx($project, $report);

        return response()->download(
            $path,
            $this->export->docxFilename($project, $report),
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document']
        )->deleteFileAfterSend(true);
    }
}
