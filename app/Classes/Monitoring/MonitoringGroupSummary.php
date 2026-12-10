<?php

namespace App\Classes\Monitoring;

use Carbon\Carbon;
use Illuminate\Database\Connection;

class MonitoringGroupSummary
{
    public const TOPS = [1, 3, 5, 10, 20, 50, 100];

    public static function build(Connection $db, int $projectId, ?int $engineId): array
    {
        $groups = $db->table('monitoring_groups as g')
            ->leftJoin('monitoring_keywords as k', function ($join) {
                $join->on('k.monitoring_group_id', '=', 'g.id')
                    ->on('k.monitoring_project_id', '=', 'g.monitoring_project_id');
            })
            ->where('g.monitoring_project_id', $projectId)
            ->selectRaw('g.id, g.name, COUNT(k.id) as total')
            ->groupBy('g.id', 'g.name')
            ->orderBy('g.name')
            ->orderBy('g.id');

        $date = null;
        if ($engineId !== null) {
            $positions = $db->table('monitoring_positions as p')
                ->join('monitoring_keywords as kw', 'kw.id', '=', 'p.monitoring_keyword_id')
                ->where('p.monitoring_searchengine_id', $engineId)
                ->where('kw.monitoring_project_id', $projectId);

            $latestAt = (clone $positions)->orderByDesc('p.created_at')->value('p.created_at');
            if ($latestAt !== null) {
                $start = Carbon::parse($latestAt)->startOfDay();
                $date = $start->toDateString();
                $latestIds = $positions->where('p.created_at', '>=', $start->toDateTimeString())
                    ->where('p.created_at', '<', $start->copy()->addDay()->toDateTimeString())
                    ->selectRaw('MAX(p.id) as id, p.monitoring_keyword_id')
                    ->groupBy('p.monitoring_keyword_id');

                $groups->leftJoinSub($latestIds, 'latest', function ($join) {
                    $join->on('latest.monitoring_keyword_id', '=', 'k.id');
                })->leftJoin('monitoring_positions as pos', 'pos.id', '=', 'latest.id')
                    ->selectRaw('AVG(CASE WHEN pos.position > 0 THEN pos.position END) as average');
                foreach (self::TOPS as $top) {
                    $groups->selectRaw("SUM(CASE WHEN pos.position BETWEEN 1 AND ? THEN 1 ELSE 0 END) as top_{$top}", [$top]);
                }
            }
        }

        $rows = $groups->get()->map(static function ($row) use ($date) {
            $row->total = (int) $row->total;
            foreach (self::TOPS as $top) {
                $field = 'top_' . $top;
                $row->$field = $date !== null && $row->total > 0 ? (int) $row->$field : null;
            }
            $row->average = isset($row->average) ? round((float) $row->average, 1) : null;
            $row->top_10_percent = $row->top_10 !== null ? round(100 * $row->top_10 / $row->total, 1) : null;

            return $row;
        })->sortByDesc(static function ($row) {
            return $row->top_10_percent ?? -1;
        })->values();

        return ['date' => $date, 'rows' => $rows];
    }
}
