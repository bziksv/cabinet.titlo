<?php

namespace App\Http\Controllers;

use App\Classes\Tariffs\Facades\Tariffs;
use App\DomainMonitoring;
use App\Services\SiteMonitoringPdfService;
use App\SiteMonitoringConfig;
use App\SiteMonitoringPublicShare;
use App\Support\SiteMonitoringAdminStats;
use App\Support\SiteMonitoringListSummary;
use App\Support\SiteMonitoringProjectStats;
use App\Support\SiteMonitoringPublicShareTtl;
use App\Support\SiteMonitoringTiming;
use Illuminate\Support\Str;
use App\TariffSetting;
use App\User;
use Carbon\Carbon;
use Exception;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Redirect;
use Illuminate\View\View;

class MonitoringDomainController extends Controller
{

    public function __construct()
    {
        $this->middleware(['permission:Domain monitoring']);
    }

    /**
     * @return array|false|Application|Factory|View|mixed
     */
    public function index()
    {
        $projects = DomainMonitoring::query()
            ->where('user_id', Auth::id())
            ->orderByDesc('id')
            ->get();
        $countProjects = $projects->count();
        $admin = User::isUserAdmin();
        $user = Auth::user();
        $onFreeTariff = $user->onFreeTariff();
        $siteMonitoringEmailAvailable = $user->canReceiveSiteMonitoringEmail();
        $timingOptions = SiteMonitoringTiming::selectOptionsForUser($user, true);

        if ($onFreeTariff) {
            SiteMonitoringTiming::enforceForUser($user);
            $projects = DomainMonitoring::query()
                ->where('user_id', $user->id)
                ->orderByDesc('id')
                ->get();
        }

        $listSummary = SiteMonitoringListSummary::fromProjects($projects);

        return view('site-monitoring.index', compact(
            'projects',
            'countProjects',
            'listSummary',
            'admin',
            'onFreeTariff',
            'siteMonitoringEmailAvailable',
            'timingOptions'
        ));
    }

    /**
     * @return array|false|Application|Factory|View|mixed
     */
    public function createView()
    {
        $defaultNotify = SiteMonitoringConfig::defaultSendNotification();
        $admin = User::isUserAdmin();
        $user = Auth::user();
        $onFreeTariff = $user->onFreeTariff();
        $siteMonitoringEmailAvailable = $user->canReceiveSiteMonitoringEmail();
        $timingOptions = SiteMonitoringTiming::selectOptionsForUser($user, false);
        $defaultTiming = SiteMonitoringTiming::defaultForUser($user);

        return view('site-monitoring.create', compact(
            'defaultNotify',
            'admin',
            'onFreeTariff',
            'siteMonitoringEmailAvailable',
            'timingOptions',
            'defaultTiming'
        ));
    }

    /**
     * @param Request $request
     * @return RedirectResponse
     */
    public function store(Request $request): RedirectResponse
    {
        if (TariffSetting::checkDomainMonitoringLimits()) {
            flash()->overlay(__('Your limits are exhausted this month'), ' ')->error();

            return redirect()->route('site.monitoring');
        }

        $user = Auth::user();
        $data = $request->all();
        $data['timing'] = SiteMonitoringTiming::resolveForUser($request->input('timing'), $user);

        $monitoring = new DomainMonitoring($data);
        $monitoring->user_id = $user->id;

        $defaultNotify = SiteMonitoringConfig::defaultSendNotification();
        if ($user->onFreeTariff()) {
            $monitoring->notify_telegram = 0;
            $monitoring->notify_email = 0;
        } else {
            $monitoring->notify_telegram = (int) $request->input('notify_telegram', $defaultNotify ? 1 : 0);
            $emailRequested = (int) $request->input('notify_email', 0);
            $monitoring->notify_email = $user->canReceiveSiteMonitoringEmail() ? $emailRequested : 0;
        }
        $monitoring->send_notification = (int) ($monitoring->notify_telegram || $monitoring->notify_email);
        $monitoring->save();

        $user = Auth::user();
        if ($user && !$user->receivesSiteMonitoringExternalAlerts($monitoring->notify_telegram || $monitoring->notify_email)) {
            flash()->overlay(__('Site monitoring cabinet only flash'), ' ')->info();
        } else {
            flash()->overlay(__('Monitoring was successfully created'), ' ')->success();
        }

        return Redirect::route('site.monitoring');
    }

    /**
     * @param $id
     * @return RedirectResponse
     */
    public function remove($id): RedirectResponse
    {
        DomainMonitoring::destroy($id);
        flash()->overlay(__('Monitoring was successfully deleted'), ' ')->success();

        return Redirect::route('site.monitoring');
    }

    public function checkLink(Request $request): JsonResponse
    {
        $project = $this->findOwnedProject((int) $request->input('projectId'));
        DomainMonitoring::httpCheck($project, 'manual');

        return response()->json($this->projectStatusPayload($project));
    }

    public function resetStats(Request $request): JsonResponse
    {
        $project = $this->findOwnedProject((int) $request->input('projectId'));
        $project->resetStatistics();

        return response()->json(array_merge(
            $this->projectStatusPayload($project),
            ['message' => __('Site monitoring stats reset success')]
        ));
    }

