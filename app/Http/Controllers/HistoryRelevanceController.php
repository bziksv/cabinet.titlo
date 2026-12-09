<?php

namespace App\Http\Controllers;

use App\Common;
use App\Exports\RelevanceStatisticsExport;
use App\Jobs\Relevance\RelevanceHistoryQueue;
use App\ProjectRelevanceHistory;
use App\ProjectRelevanceThough;
use App\Relevance;
use App\RelevanceAnalysisConfig;
use App\RelevanceHistory;
use App\RelevanceHistoryResult;
use App\RelevanceSharing;
use App\RelevanceTags;
use App\TextAnalyzer;
use App\User;
use App\UsersJobs;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;
use Maatwebsite\Excel\Facades\Excel;
use Throwable;

class HistoryRelevanceController extends Controller
{
    public function index(): View
    {
        $config = RelevanceAnalysisConfig::first();
        $tags = RelevanceTags::where('user_id', '=', Auth::id())->get();
        $projects = ProjectRelevanceHistory::where('user_id', '=', Auth::id())->with('relevanceTags')->get();
        $admin = User::isUserAdmin();

        return view('relevance-analysis.history', [
            'main' => $projects,
            'admin' => $admin,
            'config' => $config,
            'tags' => $tags,
        ]);
    }

    /**
     * Eager load для списка проектов (без longText result — иначе OOM на DataTables).
     *
     * @return array
     */
    private function historyListRelations(): array
    {
        return [
            'relevanceTags',
            // last_check уже на project_relevance_history — не грузим story
            // (hasOne+orderBy тянет ВСЕ проверки проекта и вешает DataTables на десятки секунд)
            'though' => function ($query) {
                $query->select([
                    'id',
                    'project_relevance_history_id',
                    'state',
                    'stage',
                    'though_words',
                    'word_worms',
                    'created_at',
                    'updated_at',
                ]);
            },
        ];
    }

    private function prepareData($records, $totalRecords, $request, $owner = false)
    {
        $aaData = [];
        foreach ($records as $record) {
            $though = [];
            $thoughRelation = $record->relationLoaded('though') ? $record->though : null;
            if ($thoughRelation) {
                $though = is_array($thoughRelation) ? $thoughRelation : $thoughRelation->toArray();
                unset($though['result']);
            }

            // ArrayAccess со snake_case ('relevance_tags') для relation не отдаёт данные — только property
            $tags = $record->relationLoaded('relevanceTags')
                ? $record->relevanceTags
                : collect();

            $data = [
                'id' => $record->id,
                'name' => $record->name,
                'relevanceTags' => $tags->values()->all(),
                'count_sites' => $record->count_sites,
                'count_checks' => $record->count_checks,
                'total_points' => $record->total_points,
                'avg_position' => $record->avg_position,
                'though' => $though,
                'last_check' => $record->last_check ?: '',
            ];

            if ($owner) {
                $data['owner'] = $record->relationLoaded('user') ? $record->user : null;
            }

            $aaData[] = $data;
        }

        return json_encode([
            'draw' => intval($request['draw']),
            'recordsTotal' => $totalRecords,
            'recordsFiltered' => $totalRecords,
            'aaData' => $aaData
        ]);
    }

    public function getAllProjects(Request $request)
    {
        $start = $request->input('start');
        $pageNumber = floor($start / $request->input('length')) + 1;

        $columnIndex = $request->input('order.0.column');
        $columnSortOrder = $request->input('order.0.dir');
        $columnName = $request->input('columns.' . $columnIndex . '.name');
        $search = $request->input('search.value');

        $query = ProjectRelevanceHistory::query();

        if ($search !== null && $search !== '') {
            $query->where(function ($builder) use ($search) {
                $builder->where('name', 'like', '%' . $search . '%')
                    ->orWhereHas('user', function ($userQuery) use ($search) {
                        $userQuery->where('email', 'like', '%' . $search . '%');
                    });
            });
        }

        $totalRecords = (clone $query)->count();

        $records = $query->orderBy($columnName, $columnSortOrder)
            ->with(array_merge(['user:id,email,name,last_name'], $this->historyListRelations()))
            ->paginate($request->input('length'), ['*'], 'page', $pageNumber);

        return $this->prepareData($records, $totalRecords, $request, true);
    }

    public function getProjects(Request $request)
    {
        $start = $request->input('start');
        $pageNumber = floor($start / $request->input('length')) + 1;

        $columnIndex = $request->input('order.0.column');
        $columnSortOrder = $request->input('order.0.dir');
        $columnName = $request->input('columns.' . $columnIndex . '.name');
        $search = $request->input('search.value');

        $totalRecords = ProjectRelevanceHistory::where('user_id', '=', Auth::id())
            ->where('name', 'like', "%$search%")
            ->count();

        $records = ProjectRelevanceHistory::orderBy($columnName, $columnSortOrder)
            ->where('user_id', '=', Auth::id())
            ->where('name', 'like', "%$search%")
            ->with($this->historyListRelations())
            ->paginate($request->input('length'), ['*'], 'page', $pageNumber);

        return $this->prepareData($records, $totalRecords, $request);
    }

    public function getStories(Request $request): JsonResponse
    {
        $history = ProjectRelevanceHistory::where('id', '=', $request->history_id)->first();
        if (! $this->canAccessProjectHistory($history)) {
            return response()->json([
                'success' => false,
                'message' => __("You don't have access to this object"),
                'code' => 415
            ]);
        }

        if ($request->boolean('paged')) {
            return response()->json($this->loadProjectStoriesPaged($history, $request));
        }

        return response()->json([
            'stories' => $this->loadProjectStories($history),
        ]);
    }

    private function canAccessProjectHistory(?ProjectRelevanceHistory $history): bool
    {
        if (! $history) {
            return false;
        }
        $admin = User::isUserAdmin();
        $userId = Auth::id();
        if ((int) $history->user_id === (int) $userId || $admin) {
            return true;
        }

        return RelevanceSharing::where('user_id', '=', $userId)
            ->where('owner_id', '=', $history->user_id)
            ->where('access', '=', 2)
            ->exists();
    }

