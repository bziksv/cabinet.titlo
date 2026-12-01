<?php

namespace App\Console\Commands;

use App\IntegrationAnalysis;
use App\Services\Integration\IntegrationAnalysisDispatcher;
use Illuminate\Console\Command;

class RequeueStuckIntegrationAnalyses extends Command
{
    protected $signature = 'integration:requeue-stuck-analyses
                            {--minutes=15 : Сколько минут queued без старта}
                            {--limit=20 : Сколько записей проверить (максимум 20)}';

    protected $description = 'Восстанавливает queued-анализы API по сохранённому ID задания';

    public function handle(): int
    {
        $dispatcher = new IntegrationAnalysisDispatcher;
        $db = $dispatcher->database();
        $lockName = 'integration:requeue-stuck-analyses';
        $file = null;
        if ($db->getDriverName() === 'mysql') {
            // Session-scoped, no TTL expiry while a slow command is still alive.
            $locked = (int) $db->selectOne('SELECT GET_LOCK(?, 0) AS acquired', [$lockName], false)->acquired === 1;
        } else {
            // SQLite/local fallback; production MySQL lock covers manual and scheduled runs across hosts.
            $file = fopen(sys_get_temp_dir().'/titlo-integration-recovery.lock', 'c');
            $locked = $file && flock($file, LOCK_EX | LOCK_NB);
        }
        if (!$locked) {
            if ($file) { fclose($file); }
            $this->info('skipped: recovery already running');
            return 0;
        }

        try {
            $cutoff = now()->subMinutes(max(5, (int) $this->option('minutes')));
            $limit = min(20, max(1, (int) $this->option('limit')));
            $counts = ['requeued' => 0, 'failed' => 0, 'skipped' => 0, 'legacy' => 0];
            // Fetch IDs only. Every examined row consumes the budget, even present/legacy jobs.
            // Rotate checked_at on every examination so early IDs cannot starve the rest.
            $ids = IntegrationAnalysis::where('status', IntegrationAnalysis::STATUS_QUEUED)
                ->where('created_at', '<', $cutoff)
                ->orderBy('queue_checked_at')->orderBy('id')
                ->limit($limit)->pluck('id');
            foreach ($ids as $id) {
                $counts[$dispatcher->recover((int) $id, $cutoff)]++;
            }
            $legacy = IntegrationAnalysis::where('status', IntegrationAnalysis::STATUS_QUEUED)
                ->whereNull('queue_job_id')->count();
            $this->info('examined='.$ids->count().' requeued='.$counts['requeued'].' failed='.$counts['failed']
                .' skipped='.$counts['skipped'].' legacy='.$legacy);
            if ($legacy > 0) {
                $this->warn('Legacy queued rows have no tracked job ID: deferred, not requeued. No payload reconciliation is performed.');
            }
        } finally {
            if ($db->getDriverName() === 'mysql') {
                $db->selectOne('SELECT RELEASE_LOCK(?) AS released', [$lockName], false);
            } elseif ($file) {
                flock($file, LOCK_UN);
                fclose($file);
            }
        }
        return 0;
    }
}
