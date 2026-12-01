<?php

namespace App\Jobs\Relevance;

use App\Common;
use App\Relevance;
use App\RelevanceAnalyseResults;
use App\RelevanceProgress;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use DateTime;

class RelevanceAnalyseQueue implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $integrationAnalysisId;

    public $integrationDispatchToken;

    public $request;

    public $exp;

    public $type;

    public $userId;

    public $relevance;

    public function __construct($request, $exp, $userId, $type)
    {
        $this->request = $request;
        $this->exp = $exp;
        $this->type = $type;
        $this->userId = $userId;
    }

    /**
     * Задать временной предел попыток выполнить задания.
     *
     * @return \DateTime
     */
    public function retryUntil(): DateTime
    {
        // 3 минуты срывали задание ещё в очереди: воркер снимал его как просроченное,
        // а integration_analyses оставался queued навсегда.
        return now()->addHours(6);
    }

    /**
     * @param \Throwable|null $exception
     */
    public function failed($exception = null): void
    {
        $hash = (string) ($this->request['hash'] ?? '');
        if ($hash === '') {
            return;
        }

        $message = 'queue_not_started';
        if (is_object($exception) && method_exists($exception, 'getMessage')) {
            $raw = trim((string) $exception->getMessage());
            if ($raw !== '') {
                $message = mb_substr($raw, 0, 500);
            }
        }

        $query = \App\IntegrationAnalysis::where('progress_hash', $hash);
        if ($this->integrationAnalysisId) {
            $query->where('id', $this->integrationAnalysisId)
                ->where('queue_dispatch_token', $this->integrationDispatchToken)
                ->where('queue_stage', 'prepare');
        } else {
            $query->whereNull('queue_dispatch_token');
        }
        $query
            ->whereIn('status', [
                \App\IntegrationAnalysis::STATUS_QUEUED,
                \App\IntegrationAnalysis::STATUS_RUNNING,
            ])
            ->update([
                'status' => \App\IntegrationAnalysis::STATUS_FAILED,
                'error' => $message,
            ]);
    }

    public function handle()
    {
        $dispatcher = new \App\Services\Integration\IntegrationAnalysisDispatcher;
        if ($this->integrationAnalysisId) {
            if (!$dispatcher->markRunning((int) $this->integrationAnalysisId, (string) $this->integrationDispatchToken)) {
                return;
            }
        } else {
            // Old serialized jobs can safely announce start by exact progress hash.
            \App\IntegrationAnalysis::where('progress_hash', (string) ($this->request['hash'] ?? ''))
                ->where('status', \App\IntegrationAnalysis::STATUS_QUEUED)
                ->whereNull('queue_dispatch_token')
                ->update(['status' => \App\IntegrationAnalysis::STATUS_RUNNING]);
        }

        $this->relevance = new Relevance($this->request, $this->userId);

        if ($this->type === 'full') {

            $this->relevance->getMainPageHtml();

            if ($this->request['type'] == 'phrase')
            {
                $this->relevance->analysisByPhrase($this->request, $this->exp);
            }
            elseif ($this->request['type'] == 'list')
            {
                $this->relevance->analysisByList($this->request);
            }

        } else if ($this->type === 'competitors') {

            RelevanceProgress::editProgress(15, $this->request);

            $params = RelevanceAnalyseResults::where('user_id', '=', $this->userId)
                ->where('page_hash', '=', $this->request['pageHash'])
                ->first();
            $this->relevance->setMainPage($params->html_main_page);
            $this->relevance->setDomains($params->sites);
            $this->relevance->parseSites();

        } else if ($this->type === 'main') {

            RelevanceProgress::editProgress(15, $this->request);

            $params = RelevanceAnalyseResults::where('user_id', '=', $this->userId)
                ->where('page_hash', '=', $this->request['pageHash'])
                ->first();
            $this->relevance->getMainPageHtml();
            $this->relevance->setSites($params->sites);
        }

        if ($this->integrationAnalysisId) {
            $dispatcher->dispatchFinish((int) $this->integrationAnalysisId, (string) $this->integrationDispatchToken,
                new RunRelevanceAnalyseQueue($this->relevance), $this->finishQueue());
        } else {
            RunRelevanceAnalyseQueue::dispatch($this->relevance)->onQueue($this->finishQueue());
        }
    }

    /**
     * Финальный шаг наследует очередь, из которой пришёл первый шаг (приоритет пользователя
     * из UsersJobs::getPriority). Раньше был жёстко relevance_high_priority, из-за чего
     * тяжёлые пользователи обгоняли остальных на последнем шаге.
     */
    protected function finishQueue(): string
    {
        $allowed = [
            'relevance_high_priority',
            'relevance_medium_priority',
            'relevance_normal_priority',
        ];

        $queue = $this->job ? (string) $this->job->getQueue() : '';

        return in_array($queue, $allowed, true) ? $queue : 'relevance_high_priority';
    }
}