    /**
     * @return array<int, string>
     */
    private function findRegionIdsBySearch(string $needle): array
    {
        $needle = mb_strtolower(trim($needle));
        if ($needle === '') {
            return [];
        }

        static $knownIds = [
            '1', '2', '4', '5', '7', '8', '9', '10', '11', '12', '13', '14', '15', '16',
            '20', '21', '22', '23', '24', '25', '28', '30', '33', '35', '36', '37', '38', '39',
            '41', '42', '43', '45', '47', '48', '49', '50', '51', '53', '54', '55', '56',
            '62', '63', '64', '65', '66', '67', '75', '76', '77', '172', '191', '192', '193',
            '195', '197', '213', '239', '973', '1092', '1106',
        ];

        $matched = [];
        foreach ($knownIds as $id) {
            $name = mb_strtolower((string) Common::getRegionName($id));
            if ($name !== '' && mb_strpos($name, $needle) !== false) {
                $matched[] = $id;
            }
        }

        return $matched;
    }

    private function hydrateStoryRow(RelevanceHistory $result): RelevanceHistory
    {
        $averageValues = $result->results->average_values ?? null;
        if ($averageValues !== null && $averageValues !== '') {
            $result['average_values'] = json_decode($averageValues, true);
        } else {
            $result['average_values'] = null;
        }
        $result['region_name'] = Common::getRegionName((string) $result->region);
        $serp = RelevanceHistory::serpMetaFromRequest($result->request);
        $result['search_engine'] = $serp['search_engine'];
        $result['search_engine_label'] = $serp['search_engine_label'];
        $result['top'] = $serp['top'];
        $result['top_label'] = $serp['top_label'];
        unset($result->request);
        $result->unsetRelation('results');

        return $result;
    }

    /**
     * Серверная пагинация и поиск по всем проверкам проекта (для #ra-hist-v2).
     *
     * @return array{stories: \Illuminate\Support\Collection<int, RelevanceHistory>, pagination: array<string, int>}
     */
    private function loadProjectStoriesPaged(ProjectRelevanceHistory $history, Request $request): array
    {
        $page = max(1, (int) $request->input('page', 1));
        $perPage = max(10, min(100, (int) $request->input('per_page', 25)));

        $baseQuery = RelevanceHistory::query()
            ->where('project_relevance_history_id', $history->id);

        $totalAll = (clone $baseQuery)->count();

        $query = clone $baseQuery;

        $q = trim((string) $request->input('q', ''));
        if ($q !== '') {
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
            $regionIds = $this->findRegionIdsBySearch($q);
            $qLower = mb_strtolower($q);

            $query->where(function ($sub) use ($like, $regionIds, $qLower) {
                $sub->where('phrase', 'like', $like)
                    ->orWhere('comment', 'like', $like)
                    ->orWhere('main_link', 'like', $like)
                    ->orWhere('region', 'like', $like);

                if ($regionIds !== []) {
                    $sub->orWhereIn('region', $regionIds);
                }
                if (mb_strpos($qLower, 'яндекс') !== false || mb_strpos($qLower, 'yandex') !== false) {
                    $sub->orWhere('request', 'like', '%"searchPass":"yandex"%')
                        ->orWhere('request', 'like', '%"searchEngine":"yandex"%');
                }
                if (mb_strpos($qLower, 'гугл') !== false || mb_strpos($qLower, 'google') !== false) {
                    $sub->orWhere('request', 'like', '%"searchPass":"google"%')
                        ->orWhere('request', 'like', '%"searchEngine":"google"%');
                }
                if (preg_match('/^(?:топ[\s\-]*)?(10|20|30|50|100)$/u', $qLower, $m)) {
                    $topVal = $m[1];
                    $sub->orWhere('request', 'like', '%"count":"' . $topVal . '"%')
                        ->orWhere('request', 'like', '%"count":' . $topVal . '%');
                }
            });
        }

        $urlQ = trim((string) $request->input('url', ''));
        if ($urlQ !== '') {
            $urlLike = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $urlQ) . '%';
            $query->where('main_link', 'like', $urlLike);
        }

