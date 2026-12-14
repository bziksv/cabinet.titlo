<?php

namespace App;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int project_id
 * @property string|null title
 * @property string description
 */
class ProjectDescription extends Model
{
    public $table = 'project_description';

    public $guarded = [];

    public static function storeDescriptionProject($description, $projectId, $title = null)
    {
        $projectDescription = new ProjectDescription();
        $projectDescription->title = self::normalizeTitle($title);
        $projectDescription->description = $description;
        $projectDescription->project_id = $projectId;
        $projectDescription->save();
    }

    public static function normalizeTitle($title): ?string
    {
        $title = trim(preg_replace('/\s+/u', ' ', (string) $title));

        return $title === '' ? null : mb_substr($title, 0, 255);
    }
}
