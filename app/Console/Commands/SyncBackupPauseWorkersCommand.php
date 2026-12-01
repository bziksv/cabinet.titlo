<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * Читает флаг cabinet_db_backup_pause (cron на DB по /tmp/fastbackup_*.lock)
 * и через sudo-скрипт останавливает/поднимает relevance + cluster.
 */
class SyncBackupPauseWorkersCommand extends Command
{
    protected $signature = 'queue:sync-backup-pause
                            {--dry-run : Только показать решение, без stop/start}
                            {--force-resume : Поднять группы даже без нашего state-файла}';

    protected $description = 'Пауза relevance/cluster воркеров на время FastPanel mysqldump (флаг в БД)';

    private const HELPER = '/usr/local/sbin/cabinet-backup-pause-workers.sh';

    public function handle(): int
    {
        $flag = $this->readFlag();
        $active = (bool) ($flag['active'] ?? false);
        $detail = (string) ($flag['detail'] ?? '');
        $statePath = storage_path('app/backup-pause.state');
        $wePaused = is_file($statePath);
        $dry = (bool) $this->option('dry-run');

        $this->line(sprintf(
            'backup_flag active=%s detail=%s we_paused=%s',
            $active ? '1' : '0',
            $detail !== '' ? $detail : '-',
            $wePaused ? '1' : '0'
        ));

        if ($active) {
            if ($dry) {
                $this->warn('dry-run: would PAUSE workers');

                return 0;
            }

            $ok = $this->runHelper('pause');
            if ($ok) {
                File::put($statePath, json_encode([
                    'paused_at' => now()->toIso8601String(),
                    'detail' => $detail,
                ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
                $this->logLine('PAUSED ' . $detail);
                $this->info('paused workers for backup');
            }

            return $ok ? 0 : 1;
        }

        if (! $wePaused && ! $this->option('force-resume')) {
            $this->info('no backup, nothing to resume');

            return 0;
        }

        if ($dry) {
            $this->warn('dry-run: would RESUME workers');

            return 0;
        }

        $ok = $this->runHelper('resume');
        if ($ok) {
            @unlink($statePath);
            $this->logLine('RESUMED');
            $this->info('resumed workers after backup');
        }

        return $ok ? 0 : 1;
    }

    /**
     * @return array{active:bool, detail:?string, updated_at:?string}
     */
    private function readFlag(): array
    {
        try {
            $row = DB::table('cabinet_db_backup_pause')->where('id', 1)->first();
        } catch (\Throwable $e) {
            $this->error('flag table missing/unavailable: ' . $e->getMessage());
            Log::warning('queue:sync-backup-pause flag read failed', ['e' => $e->getMessage()]);

            return ['active' => false, 'detail' => null, 'updated_at' => null];
        }

        if (! $row) {
            return ['active' => false, 'detail' => null, 'updated_at' => null];
        }

        return [
            'active' => (int) $row->active === 1,
            'detail' => $row->detail,
            'updated_at' => isset($row->updated_at) ? (string) $row->updated_at : null,
        ];
    }

    private function runHelper(string $action): bool
    {
        if (! is_file(self::HELPER)) {
            $this->error('helper missing: ' . self::HELPER);

            return false;
        }

        $cmd = ['sudo', '-n', self::HELPER, $action];
        $this->line('$ ' . implode(' ', $cmd));
        $process = new Process($cmd, base_path(), null, null, 90);
        try {
            $process->run();
        } catch (ProcessTimedOutException $e) {
            $process->stop(0);
            $this->error('helper timed out');

            return false;
        }

        $out = trim($process->getOutput() . "\n" . $process->getErrorOutput());
        if ($out !== '') {
            $this->line($out);
        }

        if (! $process->isSuccessful()) {
            $this->error('helper exit ' . $process->getExitCode());

            return false;
        }

        return true;
    }

    private function logLine(string $message): void
    {
        $line = '[' . now()->toDateTimeString() . '] ' . $message . PHP_EOL;
        File::append(storage_path('logs/backup-pause.log'), $line);
    }
}
