<?php

namespace App\SeoReports;

/**
 * Тип договора проекта отчёта и условия оплаты (settings_json.contract).
 * Проекты без типа — «позиции»: так работали все отчёты до появления типов.
 */
final class SeoReportContract
{
    public const TYPE_POSITIONS = 'positions';
    public const TYPE_TRAFFIC = 'traffic';
    public const TYPE_HOURS = 'hours';

    public const TYPES = [self::TYPE_POSITIONS, self::TYPE_TRAFFIC, self::TYPE_HOURS];

    /**
     * @param array<string,mixed> $settings
     * @return array{type:string,traffic:array{baseline:int,rate:float,min:float,max:float}}
     */
    public static function fromSettings(array $settings): array
    {
        $raw = is_array($settings['contract'] ?? null) ? $settings['contract'] : [];
        $traffic = is_array($raw['traffic'] ?? null) ? $raw['traffic'] : [];

        return [
            'type' => self::normalizeType($raw['type'] ?? null),
            'traffic' => [
                'baseline' => max(0, (int) ($traffic['baseline'] ?? 0)),
                'rate' => max(0.0, (float) ($traffic['rate'] ?? 0)),
                'min' => max(0.0, (float) ($traffic['min'] ?? 0)),
                'max' => max(0.0, (float) ($traffic['max'] ?? 0)),
            ],
        ];
    }

    /**
     * @param array<string,mixed> $input
     * @return array{type:string,traffic:array{baseline:int,rate:float,min:float,max:float}}
     */
    public static function fromInput(array $input): array
    {
        return [
            'type' => self::normalizeType($input['contract_type'] ?? null),
            'traffic' => [
                'baseline' => (int) round(self::parseNumber($input['contract_traffic_baseline'] ?? null)),
                'rate' => self::parseNumber($input['contract_traffic_rate'] ?? null),
                'min' => self::parseNumber($input['contract_traffic_min'] ?? null),
                'max' => self::parseNumber($input['contract_traffic_max'] ?? null),
            ],
        ];
    }

    public static function normalizeType($type): string
    {
        $type = is_string($type) ? trim($type) : '';

        return in_array($type, self::TYPES, true) ? $type : self::TYPE_POSITIONS;
    }

    /**
     * «10 900», «10 900» (nbsp), «10,5» → число. (int) "10 900" дал бы 10.
     *
     * @param mixed $raw
     */
    public static function parseNumber($raw): float
    {
        if (is_int($raw) || is_float($raw)) {
            return max(0.0, (float) $raw);
        }
        $s = preg_replace('/[\s\x{00A0}\x{202F}]+/u', '', (string) $raw);
        $s = str_replace(',', '.', (string) $s);
        if ($s === '' || !is_numeric($s)) {
            return 0.0;
        }

        return max(0.0, (float) $s);
    }

    /**
     * @param array{baseline:int,rate:float,min:float,max:float} $terms
     */
    public static function trafficTermsReady(array $terms): bool
    {
        return (float) ($terms['rate'] ?? 0) > 0;
    }

    /**
     * Учитываемые = посетители из поиска − неучитываемый трафик (не ниже 0);
     * к оплате = учитываемые × ставка, но не ниже минимума и не выше потолка (0 — без ограничения).
     *
     * @param array{baseline:int,rate:float,min:float,max:float} $terms
     * @return array{search_users:int,baseline:int,counted:int,rate:float,amount:float,min:float,max:float,pay:float,reason:string}
     */
    public static function trafficBilling(int $searchUsers, array $terms): array
    {
        $searchUsers = max(0, $searchUsers);
        $baseline = max(0, (int) ($terms['baseline'] ?? 0));
        $rate = max(0.0, (float) ($terms['rate'] ?? 0));
        $min = max(0.0, (float) ($terms['min'] ?? 0));
        $max = max(0.0, (float) ($terms['max'] ?? 0));

        $counted = max(0, $searchUsers - $baseline);
        $amount = round($counted * $rate, 2);
        $pay = $amount;
        $reason = 'rate';
        if ($max > 0 && $pay > $max) {
            $pay = $max;
            $reason = 'max';
        }
        if ($min > 0 && $pay < $min) {
            $pay = $min;
            $reason = 'min';
        }

        return [
            'search_users' => $searchUsers,
            'baseline' => $baseline,
            'counted' => $counted,
            'rate' => $rate,
            'amount' => $amount,
            'min' => $min,
            'max' => $max,
            'pay' => round($pay, 2),
            'reason' => $reason,
        ];
    }

    public static function typeLabel(string $type): string
    {
        $map = [
            self::TYPE_POSITIONS => 'Позиции',
            self::TYPE_TRAFFIC => 'Трафик',
            self::TYPE_HOURS => 'Часы',
        ];

        return $map[self::normalizeType($type)];
    }

    public static function typeHint(string $type): string
    {
        $map = [
            self::TYPE_POSITIONS => 'Оплата за дни запросов в ТОП-10 по ставкам из мониторинга, с лимитом месяца.',
            self::TYPE_TRAFFIC => 'Оплата за посетителей из поиска по Метрике сверх неучитываемого трафика.',
            self::TYPE_HOURS => 'Журнал работ за месяц из чеклиста проекта, без часов и сумм.',
        ];

        return $map[self::normalizeType($type)];
    }

    /** Заголовок главного блока отчёта (ключ секции billing). */
    public static function sectionTitle(string $type): string
    {
        $map = [
            self::TYPE_POSITIONS => 'Оплата за ТОП-10',
            self::TYPE_TRAFFIC => 'Оплата за трафик из поиска',
            self::TYPE_HOURS => 'Журнал работ',
        ];

        return $map[self::normalizeType($type)];
    }

    /**
     * Тип из снимка отчёта: старые снимки без contract — «позиции».
     *
     * @param array<string,mixed>|null $snapshot
     */
    public static function typeFromSnapshot(?array $snapshot): string
    {
        return self::normalizeType($snapshot['contract']['type'] ?? null);
    }

    /**
     * Есть ли что показать в главном блоке для типа из снимка.
     *
     * @param array<string,mixed>|null $snapshot
     */
    public static function snapshotHasBilling(?array $snapshot): bool
    {
        $type = self::typeFromSnapshot($snapshot);
        if ($type === self::TYPE_TRAFFIC) {
            return is_array($snapshot['contract']['traffic'] ?? null);
        }
        if ($type === self::TYPE_HOURS) {
            return is_array($snapshot['contract']['work_log'] ?? null)
                && $snapshot['contract']['work_log'] !== [];
        }

        return is_array($snapshot['positions']['billing'] ?? null);
    }
}
