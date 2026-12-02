<?php


namespace App\Classes\Monitoring;


use Illuminate\Support\Collection;

class Helper
{
    static public function calculateTopPercentByPositions(Collection $positions, int $desired, ?int $keywordCount = null)
    {
        $itemsCount = $keywordCount ?? $positions->count();
        if ($itemsCount <= 0) {
            return 0;
        }

        $desiredCount = $positions->filter(static function ($position) use ($desired) {
            return is_numeric($position) && $position > 0 && $position <= $desired;
        })->count();

        return round(($desiredCount / $itemsCount) * 100, 2);
    }

    static public function differentTopPercent($a, $b)
    {
        $total = round($a - $b, 2);

        if(!$total)
            return '';

        if($total > 0){
            $total = ' (+'. $total .')';
        }else{
            $total = ' ('. $total .')';
        }

        return $total;
    }
}