    public function resetAllStats(): JsonResponse
    {
        $userId = (int) Auth::id();
        $count = DomainMonitoring::query()->where('user_id', $userId)->count();

        if ($count < 1) {
            return response()->json([
                'message' => __('Site monitoring reset all stats empty'),
            ], 400);
        }

        DomainMonitoring::resetStatisticsForUser($userId);

        $rows = DomainMonitoring::query()
            ->where('user_id', $userId)
            ->orderBy('id')
            ->get()
            ->map(function (DomainMonitoring $project) {
                return array_merge(
                    ['id' => $project->id],
                    $this->projectStatusPayload($project)
                );
            })
            ->values();

        return response()->json([
            'message' => __('Site monitoring reset all stats success', ['count' => $count]),
            'projects' => $rows,
        ]);
    }

    public function projectStats(Request $request): JsonResponse
    {
        $project = $this->findOwnedProject((int) $request->input('projectId'));
        $page = max(1, (int) $request->input('page', 1));

        $payload = SiteMonitoringProjectStats::build($project, $page);
        $payload['share'] = $this->shareStateForProject($project);

        return response()->json($payload);
    }

    public function createPublicShare(Request $request): JsonResponse
    {
        $project = $this->findOwnedProject((int) $request->input('projectId'));

        if (!SiteMonitoringPublicShare::tableAvailable()) {
            return response()->json([
                'success' => false,
                'message' => __('Public sharing is temporarily unavailable. Run database migration site_monitoring_public_shares.'),
                'code' => 503,
            ], 503);
        }

        $ttlDays = SiteMonitoringPublicShareTtl::normalize($request->input('ttl_days', 30));
        $report = SiteMonitoringProjectStats::buildForExport($project);
        $meta = $this->buildReportMeta($project);
        $share = SiteMonitoringPublicShare::issueForProject(
            (int) Auth::id(),
            $project->id,
            $report,
            $meta,
            $ttlDays
        );

        if ($share === null) {
            return response()->json([
                'success' => false,
                'message' => __('Public link could not be created.'),
                'code' => 500,
            ], 500);
        }

        return response()->json([
            'success' => true,
            'message' => __('Public link created'),
            'url' => $share->publicUrl(),
            'ttl_days' => $ttlDays,
            'expires_at' => $share->expires_at ? $share->expires_at->format('d.m.Y H:i') : null,
            'expires_label' => $share->expiresLabel(),
        ]);
    }

    public function revokePublicShare(Request $request): JsonResponse
    {
        $project = $this->findOwnedProject((int) $request->input('projectId'));

        if (!SiteMonitoringPublicShare::tableAvailable()) {
            return response()->json([
                'success' => false,
                'message' => __('Public sharing is temporarily unavailable.'),
                'code' => 503,
            ], 503);
        }

        SiteMonitoringPublicShare::revokeForProject((int) Auth::id(), $project->id);

        return response()->json([
            'success' => true,
            'message' => __('Public link revoked'),
        ]);
    }

    public function exportPdf(Request $request)
    {
        $project = $this->findOwnedProject((int) $request->input('projectId'));
        $period = (string) $request->input('period', 'last');
        $now = Carbon::now();

        if ($period === 'current_month') {
            $from = $now->copy()->startOfMonth();
            $to = $now->copy();
        } elseif ($period === 'previous_month') {
            $from = $now->copy()->subMonthNoOverflow()->startOfMonth();
            $to = $from->copy()->endOfMonth();
        } else {
            $period = 'last';
        }

        if ($period === 'last') {
            $report = SiteMonitoringProjectStats::buildForExport($project);
            $periodSuffix = '';
        } else {
            $report = SiteMonitoringProjectStats::buildForPeriod($project, $from, $to);
            $periodSuffix = '-' . $from->format('Y-m');
        }

        $meta = $this->buildReportMeta($project);
        if (isset($report['period'])) {
            $meta['period_label'] = $report['period']['from'] . ' — ' . $report['period']['to'];
        }
        $slug = Str::slug($project->project_name ?: 'project');
        $fileName = 'site-monitoring-' . ($slug !== '' ? $slug : 'project') . $periodSuffix . '-' . date('Y-m-d-His') . '.pdf';

        return app(SiteMonitoringPdfService::class)->downloadResponse($report, $meta, $fileName);
    }

    protected function findOwnedProject(int $id): DomainMonitoring
    {
        return DomainMonitoring::query()
            ->where('user_id', Auth::id())
            ->findOrFail($id);
    }

