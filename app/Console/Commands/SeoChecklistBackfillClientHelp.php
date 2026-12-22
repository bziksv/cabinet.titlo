<?php

namespace App\Console\Commands;

use App\Services\SeoChecklist\SeoChecklistClientHelpBackfill;
use Illuminate\Console\Command;

class SeoChecklistBackfillClientHelp extends Command
{
    protected $signature = 'seo-checklist:backfill-client-help {--dry-run : Только посчитать, без записи}';

    protected $description = 'Заполнить пустые пояснения для клиента из шаблона чеклиста';

    public function handle(SeoChecklistClientHelpBackfill $backfill): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $result = $backfill->run($dryRun);
        $this->info(($dryRun ? 'Будет заполнено' : 'Заполнено')
            . ': шаблоны ' . $result['templates']
            . ', задачи чеклистов ' . $result['items']
            . ', отчёты ' . $result['reports']);

        return 0;
    }
}
