<?php
namespace App\Support;

class RelevanceJobOrigin
{
    public static function cabinet(array $payload, string $mode, ?string $launchId = null): array
    {
        $payload['_launch_source'] = 'cabinet';
        $payload['_launch_mode'] = $mode;
        $payload['_launch_id'] = $launchId ?: (string) \Illuminate\Support\Str::uuid();
        return $payload;
    }

    public static function describe($job, $analysis = null, $batchItem = null): array
    {
        $source = (string) ($job->_launch_source ?? '');
        $mode = (string) ($job->_launch_mode ?? '');
        $launchId = (string) ($job->_launch_id ?? '');
        if ($analysis) {
            $source = 'api';
            $payload = (array) $analysis->request_payload;
            $mode = (string) ($payload['_launch_mode'] ?? $mode);
            if ($mode === '') $mode = 'single';
            $launchId = (string) ($payload['_launch_id'] ?? $launchId);
            if ($launchId === '' && $mode !== 'batch') $launchId = (string) ($analysis->public_id ?? '');
        }
        if ($batchItem) {
            $source = 'api'; $mode = 'batch';
            $launchId = (string) $batchItem->batch_id;
        }
        if (($job->job ?? '') === 'RelevanceThoughAnalysisQueue') $mode = 'through';
        return [
            'source_label' => ['api' => 'API', 'cabinet' => 'Кабинет'][$source] ?? 'Не определено',
            'launch_label' => ['single' => 'Одиночный', 'batch' => 'Массовый', 'through' => 'Сквозной анализ'][$mode] ?? 'Не определено',
            'launch_id' => $launchId,
        ];
    }
}
