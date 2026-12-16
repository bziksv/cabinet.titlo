<?php

namespace App;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;


class ProjectRelevanceHistory extends Model
{
    protected $table = 'project_relevance_history';

    protected $guarded = [];

    public function stories(): HasMany
    {
        return $this->hasMany(RelevanceHistory::class)->orderByDesc('last_check');
    }
    public function story(): hasOne
    {
        return $this->hasOne(RelevanceHistory::class)->orderByDesc('last_check');
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'relevance_sharing', 'project_id');
    }

    public function user(): HasOne
    {
        return $this->hasOne(User::class, 'id', 'user_id');
    }

    public function sharing(): HasMany
    {
        return $this->hasMany(RelevanceSharing::class, 'project_id', 'id');
    }

    public function publicShare(): HasOne
    {
        return $this->hasOne(RelevancePublicShare::class, 'project_id', 'id');
    }

    public function relevanceTags(): BelongsToMany
    {
        return $this->belongsToMany(RelevanceTags::class, 'project_relevance_history_tags', 'relevance_history_id', 'tags_id');
    }

    public static function calculateInfo($main): array
    {
        $points = 0;
        $position = 0;

        $model = new RelevanceHistory();
        $connection = $model->getConnection();
        $table = $connection->getTablePrefix() . $model->getTable();
        $projectId = (int) $main->id;

        // Один проход без longtext (sites/html по сотни KB): раньше был запрос на каждую
        // пару link+phrase+region — у крупных проектов это тысячи select * и > timeout воркера.
        $count = (int) $connection->selectOne(
            "SELECT COUNT(*) AS c FROM (SELECT 1 FROM `{$table}` WHERE project_relevance_history_id = ? GROUP BY main_link, phrase, region) g",
            [$projectId]
        )->c;

        $latest = $connection->select(
            "SELECT points, position FROM (
                SELECT points, position,
                    ROW_NUMBER() OVER (PARTITION BY main_link, phrase, region ORDER BY last_check DESC, id DESC) AS rn
                FROM `{$table}`
                WHERE project_relevance_history_id = ? AND calculate = 1
            ) t WHERE rn = 1",
            [$projectId]
        );

        foreach ($latest as $record) {
            $points += $record->points;
            $position += $record->position == 0 ? 100 : $record->position;
        }

        if ($count != 0) {
            $points = $points / $count;
            $position = $position / $count;
        }
        $countChecks = RelevanceHistory::where('project_relevance_history_id', '=', $main->id)->count();

        $main->count_sites = $count;
        $main->total_points = $points;
        $main->count_checks = $countChecks;
        $main->avg_position = $position;
        $main->save();

        return [
            'points' => $points,
            'count' => $count,
            'countChecks' => $countChecks,
            'avgPosition' => $position
        ];
    }

    public static function createOrUpdate($host, $time, $userId): ProjectRelevanceHistory
    {
        $main = ProjectRelevanceHistory::firstOrNew([
            'name' => $host,
            'user_id' => $userId,
        ]);

        if (isset($main->id)) {
            $main->count_checks += 1;
        } else {
            $main->count_checks = 1;
        }

        $main->last_check = $time;
        $main->save();

        return $main;
    }

    public function though(): HasOne
    {
        return $this->hasOne(ProjectRelevanceThough::class);
    }

}
