<?php
namespace App\Support;

use App\Http\Controllers\RelevanceController;

class IntegrationRelevancePriority
{
    public static function allowed(): array
    {
        return [
            RelevanceController::HIGH_QUEUE => 'Высокий',
            RelevanceController::MEDIUM_QUEUE => 'Средний',
            RelevanceController::NORMAL_QUEUE => 'Обычный',
        ];
    }

    public static function normalize(?string $priority): string
    {
        return array_key_exists((string) $priority, self::allowed())
            ? (string) $priority
            : RelevanceController::NORMAL_QUEUE;
    }

    public static function label(?string $priority): string
    {
        $priority = self::normalize($priority);
        return self::allowed()[$priority];
    }
}
