<?php

namespace App\SeoReports;

/**
 * Оплата за дни в ТОП-10: ставка запроса за сутки, сумма месяца не выше лимита.
 */
final class SeoReportTop10Billing
{
    /** Каскад ставки ТОП-10: своя цена, иначе более широкий топ. */
    private const TOP10_FIELDS = ['top10', 'top20', 'top50', 'top100'];

    /**
     * @param object|array<string,mixed>|null $priceRow
     */
    public static function rateForTop10($priceRow): float
    {
        if ($priceRow === null) {
            return 0.0;
        }
        foreach (self::TOP10_FIELDS as $field) {
            $value = is_array($priceRow)
                ? (float) ($priceRow[$field] ?? 0)
                : (float) ($priceRow->{$field} ?? 0);
            if ($value > 0) {
                return $value;
            }
        }

        return 0.0;
    }

    /**
     * @param list<array{rate:float,pos:list<int|null>}> $rows
     * @param list<string> $days Y-m-d, по возрастанию
     * @return array{rows:list<array{days10:int,paid:float}>,paid:float,days10:int,capped:bool}
     */
    public static function accrue(array $rows, array $days, float $budget): array
    {
        $paidByRow = array_fill(0, count($rows), 0.0);
        $daysByRow = array_fill(0, count($rows), 0);
        $spentByMonth = [];
        $capped = false;
        $days10 = 0;

        foreach ($days as $dayIndex => $day) {
            $month = substr((string) $day, 0, 7);
            if (!isset($spentByMonth[$month])) {
                $spentByMonth[$month] = 0.0;
            }
            foreach ($rows as $rowIndex => $row) {
                $pos = $row['pos'][$dayIndex] ?? null;
                $rate = (float) ($row['rate'] ?? 0);
                if ($pos === null || $pos < 1 || $pos > 10 || $rate <= 0) {
                    continue;
                }
                $daysByRow[$rowIndex]++;
                $days10++;
                $room = $budget > 0 ? max(0.0, $budget - $spentByMonth[$month]) : $rate;
                $pay = $budget > 0 ? min($rate, $room) : $rate;
                if ($budget > 0 && $pay + 0.00001 < $rate) {
                    $capped = true;
                }
                if ($pay <= 0) {
                    continue;
                }
                $paidByRow[$rowIndex] += $pay;
                $spentByMonth[$month] += $pay;
            }
        }

        $outRows = [];
        $paid = 0.0;
        foreach ($rows as $rowIndex => $_row) {
            $rowPaid = round($paidByRow[$rowIndex], 2);
            $paid += $rowPaid;
            $outRows[] = [
                'days10' => $daysByRow[$rowIndex],
                'paid' => $rowPaid,
            ];
        }

        return [
            'rows' => $outRows,
            'paid' => round($paid, 2),
            'days10' => $days10,
            'capped' => $capped,
        ];
    }
}
