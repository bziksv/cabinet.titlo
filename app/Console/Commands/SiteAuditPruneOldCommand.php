<?php

namespace App\Console\Commands;

use App\Services\SiteAudit\SiteAuditPruner;
use Illuminate\Console\Command;

class SiteAuditPruneOldCommand extends Command
{
    protected $signature = 'site-audit:prune-old
                            {--days= : Старше N дней (по умолчанию config site_audit.history_retention_days = 180)}
                            {--dry-run : Только показать количество, не удалять}';

    protected $description = 'Удаляет завершённые проверки аудита сайта старше N дней вне зависимости от лимита тарифа';

    public function handle(): int
    {
        $daysOpt = $this->option('days');
        $days = ($daysOpt !== null && $daysOpt !== '')
            ? max(0, (int) $daysOpt)
            : (int) config('site_audit.history_retention_days', 180);

        if ($days < 1) {
            $this->info('Retention отключён (days < 1).');

            return 0;
        }

        $dry = (bool) $this->option('dry-run');
        $pruner = new SiteAuditPruner();
        $count = $pruner->pruneOlderThanDays($days, $dry);

        $this->info($dry
            ? "Dry-run: найдено проверок старше {$days} дн.: {$count}"
            : "Удалено проверок старше {$days} дн.: {$count}");

        return 0;
    }
}