    /**
     * @return array<string, mixed>
     */
    protected function buildReportMeta(DomainMonitoring $project): array
    {
        return [
            'generated_at' => now()->format('d.m.Y H:i'),
            'source_label' => $project->project_name . ' · ' . $project->link,
            'version' => config('cabinet-site-monitoring.version'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function shareStateForProject(DomainMonitoring $project): array
    {
        if (!SiteMonitoringPublicShare::tableAvailable()) {
            return [
                'available' => false,
                'url' => null,
                'expires_at' => null,
                'expires_label' => null,
                'ttl_days' => 30,
                'ttl_options' => [],
            ];
        }

        $share = SiteMonitoringPublicShare::activeForProject($project->id, (int) Auth::id());

        return [
            'available' => true,
            'url' => $share ? $share->publicUrl() : null,
            'expires_at' => $share && $share->expires_at ? $share->expires_at->format('d.m.Y H:i') : null,
            'expires_label' => $share ? $share->expiresLabel() : null,
            'ttl_days' => $share ? $share->ttlDaysFromPayload() : 30,
            'ttl_options' => SiteMonitoringPublicShareTtl::labelsForUi(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function projectStatusPayload(DomainMonitoring $project): array
    {
        $pending = $project->isPendingResetStatus();
        $hasPhrase = trim((string) ($project->phrase ?? '')) !== '';

        return [
            'status' => __($project->status),
            'code' => $project->code !== null ? (int) $project->code : null,
            'uptime' => $project->uptime_percent !== null ? round((float) $project->uptime_percent, 2) : null,
            'broken' => (bool) $project->broken,
            'pending' => $pending,
            'has_phrase' => $hasPhrase,
            'phrase_fail' => $hasPhrase && $project->status === 'Keyword not found',
        ];
    }

    /**
     * @param Request $request
     * @return JsonResponse
     */
    public function edit(Request $request): JsonResponse
    {
        $notifyFields = ['notify_telegram', 'notify_email'];
        $allowed = array_merge(['project_name', 'link', 'phrase', 'timing', 'waiting_time'], $notifyFields);
        $field = (string) $request->input('name', '');
        if (!in_array($field, $allowed, true)) {
            return response()->json(['message' => __('An error has occurred')], 400);
        }

        if (in_array($field, $notifyFields, true)) {
            $user = Auth::user();
            if ($field === 'notify_email' && !$user->canReceiveSiteMonitoringEmail()) {
                return response()->json(['message' => __('Site monitoring free tariff email notice title')], 403);
            }
        }

        $value = $request->input('option');
        if ($value === null) {
            $value = '';
        }
        $value = is_string($value) ? trim($value) : $value;

        if (in_array($field, $notifyFields, true)) {
            $value = (int) $value;
        } elseif ($field !== 'phrase' && $value === '') {
            return response()->json(['message' => __('The field must contain more than 0 characters')], 400);
        }

        $projectId = (int) $request->input('id');
        if ($projectId < 1) {
            return response()->json(['message' => __('An error has occurred')], 400);
        }

        if ($field === 'timing') {
            $project = DomainMonitoring::query()
                ->where('user_id', Auth::id())
                ->findOrFail($projectId);
            $value = SiteMonitoringTiming::resolveForUser($value, Auth::user());
        }

        if ($field === 'link' && $value !== '' && !preg_match('#^https?://#i', $value)) {
            $value = 'https://' . $value;
        }

        $project = DomainMonitoring::query()
            ->where('id', $projectId)
            ->where('user_id', Auth::id())
            ->first();

        if (!$project) {
            return response()->json(['message' => __('An error has occurred')], 404);
        }

        $project->{$field} = $value;
        if (in_array($field, $notifyFields, true)) {
            $project->send_notification = (int) ($project->notify_telegram || $project->notify_email);
        }
        $project->save();

        return response()->json([
            'ok' => true,
            'name' => $field,
            'value' => $value,
        ]);
    }

    /**
     * @param Request $request
     * @return JsonResponse
     */
    public function removeDomains(Request $request): JsonResponse
    {
        if (DomainMonitoring::destroy(explode(',', $request->ids))) {
            return response()->json([]);
        }
        return response()->json([], 400);
    }

    public function config()
    {
        if (!User::isUserAdmin()) {
            abort(403);
        }

        $config = SiteMonitoringConfig::instance();
        $registry = SiteMonitoringAdminStats::snapshot();

        return view('site-monitoring.config', [
            'admin' => true,
            'config' => $config,
            'stats' => $registry['summary'],
            'registry' => $registry,
        ]);
    }

    public function editConfig(Request $request): RedirectResponse
    {
        if (!User::isUserAdmin()) {
            abort(403);
        }

        $validated = $request->validate([
            'repeat_broken_notification_minutes' => 'required|integer|min:60|max:10080',
            'default_send_notification' => 'nullable|boolean',
            'email_notifications_enabled' => 'nullable|boolean',
            'telegram_notifications_enabled' => 'nullable|boolean',
        ]);

        $config = SiteMonitoringConfig::instance();
        $config->update([
            'repeat_broken_notification_minutes' => (int) $validated['repeat_broken_notification_minutes'],
            'default_send_notification' => $request->has('default_send_notification'),
            'email_notifications_enabled' => $request->has('email_notifications_enabled'),
            'telegram_notifications_enabled' => $request->has('telegram_notifications_enabled'),
        ]);

        flash()->overlay(__('Settings updated'), ' ')->success();

        return Redirect::route('site.monitoring.config');
    }
}