        $dateMin = trim((string) $request->input('date_min', ''));
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateMin)) {
            $query->where('last_check', '>=', $dateMin . ' 00:00:00');
        }

        $dateMax = trim((string) $request->input('date_max', ''));
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateMax)) {
            $query->where('last_check', '<=', $dateMax . ' 23:59:59');
        }

        $pointsMin = $request->input('points_min');
        if ($pointsMin !== null && $pointsMin !== '' && is_numeric($pointsMin)) {
            $query->where('points', '>=', (float) $pointsMin);
        }

        $pointsMax = $request->input('points_max');
        if ($pointsMax !== null && $pointsMax !== '' && is_numeric($pointsMax)) {
            $query->where('points', '<=', (float) $pointsMax);
        }

        $total = (clone $query)->count();
        $lastPage = max(1, (int) ceil($total / $perPage));
        if ($page > $lastPage) {
            $page = $lastPage;
        }
        $offset = ($page - 1) * $perPage;

        $rows = $query
            ->with(['results:id,project_id,average_values'])
            ->orderByDesc('last_check')
            ->orderByDesc('id')
            ->offset($offset)
            ->limit($perPage)
            ->get([
                'phrase', 'main_link', 'region',
                'last_check', 'points', 'position',
                'coverage', 'coverage_tf', 'density',
                'width', 'calculate',
                'id', 'project_relevance_history_id',
                'comment', 'user_id', 'state',
                'request',
            ]);

        foreach ($rows as $row) {
            $this->hydrateStoryRow($row);
        }

        return [
            'stories' => $rows,
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'total_all' => $totalAll,
                'last_page' => $lastPage,
                'from' => $total > 0 ? $offset + 1 : 0,
                'to' => min($offset + $perPage, $total),
            ],
        ];
    }

    /**
     * @return \Illuminate\Support\Collection<int, RelevanceHistory>
     */
    private function loadProjectStories(ProjectRelevanceHistory $history)
    {
        $results = $history->stories()->with([
            'results:id,project_id,average_values',
        ])->get([
            'phrase', 'main_link', 'region',
            'last_check', 'points', 'position',
            'coverage', 'coverage_tf', 'density',
            'width', 'calculate',
            'id', 'project_relevance_history_id',
            'comment', 'user_id', 'state',
            'request',
        ]);

        foreach ($results as $result) {
            $this->hydrateStoryRow($result);
        }

        return $results;
    }

    public function editGroupName(Request $request): JsonResponse
    {
        ProjectRelevanceHistory::where('id', '=', $request->id)->update([
            'group_name' => $request->name
        ]);

        return response()->json([]);
    }

    public function changeCalculateState(Request $request): JsonResponse
    {
        $project = RelevanceHistory::where('id', '=', $request->id)->first();

        $project->calculate = filter_var($request->calculate, FILTER_VALIDATE_BOOLEAN);

        $project->save();

        ProjectRelevanceHistory::calculateInfo($project->projectRelevanceHistory);

        return response()->json([]);
    }

    public function show(int $id)
    {
        $admin = User::isUserAdmin();
        $object = RelevanceHistory::with('projectRelevanceHistory:id,user_id,name')
            ->where('id', $id)
            ->first();

        if ($object === null) {
            abort(404);
        }

        $access = RelevanceSharing::where('user_id', Auth::id())
            ->where('project_id', $object->project_relevance_history_id)
            ->first();

        if (!isset($access) && $object->projectRelevanceHistory->user_id != Auth::id() && !$admin) {
            return abort(403, __("You don't have access to this object"));
        }

        $this->reconcileQueueState($object);

        $object->request = json_decode($object->request, true);
        $req = is_array($object->request) ? $object->request : [];
        $defaultEngine = strtolower((string) ($req['searchEngine'] ?? 'yandex')) === 'google' ? 'google' : 'yandex';
        $regionId = (string) ($req['region'] ?? '');
        $defaultRegion = $regionId !== ''
            ? (\App\Support\CompetitorSearchRegions::find($defaultEngine, $regionId)
                ?? \App\Support\CompetitorSearchRegions::defaultRegion($defaultEngine))
            : \App\Support\CompetitorSearchRegions::defaultRegion($defaultEngine);

        return view('relevance-analysis.show-history', [
            'admin' => $admin,
            'id' => $id,
            'object' => $object,
            'access' => $access ?? null,
            'defaultSearchEngine' => $defaultEngine,
            'defaultRegion' => $defaultRegion,
        ]);
    }

    public function getDetailsInfo(Request $request): JsonResponse
    {
        $part = (string) $request->input('part', 'full');
        if (!in_array($part, ['full', 'meta', 'tables', 'sites'], true)) {
            $part = 'full';
        }
        $projectId = (int) $request->input('id');
        $started = microtime(true);

        try {
            $lite = RelevanceHistoryResult::where('project_id', '=', $request->id)
                ->latest('updated_at')
                ->first(['id', 'project_id', 'compressed', 'cleaning']);

            if ($lite === null) {
                throw new \RuntimeException('history result missing');
            }

            $admin = User::isUserAdmin();
            // Не тянем html_main_page/sites через Eloquent-связи — только user_id.
            $ownerId = (int) RelevanceHistory::where('id', '=', $lite->project_id)->value('user_id');
            $userId = Auth::id();

            $share = RelevanceSharing::where('user_id', '=', $userId)
                ->where('owner_id', '=', $ownerId)
                ->where('access', '=', 2)
                ->first();

            if ($ownerId != $userId && !isset($share) && !$admin) {
                return response()->json([
                    'success' => false,
                    'message' => __("You don't have access to this object"),
                    'code' => 415
                ]);
            }

            if (!$lite->compressed) {
                $history = RelevanceHistoryResult::where('id', '=', $lite->id)->first();
                foreach ($history->getOriginal() as $key => $item) {
                    if ($key != 'id' && $key != 'project_id' && $key != 'created_at' && $key != 'updated_at' && $key != 'compressed' && $key != 'cleaning' && $key != 'hash') {
                        // Уже сжатый блоб (base64 gz) повторно не трогаем.
                        if (is_string($item) && $item !== '' && preg_match('/^[A-Za-z0-9+\/=]{32,}$/', $item) && @gzuncompress(base64_decode($item, true) ?: '') !== false) {
                            continue;
                        }
                        if ($item === null || $item === '') {
                            continue;
                        }
                        $history[$key] = base64_encode(gzcompress($item, 9));
                    }
                }

                $history->compressed = true;
                $history->save();
            }

            $columns = Relevance::historyResultColumnsForPart($part);
            $query = RelevanceHistoryResult::where('id', '=', $lite->id);
            if ($columns !== null) {
                $query->select($columns);
            }
            $history = $query->first();
            $history = Relevance::uncompress($history, $part);
            $history = Relevance::historyDetailsPart($history, $part);

        } catch (Throwable $exception) {
            Log::warning('relevance.details.failed', [
                'part' => $part,
                'project_id' => $projectId,
                'ms' => (int) round((microtime(true) - $started) * 1000),
                'error' => $exception->getMessage(),
            ]);

            return response()->json([
                'code' => 415,
                'message' => __('The data was lost')
            ]);
        }

        $response = [
            'code' => 200,
            'history' => $history,
        ];

        if ($part === 'full' || $part === 'meta') {
            $response['config'] = RelevanceAnalysisConfig::first();
        }

        $encoded = json_encode($response);
        Log::info('relevance.details', [
            'part' => $part,
            'project_id' => $projectId,
            'ms' => (int) round((microtime(true) - $started) * 1000),
            'bytes' => is_string($encoded) ? strlen($encoded) : null,
            'history_keys' => isset($history) && is_array($history) ? array_keys($history) : null,
        ]);

        return response()->json($response);
    }

    public function editComment(Request $request): JsonResponse
    {
        $project = RelevanceHistory::where('id', '=', $request->id)->first();

        $project->comment = $request->comment;

        $project->save();

        return response()->json([]);
    }

    public function repeatScan(Request $request): JsonResponse
    {
        $cost = RelevanceHistory::serpRequestCost($request->all());
        if (RelevanceHistory::checkRelevanceAnalysisLimits($cost)) {
            return response()->json([
                'code' => 415,
                'message' => __('Your limits are exhausted this month')
            ]);
        }

        $this->validate($request, [
            'phrase' => 'required',
            'link' => 'required',
        ]);

        $admin = User::isUserAdmin();
        $userId = Auth::id();
        $object = RelevanceHistory::where('id', '=', $request->id)->with('mainHistory')->first();
        $ownerId = $object->mainHistory->user_id;

        $share = RelevanceSharing::where('user_id', '=', $userId)
            ->where('owner_id', '=', $ownerId)
            ->where('access', '=', 2)
            ->first();

        if ($ownerId != $userId && !isset($share) && !$admin) {
            return response()->json([
                'success' => false,
                'message' => __("You don't have access to this object"),
                'code' => 415
            ]);
        } else if ($object->state == 1 || $object->state == -1) {
            $object->state = 0;
            $object->save();

            RelevanceHistoryQueue::dispatch(
                $ownerId,
                \App\Support\RelevanceJobOrigin::cabinet($request->all(), 'single'),
                $request['id']
            )->onQueue(UsersJobs::getPriority($ownerId))->onConnection('database');
        }
        return response()->json([
            'success' => true,
            'code' => 200
        ]);
    }

    public function repeatQueueCompetitorsScan(Request $request): JsonResponse
    {
        $cost = RelevanceHistory::serpRequestCost($request->all());
        if (RelevanceHistory::checkRelevanceAnalysisLimits($cost)) {
            return response()->json([
                'code' => 415,
                'message' => __('Your limits are exhausted this month')
            ]);
        }

        $admin = User::isUserAdmin();
        $userId = Auth::id();
        $object = RelevanceHistory::where('id', '=', $request->id)->first();
        $ownerId = $object->mainHistory->user_id;

        $share = RelevanceSharing::where('user_id', '=', $userId)
            ->where('owner_id', '=', $ownerId)
            ->where('access', '=', 2)
            ->first();

        if ($ownerId != $userId && !isset($share) && !$admin) {
            return response()->json([
                'success' => false,
                'message' => __("You don't have access to this object"),
                'code' => 415
            ]);
        } else if ($object->state == 1 || $object->state == -1) {
            $object->state = 0;
            $object->save();

            RelevanceHistoryQueue::dispatch(
                $ownerId,
                \App\Support\RelevanceJobOrigin::cabinet($request->all(), 'single'),
                $request->id,
                false,
                false,
                'competitors'
            )->onQueue(UsersJobs::getPriority($ownerId))->onConnection('database');
        }
        return response()->json([
            'success' => true,
            'code' => 200
        ]);
    }

    public function repeatQueueMainPageScan(Request $request): JsonResponse
    {
        $cost = RelevanceHistory::serpRequestCost($request->all());
        if (RelevanceHistory::checkRelevanceAnalysisLimits($cost)) {
            return response()->json([
                'code' => 415,
                'message' => __('Your limits are exhausted this month')
            ]);
        }

        $admin = User::isUserAdmin();
        $userId = Auth::id();
        $object = RelevanceHistory::where('id', '=', $request->id)->first();
        $ownerId = $object->mainHistory->user_id;

        $share = RelevanceSharing::where('user_id', '=', $userId)
            ->where('owner_id', '=', $ownerId)
            ->where('access', '=', 2)
            ->first();

        if ($ownerId != $userId && !isset($share) && !$admin) {
            return response()->json([
                'success' => false,
                'message' => __("You don't have access to this object"),
                'code' => 415
            ]);
        } else if ($object->state == 1 || $object->state == -1) {
            $object->state = 0;
            $object->save();

            RelevanceHistoryQueue::dispatch(
                $ownerId,
                \App\Support\RelevanceJobOrigin::cabinet($request->all(), 'single'),
                $request['id'],
                false,
                false,
                'mainPage'
            )->onQueue(UsersJobs::getPriority($ownerId))->onConnection('database');
        }
        return response()->json([
            'success' => true,
            'code' => 200
        ]);
    }

    public function getHistoryInfo(RelevanceHistory $object): JsonResponse
    {
        $userId = Auth::id();
        $ownerId = $object->user_id;
        $admin = User::isUserAdmin();
        $share = RelevanceSharing::where('user_id', '=', $userId)
            ->where('owner_id', '=', $ownerId)
            ->where('access', '=', 2)
            ->first();

        if ($ownerId != $userId && !isset($share) && !$admin) {
            return response()->json([
                'success' => false,
                'message' => __("You don't have access to this object"),
                'code' => 415
            ]);
        }

        $history = json_decode((string) $object->request, true);
        if (!is_array($history)) {
            $history = [];
        }

        $engine = strtolower((string) ($history['searchEngine'] ?? 'yandex')) === 'google' ? 'google' : 'yandex';
        $history['searchEngine'] = $engine;

        $regionId = (string) ($history['region'] ?? $object->region ?? '');
        if ($regionId !== '') {
            $history['region'] = $regionId;
            $meta = \App\Support\CompetitorSearchRegions::find($engine, $regionId);
            if (is_array($meta)) {
                $history['regionName'] = (string) ($meta['name'] ?? $meta['text'] ?? $regionId);
                $history['regionText'] = (string) ($meta['text'] ?? $meta['name'] ?? $regionId);
            }
        }

        return response()->json([
            'history' => $history,
        ]);
    }

    public function getHistoryInfoV2(Request $request): JsonResponse
    {
        if ($request->boolean('server_side')) {
            return $this->getHistoryInfoV2ServerSide($request);
        }

        $projects = RelevanceHistory::where('project_relevance_history_id', $request->historyId)
            ->with(['results:id,project_id,average_values'])
            ->latest('id')
            ->get([
                'id',
                'created_at',
                'region',
                'main_link',
                'points',
                'position',
                'user_id',
                'coverage',
                'coverage_tf',
                'width',
                'density',
                'phrase',
                'state',
                'comment',
                'request',
            ]);

        if ($projects->isEmpty()) {
            return response()->json([
                'object' => [],
            ]);
        }

        foreach ($projects as $project) {
            $project['region_name'] = \App\Common::getRegionName((string) $project->region);
            $avgRaw = $project->results ? ($project->results->average_values ?? null) : null;
            if ($avgRaw !== null && $avgRaw !== '') {
                $project['average_values'] = json_decode($avgRaw, true);
            } else {
                $project['average_values'] = null;
            }
            $serp = RelevanceHistory::serpMetaFromRequest($project->request);
            $project['search_engine'] = $serp['search_engine'];
            $project['search_engine_label'] = $serp['search_engine_label'];
            $project['top'] = $serp['top'];
            $project['top_label'] = $serp['top_label'];
            unset($project->request);
            $project->unsetRelation('results');
        }

        $ownerId = $projects[0]->user_id;
        $admin = User::isUserAdmin();
        $userId = Auth::id();

        $share = RelevanceSharing::where('user_id', '=', $userId)
            ->where('owner_id', '=', $ownerId)
            ->where('access', '=', 2)
            ->first();

        if ($ownerId != $userId && !isset($share) && !$admin) {
            return response()->json([
                'success' => false,
                'message' => __("You don't have access to this object"),
                'code' => 415
            ]);
        }

        $responseObject = [];
        foreach ($projects as $project) {
            $responseObject[$project->phrase][] = $project->toArray();
        }

        return response()->json([
            'object' => $responseObject
        ]);
    }

    /**
     * Серверная пагинация, сортировка и поиск для списка по ключевым фразам (#list-history).
     */
    private function getHistoryInfoV2ServerSide(Request $request): JsonResponse
    {
        $historyId = (int) $request->input('historyId', 0);
        $history = ProjectRelevanceHistory::where('id', '=', $historyId)->first();
        if (! $this->canAccessProjectHistory($history)) {
            return response()->json([
                'draw' => (int) $request->input('draw', 1),
                'recordsTotal' => 0,
                'recordsFiltered' => 0,
                'data' => [],
                'code' => 415,
                'message' => __("You don't have access to this object"),
            ]);
        }

        $model = new RelevanceHistory();
        $table = $model->getTable();
        $conn = $model->getConnection();

        $latestSub = $conn->table($table)
            ->selectRaw('MAX(id) as max_id')
            ->where('project_relevance_history_id', $historyId)
            ->groupBy('phrase');

        $baseQuery = RelevanceHistory::query()
            ->joinSub($latestSub, 'latest_phrase', function ($join) use ($table) {
                $join->on($table . '.id', '=', 'latest_phrase.max_id');
            });

        $recordsTotal = (clone $baseQuery)->count();

        $query = clone $baseQuery;

        $globalSearch = trim((string) data_get($request->input('search'), 'value', ''));
        if ($globalSearch !== '') {
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $globalSearch) . '%';
            $regionIds = $this->findRegionIdsBySearch($globalSearch);
            $query->where(function ($sub) use ($table, $like, $regionIds) {
                $sub->where($table . '.phrase', 'like', $like)
                    ->orWhere($table . '.main_link', 'like', $like)
                    ->orWhere($table . '.comment', 'like', $like)
                    ->orWhere($table . '.region', 'like', $like);
                if ($regionIds !== []) {
                    $sub->orWhereIn($table . '.region', $regionIds);
                }
            });
        }

        $dateMin = trim((string) $request->input('date_min', ''));
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateMin)) {
            $query->where($table . '.created_at', '>=', $dateMin . ' 00:00:00');
        }

        $dateMax = trim((string) $request->input('date_max', ''));
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateMax)) {
            $query->where($table . '.created_at', '<=', $dateMax . ' 23:59:59');
        }

        $phraseQ = trim((string) $request->input('phrase', ''));
        if ($phraseQ !== '') {
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $phraseQ) . '%';
            $query->where($table . '.phrase', 'like', $like);
        }

        $regionQ = trim((string) $request->input('region', ''));
        if ($regionQ !== '') {
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $regionQ) . '%';
            $regionIds = $this->findRegionIdsBySearch($regionQ);
            $query->where(function ($sub) use ($table, $like, $regionIds) {
                $sub->where($table . '.region', 'like', $like);
                if ($regionIds !== []) {
                    $sub->orWhereIn($table . '.region', $regionIds);
                }
            });
        }

        $mainPageQ = trim((string) $request->input('main_page', ''));
        if ($mainPageQ !== '') {
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $mainPageQ) . '%';
            $query->where($table . '.main_link', 'like', $like);
        }

        $numericRanges = [
            'position' => ['min_position', 'max_position'],
            'points' => ['min_points', 'max_points'],
            'coverage' => ['min_coverage', 'max_coverage'],
            'coverage_tf' => ['min_coverage_tf', 'max_coverage_tf'],
            'width' => ['min_width', 'max_width'],
            'density' => ['min_density', 'max_density'],
        ];
        foreach ($numericRanges as $col => [$minKey, $maxKey]) {
            $minVal = $request->input($minKey);
            if ($minVal !== null && $minVal !== '' && is_numeric($minVal)) {
                $query->where($table . '.' . $col, '>=', (float) $minVal);
            }
            $maxVal = $request->input($maxKey);
            if ($maxVal !== null && $maxVal !== '' && is_numeric($maxVal)) {
                $query->where($table . '.' . $col, '<=', (float) $maxVal);
            }
        }

        $recordsFiltered = (clone $query)->count();

        $orderColIdx = (int) data_get($request->input('order'), '0.column', 1);
        $orderDir = strtolower((string) data_get($request->input('order'), '0.dir', 'desc')) === 'asc' ? 'asc' : 'desc';
        $orderMap = [
            1 => $table . '.created_at',
            2 => $table . '.phrase',
            3 => $table . '.region',
            4 => $table . '.main_link',
            5 => $table . '.position',
            6 => $table . '.points',
            7 => $table . '.coverage',
            8 => $table . '.coverage_tf',
            9 => $table . '.width',
            10 => $table . '.density',
        ];
        $orderCol = $orderMap[$orderColIdx] ?? ($table . '.created_at');

        $start = max(0, (int) $request->input('start', 0));
        $length = (int) $request->input('length', 25);
        if ($length <= 0 || $length > 200) {
            $length = 25;
        }

        $rows = $query
            ->orderBy($orderCol, $orderDir)
            ->orderByDesc($table . '.id')
            ->offset($start)
            ->limit($length)
            ->get([
                $table . '.id',
                $table . '.created_at',
                $table . '.region',
                $table . '.main_link',
                $table . '.points',
                $table . '.position',
                $table . '.coverage',
                $table . '.coverage_tf',
                $table . '.width',
                $table . '.density',
                $table . '.phrase',
                $table . '.state',
            ]);

        $data = [];
        foreach ($rows as $row) {
            $pos = $row->position;
            if ((int) $pos === 0) {
                $pos = 'вне ТОП-100';
            }
            $data[] = [
                'id' => $row->id,
                'date' => (string) $row->created_at,
                'phrase' => $row->phrase !== null ? (string) $row->phrase : '',
                'region' => Common::getRegionName((string) $row->region),
                'link' => (string) ($row->main_link ?? ''),
                'position' => $pos,
                'points' => $row->points,
                'coverage' => $row->coverage,
                'coverage_tf' => $row->coverage_tf,
                'width' => $row->width,
                'density' => $row->density,
            ];
        }

        return response()->json([
            'draw' => (int) $request->input('draw', 1),
            'recordsTotal' => $recordsTotal,
            'recordsFiltered' => $recordsFiltered,
            'data' => $data,
        ]);
    }

    /**
     * История проверок по одной фразе проекта (для раскрытия строки в #list-history).
     */
    public function getPhraseStoriesV2(Request $request): JsonResponse
    {
        $historyId = (int) $request->input('historyId', 0);
        $history = ProjectRelevanceHistory::where('id', '=', $historyId)->first();
        if (! $this->canAccessProjectHistory($history)) {
            return response()->json([
                'success' => false,
                'message' => __("You don't have access to this object"),
                'code' => 415,
            ]);
        }

        $phrase = $request->input('phrase');
        $query = RelevanceHistory::where('project_relevance_history_id', $historyId)
            ->with(['results:id,project_id,average_values'])
            ->latest('id')
            ->limit(200);

        if ($phrase === null || $phrase === '') {
            $query->where(function ($sub) {
                $sub->whereNull('phrase')->orWhere('phrase', '');
            });
        } else {
            $query->where('phrase', (string) $phrase);
        }

        $rows = $query->get([
            'id',
            'created_at',
            'region',
            'main_link',
            'points',
            'position',
            'user_id',
            'coverage',
            'coverage_tf',
            'width',
            'density',
            'phrase',
            'state',
            'comment',
            'calculate',
            'request',
        ]);

        foreach ($rows as $row) {
            $this->hydrateStoryRow($row);
        }

        return response()->json([
            'rows' => $rows,
        ]);
    }

    public function removeEmptyResults(Request $request): JsonResponse
    {
        $userId = Auth::id();
        $main = ProjectRelevanceHistory::where('id', '=', $request->id)->first();
        $admin = User::isUserAdmin();
        $share = RelevanceSharing::where('user_id', '=', $userId)
            ->where('owner_id', '=', $main->user_id)
            ->where('access', '=', 2)
            ->first();

        if ($main->user_id != $userId && !isset($share) && !$admin) {
            return response()->json([
                'success' => false,
                'message' => __("You don't have access to this object"),
                'code' => 415
            ]);
        }

        $items = $this->getUniqueScanned($request->id);

        foreach ($items as $link) {
            $records = RelevanceHistory::where('comment', '!=', '')
                ->where('main_link', '=', $link->main_link)
                ->where('phrase', '=', $link->phrase)
                ->where('region', '=', $link->region)
                ->where('project_relevance_history_id', '=', $request->id)
                ->latest('last_check')
                ->get();
            if (count($records) >= 1) {
                RelevanceHistory::where('comment', '=', '')
                    ->where('main_link', '=', $link->main_link)
                    ->where('phrase', '=', $link->phrase)
                    ->where('region', '=', $link->region)
                    ->where('project_relevance_history_id', '=', $request->id)
                    ->delete();
            } else {
                $records = RelevanceHistory::where('comment', '=', '')
                    ->where('main_link', '=', $link->main_link)
                    ->where('phrase', '=', $link->phrase)
                    ->where('region', '=', $link->region)
                    ->where('project_relevance_history_id', '=', $request->id)
                    ->latest('last_check')
                    ->get();
                $iterator = 0;
                foreach ($records as $key => $record) {
                    if ($key != array_key_first($records->toArray())) {
                        $iterator++;
                        $record->delete();
                    }
                }
            }
        }

        $info = ProjectRelevanceHistory::calculateInfo($main);
        $removed = ProjectRelevanceHistory::where('id', '=', $request->id)
            ->where('count_sites', '=', 0)->delete();

        return response()->json([
            'success' => true,
            'message' => __('Success'),
            'points' => $info['points'],
            'countSites' => $info['count'],
            'countChecks' => $info['countChecks'],
            'avgPosition' => $info['avgPosition'],
            'objectId' => $request->id,
            'removed' => $removed,
            'code' => 200
        ]);
    }

    public function removeEmptyResultsFilters(Request $request): JsonResponse
    {
        $userId = Auth::id();
        $main = ProjectRelevanceHistory::where('id', '=', $request->id)->first();
        $admin = User::isUserAdmin();
        $share = RelevanceSharing::where('user_id', '=', $userId)
            ->where('owner_id', '=', $main->user_id)
            ->where('access', '=', 2)
            ->first();

        if ($main->user_id != $userId && !isset($share) && !$admin) {
            return response()->json([
                'success' => false,
                'message' => __("You don't have access to this object"),
                'code' => 415
            ]);
        }

        $query = RelevanceHistory::where('project_relevance_history_id', '=', $request->id);

        if (isset($request->positionAfter)) {
            $query->where('position', '>=', $request->positionAfter);
        }

        if (isset($request->positionBefore)) {
            $query->where('position', '<=', $request->positionBefore);
        }

        if (isset($request->after)) {
            $query->where('last_check', '>=', $request->after);
        }

        if (isset($request->before)) {
            $query->where('last_check', '<=', $request->before);
        }

        if (isset($request->comment)) {
            $query->where('comment', '=', $request->comment);
        }

        if (isset($request->phrase)) {
            $query->where('phrase', '=', $request->phrase);
        }

        if ($request->region === 'all') {
            $query->where('region', '!=', 0);
        } elseif ($request->region !== 'none') {
            $query->where('region', '=', $request->region);
        }

        if (isset($request->link)) {
            $query->where('main_link', '=', $request->link);
        }

        $count = $query->delete();

        $info = ProjectRelevanceHistory::calculateInfo($main);
        $removed = ProjectRelevanceHistory::where('id', '=', $request->id)
            ->where('count_sites', '=', 0)->delete();

        return response()->json([
            'success' => true,
            'message' => __('It was deleted') . ' ' . $count . ' ' . __('projects'),
            'points' => $info['points'],
            'countSites' => $info['count'],
            'countChecks' => $info['countChecks'],
            'avgPosition' => $info['avgPosition'],
            'objectId' => $request->id,
            'removed' => $removed,
            'code' => 200
        ]);
    }

    function checkQueueScanState(Request $request): JsonResponse
    {
        $project = RelevanceHistory::where('id', '=', $request->id)->first();

        if ($project->state == 1) {
            $newProject = RelevanceHistory::where('id', '!=', $request->id)
                ->where('id', '>', $request->id)
                ->where('user_id', '=', $project->user_id)
                ->latest('id')
                ->first();

            return response()->json([
                'message' => 'success',
                'newProject' => $newProject
            ]);
        }

        return response()->json([
            'message' => 'wait',
        ]);
    }

    public function repeatScanUniqueSites(Request $request): JsonResponse
    {
        $ownerId = $this->checkAccess($request);
        $items = $this->getUniqueScanned($request->id);

        $ids = [];
        foreach ($items as $item) {
            $record = RelevanceHistory::where('main_link', '=', $item->main_link)
                ->where('project_relevance_history_id', '=', $request->id)
                ->where('phrase', '=', $item->phrase)
                ->where('region', '=', $item->region)
                ->where('calculate', '=', 1)
                ->latest('last_check')
                ->first();

            if (!$request->attributes->has('relevance_launch_id')) $request->attributes->set('relevance_launch_id', (string) \Illuminate\Support\Str::uuid());
            RelevanceHistoryQueue::dispatch(
                $ownerId,
                \App\Support\RelevanceJobOrigin::cabinet(json_decode($record->request, true) ?: [], 'batch', (string) $request->attributes->get('relevance_launch_id')),
                $record->id
            )->onQueue($request->input('queue', RelevanceController::MEDIUM_QUEUE))
                ->onConnection('database');

            $record->state = 0;
            $record->save();

            $ids[] = $record->id;
        }

        return response()->json([
            'success' => false,
            'code' => 200,
            'message' => __('Your tasks have been successfully added to the queue'),
            'object' => $ids,
        ]);
    }

    public static function checkAccess($request)
    {
        $userId = Auth::id();
        $project = ProjectRelevanceHistory::where('id', '=', $request->id)->first();
        $admin = User::isUserAdmin();
        $share = RelevanceSharing::where('user_id', '=', $userId)
            ->where('owner_id', '=', $project->user_id)
            ->where('access', '=', 2)
            ->first();

        if ($project->user_id != $userId && !isset($share) && !$admin) {
            return response()->json([
                'success' => false,
                'code' => 415,
                'message' => __("You don't have access to this object")
            ]);
        }

        return $project->user_id;
    }

    public static function getUniqueScanned($id): Collection
    {
        return RelevanceHistory::where('project_relevance_history_id', '=', $id)
            ->distinct(['main_link', 'phrase', 'region'])
            ->get(['main_link', 'phrase', 'region']);
    }

    public function rescanProjects(Request $request): JsonResponse
    {
        $admin = User::isUserAdmin();
        $userId = Auth::id();

        foreach (json_decode($request->ids, true) as $id) {
            $object = RelevanceHistory::where('id', '=', $id)->with('mainHistory')->first();
            $ownerId = $object->mainHistory->user_id;

            $share = RelevanceSharing::where('user_id', '=', $userId)
                ->where('owner_id', '=', $ownerId)
                ->where('access', '=', 2)
                ->first();

            if ($ownerId != $userId && !isset($share) && !$admin) {
                return response()->json([
                    'success' => false,
                    'message' => __("You don't have access to this object"),
                    'code' => 415
                ]);
            } else if ($object->state == 1 || $object->state == -1) {
                $object->state = 0;
                $object->save();

                if (!$request->attributes->has('relevance_launch_id')) $request->attributes->set('relevance_launch_id', (string) \Illuminate\Support\Str::uuid());
                RelevanceHistoryQueue::dispatch(
                    $ownerId,
                    \App\Support\RelevanceJobOrigin::cabinet(json_decode($object->request, true) ?: [], 'batch', (string) $request->attributes->get('relevance_launch_id')),
                    $id
                )->onQueue(UsersJobs::getPriority($ownerId))->onConnection('database');
            }

            ProjectRelevanceThough::where('id', '=', $request->thoughId)->update(['cleaning_state' => 1]);
        }

        return response()->json([
            'success' => false,
            'message' => 'Проекты успешно добавлены в очередь на повторный анализ',
            'code' => 200
        ]);
    }

    function checkAnalyseProgress(Request $request): JsonResponse
    {
        $object = RelevanceHistory::where('id', '=', $request->id)->first();

        if ($object === null) {
            return response()->json([
                'message' => 'error',
                'code' => 500,
            ]);
        }

        $this->reconcileQueueState($object);
        $object->refresh();

        if ($object->state == 0) {
            return response()->json([
                'message' => 'wait',
                'code' => 200
            ]);
        } else if ($object->state == -1) {
            return response()->json([
                'message' => 'error',
                'code' => 200
            ]);
        }

        $latest = RelevanceHistory::where('project_relevance_history_id', '=', $object->project_relevance_history_id)
            ->orderByDesc('id')
            ->first();

        $sinceId = (int) $request->input('since_id', 0);
        if ($sinceId > 0 && ($latest === null || (int) $latest->id <= $sinceId)) {
            return response()->json([
                'message' => 'wait',
                'code' => 200,
            ]);
        }

        // Результаты (average_values) пишутся после создания строки истории —
        // без них UI рисует «голые» цифры без заливки.
        if ($latest !== null) {
            $latest->loadMissing(['results:id,project_id,average_values']);
            $avgRaw = $latest->results ? ($latest->results->average_values ?? null) : null;
            if ($avgRaw === null || $avgRaw === '') {
                return response()->json([
                    'message' => 'wait',
                    'code' => 200,
                ]);
            }
        }

        try {
            return response()->json([
                'message' => 'success',
                'code' => 200,
                'completedHistoryId' => $latest ? (int) $latest->id : (int) $object->id,
                // Полная строка для #history_table (row.add); show-history берёт только id.
                'newObject' => $latest ? $this->formatHistoryTableRow($latest) : null,
            ]);
        } catch (Throwable $e) {
            return response()->json([
                'message' => 'error',
                'code' => 500,
            ]);
        }

    }

    /**
     * Компактный payload строки истории без тяжёлых полей (request/html/sites).
     */
    private function formatHistoryTableRow(RelevanceHistory $history): array
    {
        $history->loadMissing(['results:id,project_id,average_values']);

        $averageValues = $history->results ? ($history->results->average_values ?? null) : null;
        if ($averageValues !== null && $averageValues !== '') {
            $averageValues = json_decode($averageValues, true);
        } else {
            $averageValues = null;
        }

        return [
            'id' => (int) $history->id,
            'last_check' => $history->last_check,
            'comment' => (string) ($history->comment ?? ''),
            'phrase' => $history->phrase,
            'region' => $history->region,
            'region_name' => \App\Common::getRegionName((string) $history->region),
            'main_link' => $history->main_link,
            'position' => $history->position,
            'points' => $history->points,
            'coverage' => $history->coverage,
            'coverage_tf' => $history->coverage_tf,
            'width' => $history->width,
            'density' => $history->density,
            'calculate' => (bool) $history->calculate,
            'state' => (int) $history->state,
            'average_values' => $averageValues,
        ];
    }

    private function reconcileQueueState(RelevanceHistory $object): void
    {
        if ((int) $object->state !== 0) {
            return;
        }

        $newerCompleted = RelevanceHistory::where('project_relevance_history_id', '=', $object->project_relevance_history_id)
            ->where('id', '>', $object->id)
            ->where('state', '=', 1)
            ->orderByDesc('id')
            ->first();

        if ($newerCompleted === null) {
            return;
        }

        $newerCompletedAt = $newerCompleted->last_check ?? $newerCompleted->updated_at;
        if ($newerCompletedAt < $object->updated_at) {
            return;
        }

        $object->state = 1;
        $object->save();
    }

    public function showMissingWords(RelevanceHistoryResult $result)
    {
        $admin = User::isUserAdmin();
        $wordForms = json_decode(gzuncompress(base64_decode($result->unigram_table)), true);

        $result = [];
        foreach ($wordForms as $wordForm) {
            $key = array_key_first($wordForm);
            $elem = $wordForm[$key];

            if ($elem['repeatInLinkMainPage'] == 0 && $elem['repeatInTextMainPage'] == 0) {
                $result[$key] = $elem;
            }
        }

        return view('relevance-analysis.scan-result.missing-words', [
            'result' => $result,
            'admin' => $admin
        ]);
    }

    public function showChildrenRows(RelevanceHistoryResult $result): View
    {
        $admin = User::isUserAdmin();
        $wordForms = json_decode(gzuncompress(base64_decode($result->unigram_table)), true);

        $result = [];
        foreach ($wordForms as $wordForm) {
            foreach ($wordForm as $keyword => $word) {
                if ($keyword != 'total') {
                    $result[$keyword] = $word;
                }
            }
        }

        return view('relevance-analysis.scan-result.child-words', [
            'result' => $result,
            'admin' => $admin
        ]);
    }

    public function getFile(int $id, string $type)
    {
        $history = ProjectRelevanceHistory::where('id', '=', $id)->first();
        $admin = User::isUserAdmin();
        $userId = Auth::id();

        $share = RelevanceSharing::where('user_id', '=', $userId)
            ->where('owner_id', '=', $history->user_id)
            ->where('access', '=', 2)
            ->first();

        if ($history->user_id != $userId && !isset($share) && !$admin) {
            abort(403);
        }

        $file = Excel::download(new RelevanceStatisticsExport($id), 'relevance_statistics.' . $type);
        Common::fileExport($file, $type, 'relevance_statistics');
    }

    public function showDetail($url, $id, $search)
    {
        $history = RelevanceHistoryResult::where($search, $id)->latest('updated_at')->first();
        if ($history === null) {
            abort(404);
        }
        $url = str_replace('splittedSlashe', '/', $url);
        $sites = Common::uncompressArray($history->sites);
        if (! isset($sites[$url]['defaultHtml'])) {
            abort(404);
        }
        $html = gzuncompress(base64_decode($sites[$url]['defaultHtml']));
        if (! is_string($html) || $html === '') {
            abort(404);
        }

        $request = [];
        $row = RelevanceHistory::find($history->project_id);
        if ($row !== null && $row->request) {
            $decoded = json_decode($row->request, true);
            $request = is_array($decoded) ? $decoded : [];
        }
        $strip = Relevance::shouldStripNoindex($request['noIndex'] ?? null);

        return response(TextAnalyzer::annotateNoindexPreview($html, $strip))
            ->header('Content-Type', 'text/html; charset=UTF-8');
    }
}
