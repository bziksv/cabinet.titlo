<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\IntegrationAnalysis;
use App\RelevanceHistory;
use App\Services\Integration\RelevanceAnalysisService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;

class RelevanceAnalysisController extends Controller
{
    /** @var RelevanceAnalysisService */
    protected $analyses;

    public function __construct(RelevanceAnalysisService $analyses)
    {
        $this->analyses = $analyses;
    }

    public function store(Request $request): JsonResponse
    {
        try {
            $analysis = $this->analyses->start(
                Auth::user(),
                $request->attributes->get('integration_api_key'),
                $request->all()
            );
        } catch (InvalidArgumentException $e) {
            $msg = $e->getMessage();
            $code = $msg === 'relevance_limit_exhausted' ? 429 : 422;
            return response()->json([
                'error' => $msg,
                'message' => $msg === 'relevance_limit_exhausted'
                    ? 'Monthly relevance limit exhausted'
                    : $msg,
            ], $code);
        } catch (\Throwable $e) {
            $requestId = (string) \Illuminate\Support\Str::uuid();
            \Illuminate\Support\Facades\Log::error('relevance analysis start failed', [
                'request_id' => $requestId,
                'message' => $e->getMessage(),
            ]);

            return response()->json([
                'error' => 'server_error',
                'message' => mb_substr($e->getMessage(), 0, 300),
                'request_id' => $requestId,
            ], 500);
        }

        return response()->json([
            'analysis_id' => $analysis->public_id,
            'status' => $analysis->status,
        ], 202);
    }

    public function show(string $id): JsonResponse
    {
        $analysis = IntegrationAnalysis::where('public_id', $id)
            ->where('user_id', Auth::id())
            ->first();

        if (!$analysis) {
            return response()->json(['error' => 'not_found'], 404);
        }

        $analysis = $this->analyses->refreshStatus($analysis);

        return response()->json([
            'analysis_id' => $analysis->public_id,
            'status' => $analysis->status,
            'progress' => $this->analyses->progressPercent($analysis),
            'history_id' => $analysis->history_id,
            'url' => $analysis->url,
            'phrase' => $analysis->phrase,
            'error' => $analysis->error,
        ]);
    }

    public function historiesIndex(Request $request): JsonResponse
    {
        $url = trim((string) $request->query('url', ''));
        $phrase = trim((string) $request->query('phrase', ''));
        $limit = (int) $request->query('limit', 10);
        if ($limit < 1) {
            $limit = 1;
        }
        if ($limit > 30) {
            $limit = 30;
        }

        if ($url === '' && $phrase === '') {
            return response()->json([
                'error' => 'url_or_phrase_required',
                'message' => 'Pass url and/or phrase',
            ], 422);
        }

        $items = $this->analyses->listHistoriesForLanding(
            Auth::user(),
            $url !== '' ? $url : null,
            $phrase !== '' ? $phrase : null,
            $limit,
            trim((string) $request->query('site_host', '')) ?: null
        );

        $latest = $items[0] ?? null;

        return response()->json([
            'latest' => $latest,
            'items' => $items,
            'count' => count($items),
        ]);
    }

    public function history(int $historyId): JsonResponse
    {
        $history = RelevanceHistory::where('id', $historyId)
            ->where('user_id', Auth::id())
            ->with(['results:id,project_id,average_values'])
            ->first();

        if (!$history) {
            return response()->json(['error' => 'not_found'], 404);
        }

        return response()->json($this->analyses->historyDetail($history));
    }

    public function missingPhrases(Request $request, int $historyId): JsonResponse
    {
        $history = RelevanceHistory::where('id', $historyId)
            ->where('user_id', Auth::id())
            ->first();

        if (!$history) {
            return response()->json(['error' => 'not_found'], 404);
        }

        $filter = strtolower((string) $request->query('filter', 'zero'));
        if (!in_array($filter, ['zero', 'diff', 'all'], true)) {
            $filter = 'zero';
        }

        $mode = strtolower((string) $request->query('mode', ''));
        if ($mode === 'tlp') {
            $tlp = $this->analyses->tlpForGeneration($history);
            return response()->json([
                'history_id' => $history->id,
                'mode' => 'tlp',
                'sort' => 'tfidf_top',
                'missing' => $tlp['missing'],
                'diff' => $tlp['diff'],
                'missing_total' => $tlp['missing_total'],
                'diff_total' => $tlp['diff_total'],
                'defaults' => [
                    'missing_limit' => (int) config('integration_api.tlp_missing_limit', 300),
                    'diff_limit' => (int) config('integration_api.tlp_diff_limit', 5),
                ],
            ]);
        }

        $data = $this->analyses->missingPhrases($history, $filter);

        return response()->json([
            'history_id' => $history->id,
            'filter' => $filter,
            'phrases' => $data['phrases'],
            'unigram' => $data['unigram'],
        ]);
    }

    public function clouds(Request $request, int $historyId): JsonResponse
    {
        $history = RelevanceHistory::where('id', $historyId)
            ->where('user_id', Auth::id())
            ->first();

        if (!$history) {
            return response()->json(['error' => 'not_found'], 404);
        }

        $limit = (int) $request->query('limit', 100);
        $clouds = $this->analyses->cloudsForHistory($history, $limit);

        return response()->json([
            'history_id' => $history->id,
            'competitors' => $clouds['competitors'],
            'landing' => $clouds['landing'],
        ]);
    }

    public function createPublicShare(Request $request, int $historyId): JsonResponse
    {
        $history = RelevanceHistory::where('id', $historyId)
            ->where('user_id', Auth::id())
            ->first();

        if (!$history) {
            return response()->json(['error' => 'not_found'], 404);
        }

        $ttlDays = \App\Support\RelevancePublicShareTtl::normalize($request->input('ttl_days', 30));
        $share = \App\RelevanceHistoryPublicShare::issueForHistory($history, (int) Auth::id(), $ttlDays);

        return response()->json([
            'history_id' => $history->id,
            'url' => $share->publicUrl(),
            'token' => $share->token,
            'expires_at' => $share->expires_at ? $share->expires_at->toIso8601String() : null,
            'expires_label' => $share->expiresLabel(),
            'ttl_days' => $ttlDays,
        ], 201);
    }

    public function showPublicShare(int $historyId): JsonResponse
    {
        $history = RelevanceHistory::where('id', $historyId)
            ->where('user_id', Auth::id())
            ->first();

        if (!$history) {
            return response()->json(['error' => 'not_found'], 404);
        }

        $share = \App\RelevanceHistoryPublicShare::activeForHistory($history->id);
        if (!$share) {
            return response()->json([
                'history_id' => $history->id,
                'active' => false,
            ]);
        }

        return response()->json([
            'history_id' => $history->id,
            'active' => true,
            'url' => $share->publicUrl(),
            'token' => $share->token,
            'expires_at' => $share->expires_at ? $share->expires_at->toIso8601String() : null,
            'expires_label' => $share->expiresLabel(),
            'ttl_days' => $share->ttl_days,
        ]);
    }

    public function revokePublicShare(int $historyId): JsonResponse
    {
        $history = RelevanceHistory::where('id', $historyId)
            ->where('user_id', Auth::id())
            ->first();

        if (!$history) {
            return response()->json(['error' => 'not_found'], 404);
        }

        $n = \App\RelevanceHistoryPublicShare::revokeForHistory($history->id, (int) Auth::id());

        return response()->json([
            'history_id' => $history->id,
            'revoked' => $n,
        ]);
    }
}
