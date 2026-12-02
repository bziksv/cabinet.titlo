<?php
namespace App\Support;

class ChecklistTaskSuggestions
{
    /** Suggestions come only from the selected project's assigned template. */
    public static function forTemplate($template): array
    {
        if (!$template) {
            return [];
        }
        $result = [];
        foreach ($template->tasks->sortBy('sort') as $task) {
            $stage = (string) $task->stage_key;
            $title = trim((string) $task->title);
            if ($title !== '' && !in_array($title, $result[$stage] ?? [], true)) {
                $result[$stage][] = $title;
            }
        }
        return $result;
    }
}
