<?php

namespace App\Http\Controllers;

use App\Jobs\Relevance\RelevanceAnalyseQueue;
use App\Queue;
use App\RelevanceAnalyseResults;
use App\RelevanceAnalysisConfig;
use App\RelevanceHistory;
use App\Support\DemoCabinet;
use App\User;
use App\UsersJobs;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;

class RelevanceController extends Controller
{
    const HIGH_QUEUE = 'relevance_high_priority';
    const MEDIUM_QUEUE = 'relevance_medium_priority';
    const NORMAL_QUEUE = 'relevance_normal_priority';

    /**
     * @return View|RedirectResponse
     */
    public function index(Request $request)
    {
        // В демо сразу открываем готовый снимок — на пустой форме данных нет.
        if (DemoCabinet::isCurrentUser()) {
            $showcase = DemoCabinet::relevanceShowcasePath();
            if ($showcase) {
                return redirect($showcase);
            }
        }

        $admin = User::isUserAdmin();
        $config = RelevanceAnalysisConfig::first();

        $prefillLink = trim((string) $request->query('link', ''));
        $prefillPhrase = trim((string) $request->query('phrase', ''));
        if (mb_strlen($prefillPhrase) > 50) {
            $prefillPhrase = mb_substr($prefillPhrase, 0, 50);
        }

        $defaultEngine = 'yandex';
        $defaultRegion = \App\Support\CompetitorSearchRegions::defaultRegion($defaultEngine);

        return view('relevance-analysis.index', [
            'admin' => $admin,
            'config' => $config,
            'prefillLink' => $prefillLink !== '' ? $prefillLink : null,
            'prefillPhrase' => $prefillPhrase !== '' ? $prefillPhrase : null,
            'defaultSearchEngine' => $defaultEngine,
            'defaultRegion' => $defaultRegion,
        ]);
    }

    public function analyse(Request $request): JsonResponse
    {
        $cost = RelevanceHistory::serpRequestCost($request->all());
        if (RelevanceHistory::checkRelevanceAnalysisLimits($cost)) {
            return response()->json([
                'code' => 415,
                'message' => __('Your limits are exhausted this month')
            ]);
        }

        $request->validate([
            'link' => 'required|website',
            'phrase' => 'required|not_website|max:50',
        ], [
            'link.required' => __('A link to the landing page is required.'),
            'phrase.required' => __('The keyword is required to fill in.'),
            'phrase.max' => __('Maximum keyword length') . ' 50 ' . __('symbols'),
        ]);

        try {
            $queueRequest = $request->all();
            $queueRequest['_launch_source'] = 'cabinet';
            $queueRequest['_launch_mode'] = 'single';
            $queueRequest['_launch_id'] = (string) \Illuminate\Support\Str::uuid();
            RelevanceAnalyseQueue::dispatch($queueRequest, $request->input('exp'), Auth::id(), 'full')
                ->onQueue($request->input('queue', self::HIGH_QUEUE))
                ->onConnection('database');
        } catch (\Throwable $e) {
            var_dump($e);
        }

        return response()->json([
            'success' => true
        ]);
    }

    /**
     * Повторный анализ конкурентов с использованием html посадочной страницы, которая была получена во время прошлого запроса
     * @param Request $request
     * @return JsonResponse
     */
    public function repeatRelevanceAnalysis(Request $request): JsonResponse
    {
        if (RelevanceHistory::checkRelevanceAnalysisLimits()) {
            return response()->json([
                'code' => 415,
                'message' => __('Your limits are exhausted this month')
            ]);
        }

        $messages = [
            'link.required' => __('A link to the landing page is required.'),
        ];

        $request->validate([
            'link' => 'required|website',
        ], $messages);

        RelevanceAnalyseQueue::dispatch(\App\Support\RelevanceJobOrigin::cabinet($request->all(), 'single'), false, Auth::id(), 'competitors')
            ->onQueue(UsersJobs::getPriority(Auth::id()))
            ->onConnection('database');

        return response()->json([
            'success' => true
        ]);
    }

    /**
     * Парсинг посадочной страницы и забираем данные конкурентов полученые во время прошлого сканирования
     * @param Request $request
     * @return JsonResponse
     */
    public function repeatMainPageAnalysis(Request $request): JsonResponse
    {
        if (RelevanceHistory::checkRelevanceAnalysisLimits()) {
            return response()->json([
                'code' => 415,
                'message' => __('Your limits are exhausted this month')
            ]);
        }

        $messages = [
            'link.required' => __('A link to the landing page is required.'),
        ];

        $request->validate([
            'link' => 'required|website',
        ], $messages);

        RelevanceAnalyseQueue::dispatch(\App\Support\RelevanceJobOrigin::cabinet($request->all(), 'single'), false, Auth::id(), 'main')
            ->onQueue(UsersJobs::getPriority(Auth::id()))
            ->onConnection('database');

        return response()->json([
            'success' => true
        ]);
    }

    public function createQueue(): View
    {
        $config = RelevanceAnalysisConfig::first();
        $admin = User::isUserAdmin();
        $defaultEngine = 'yandex';
        $defaultRegion = \App\Support\CompetitorSearchRegions::defaultRegion($defaultEngine);

        return view('relevance-analysis.queue', [
            'config' => $config,
            'admin' => $admin,
            'defaultSearchEngine' => $defaultEngine,
            'defaultRegion' => $defaultRegion,
        ]);
    }

    public function createTaskQueue(Request $request): JsonResponse
    {
        $rows = array_values(array_filter(array_map('trim', explode("\n", (string) $request->params)), static function ($row) {
            return $row !== '';
        }));
        $perRow = RelevanceHistory::serpRequestCost($request->all());
        if (RelevanceHistory::checkRelevanceAnalysisLimits(count($rows) * $perRow)) {
            return response()->json([
                'code' => 415,
                'message' => __('Your limits are exhausted this month')
            ]);
        }

        $counter = 0;
        foreach ($rows as $row) {
            $counter += Queue::addInQueue($row, $request);
        }

        UsersJobs::updateOrCreate(
            ['user_id' => Auth::id()],
            ['count_jobs' => DB::raw('count_jobs + ' . $counter)]
        );

        return response()->json([
            'code' => 200
        ]);
    }

    public static function errorResponse($request, $e): JsonResponse
    {
        Log::debug('relevance scan error', [
            'message' => $e->getMessage(),
            'line' => $e->getLine(),
            'file' => $e->getFile(),
            'request' => $request->all()
        ]);

        return response()->json()->setStatusCode(500);
    }

    public function removePageHistory(Request $request)
    {
        RelevanceAnalyseResults::where('user_id', '=', Auth::id())
            ->where('page_hash', '=', $request['pageHash'])
            ->delete();
    }

}
