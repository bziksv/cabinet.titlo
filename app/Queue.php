<?php

namespace App;

use App\Http\Controllers\RelevanceController;
use App\Jobs\Relevance\RelevanceHistoryQueue;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;

class Queue
{

    public static function addInQueue($row, $request): int
    {
        $count = 0;

        try {
            $userId = Auth::id();
            $item = explode(';', $row);
            $link = parse_url(trim($item[1]));

            if (count($item) == 2 && isset($link['host'])) {
                $count++;
                $queueRequest = $request->all();
                $queueRequest['_launch_source'] = 'cabinet';
                $queueRequest['_launch_mode'] = 'batch';
                $launchId = $request->attributes->get('relevance_launch_id');
                if (!$launchId) {
                    $launchId = (string) \Illuminate\Support\Str::uuid();
                    $request->attributes->set('relevance_launch_id', $launchId);
                }
                $queueRequest['_launch_id'] = $launchId;
                $historyId = Queue::prepareHistory($queueRequest, trim($item[1]), $userId, trim($item[0]));

                RelevanceHistoryQueue::dispatch(
                    $userId,
                    $queueRequest,
                    $historyId,
                    trim($item[1]),
                    trim($item[0])
                )->onQueue($request->input('queue', RelevanceController::MEDIUM_QUEUE));
            }
        } catch (\Throwable $e) {

        }

        return $count;
    }

    /**
     * @param $request
     * @param $link
     * @param $userId
     * @param $phrase
     * @return int
     */
    public static function prepareHistory($request, $link, $userId, $phrase): int
    {
        $time = Carbon::now()->toDateTimeString();

        $mainHistory = ProjectRelevanceHistory::createOrUpdate(parse_url($link)['host'], $time, $userId);

        $default = [
            'mainPoints' => 0,
            'coverage' => 0,
            'coverageTf' => 0,
            'width' => 0,
            'density' => 0,
            'position' => 0,
        ];

        return RelevanceHistory::createOrUpdate(
            $phrase,
            $link,
            $request,
            $default,
            $time,
            $mainHistory,
            false,
            0
        );
    }
}
