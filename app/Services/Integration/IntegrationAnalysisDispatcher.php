<?php

namespace App\Services\Integration;

use App\Http\Controllers\RelevanceController;
use App\IntegrationAnalysis;
use App\Jobs\Relevance\RelevanceAnalyseQueue;
use App\Jobs\Relevance\RunRelevanceAnalyseQueue;
use Illuminate\Queue\DatabaseQueue;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use LogicException;

/** Tracking and enqueue must commit on the exact same database connection. */
class IntegrationAnalysisDispatcher
{
    public function database()
    {
        $queue = Queue::connection('database');
        if (!$queue instanceof DatabaseQueue) {
            throw new LogicException('Integration analyses require the database queue driver');
        }
        $database = (new IntegrationAnalysis)->getConnection();
        if ($queue->getDatabase() !== $database) {
            throw new LogicException('Integration analyses and queue must share the same database connection');
        }
        return $database;
    }

    public function dispatch(IntegrationAnalysis $analysis): void
    {
        $this->database()->transaction(function () use ($analysis) {
            $row = IntegrationAnalysis::whereKey($analysis->id)->lockForUpdate()->firstOrFail();
            if ($row->status === IntegrationAnalysis::STATUS_QUEUED && !$row->queue_job_id && !$row->queue_dispatch_token) {
                $this->enqueue($row);
            }
        });
    }

    private function enqueue(IntegrationAnalysis $row): void
    {
        $token = (string) Str::uuid();
        $payload = $row->request_payload;
        $payload['_launch_source'] = 'api';
        $payload['_launch_mode'] = $payload['_launch_mode'] ?? 'single';
        $job = new RelevanceAnalyseQueue($payload, false, (int) $row->user_id, 'full');
        $job->integrationAnalysisId = (int) $row->id;
        $job->integrationDispatchToken = $token;
        $priority = \App\Support\IntegrationRelevancePriority::normalize($payload['_integration_queue'] ?? optional($row->apiKey)->relevance_queue);
        $payload['_integration_queue'] = $priority;
        $row->request_payload = $payload;
        $job->request = $payload;
        $job->onConnection('database')->onQueue($priority);
        // Laravel 6 PendingDispatch does not expose the inserted ID; push does.
        $row->queue_job_id = Queue::connection('database')->push($job, '', $priority);
        $row->queue_dispatch_token = $token;
        $row->queue_stage = 'prepare';
        $row->queue_enqueued_at = now();
        $row->save();
    }

    public function recover(int $id, $cutoff): string
    {
        return $this->database()->transaction(function () use ($id, $cutoff) {
            $row = IntegrationAnalysis::whereKey($id)->lockForUpdate()->firstOrFail();
            $row->queue_checked_at = now();
            $row->save();
            if ($row->status !== IntegrationAnalysis::STATUS_QUEUED) {
                return 'skipped';
            }
            // Missing ID means unknown ownership, not proof that the job is absent.
            if (!$row->queue_job_id || !$row->queue_dispatch_token) {
                return 'legacy';
            }
            if ($row->queue_stage !== 'prepare' || ($row->queue_enqueued_at && $row->queue_enqueued_at >= $cutoff)) {
                return 'skipped';
            }
            $table = config('queue.connections.database.table', 'jobs');
            if ($this->database()->table($table)->where('id', $row->queue_job_id)->exists()) {
                return 'skipped';
            }
            $payload = $row->request_payload;
            if (!is_array($payload) || empty($payload['hash']) || (int) ($payload['queue_retries'] ?? 0) >= 2) {
                $row->status = IntegrationAnalysis::STATUS_FAILED;
                $row->error = 'queue_not_started';
                $row->save();
                return 'failed';
            }
            $payload['queue_retries'] = (int) ($payload['queue_retries'] ?? 0) + 1;
            $row->request_payload = $payload;
            $this->enqueue($row);
            return 'requeued';
        });
    }

    public function markRunning(int $id, string $token): bool
    {
        return $this->database()->transaction(function () use ($id, $token) {
            $row = IntegrationAnalysis::whereKey($id)->lockForUpdate()->first();
            if (!$row || $row->queue_dispatch_token !== $token || $row->queue_stage !== 'prepare'
                || !in_array($row->status, [IntegrationAnalysis::STATUS_QUEUED, IntegrationAnalysis::STATUS_RUNNING], true)) {
                return false;
            }
            $row->status = IntegrationAnalysis::STATUS_RUNNING;
            $row->save();
            return true;
        });
    }

    public function dispatchFinish(int $id, string $token, RunRelevanceAnalyseQueue $job, string $queue): void
    {
        $this->database()->transaction(function () use ($id, $token, $job, $queue) {
            $row = IntegrationAnalysis::whereKey($id)->lockForUpdate()->first();
            if (!$row || $row->queue_dispatch_token !== $token || $row->queue_stage !== 'prepare'
                || $row->status !== IntegrationAnalysis::STATUS_RUNNING) {
                return;
            }
            $job->onConnection('database')->onQueue($queue);
            $row->queue_job_id = Queue::connection('database')->push($job, '', $queue);
            $row->queue_stage = 'finish';
            $row->queue_enqueued_at = now();
            $row->save();
        });
    }
}
