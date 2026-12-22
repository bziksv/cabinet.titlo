<?php

namespace App\Services\SeoChecklist;

use App\SeoChecklist\SeoChecklistTemplate;
use App\Support\SeoChecklistDefaultTemplate;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Дописывает пустые client_help у задач чеклиста и копий шаблона.
 * Уже заполненные тексты не трогает. Задачи Site Audit (sa_auto_*) пропускает.
 */
class SeoChecklistClientHelpBackfill
{
    /**
     * @return array{templates:int,items:int,reports:int}
     */
    public function run(bool $dryRun = false): array
    {
        $templates = 0;
        $items = 0;
        $reports = 0;

        if (Schema::hasColumn('seo_checklist_template_tasks', 'client_help')) {
            $templates = $this->fillTemplateTasks($dryRun);
        }
        if (Schema::hasColumn('seo_checklist_items', 'client_help')) {
            $items = $this->fillItems($dryRun);
        }
        if (Schema::hasTable('seo_reports') && Schema::hasColumn('seo_reports', 'snapshot_json')) {
            $reports = $this->fillReportSnapshots($dryRun);
        }

        return ['templates' => $templates, 'items' => $items, 'reports' => $reports];
    }

    private function fillTemplateTasks(bool $dryRun): int
    {
        $default = $this->defaultHelpByCode();
        if ($default === []) {
            return 0;
        }

        $systemId = (int) (SeoChecklistTemplate::systemDefault()->id ?? 0);
        $updated = 0;

        $query = DB::table('seo_checklist_template_tasks')
            ->where(function ($q) {
                $q->whereNull('client_help')->orWhere('client_help', '');
            });
        if ($systemId > 0) {
            $query->where('template_id', '!=', $systemId);
        }

        $query->orderBy('id')->chunkById(200, function ($rows) use ($default, $dryRun, &$updated) {
            foreach ($rows as $row) {
                $code = (string) $row->code;
                if ($code === '' || strpos($code, 'sa_auto_') === 0) {
                    continue;
                }
                $help = $default[$code] ?? '';
                if ($help === '') {
                    continue;
                }
                $updated++;
                if (!$dryRun) {
                    DB::table('seo_checklist_template_tasks')
                        ->where('id', $row->id)
                        ->where(function ($q) {
                            $q->whereNull('client_help')->orWhere('client_help', '');
                        })
                        ->update(['client_help' => $help, 'updated_at' => Carbon::now()]);
                }
            }
        });

        return $updated;
    }

    private function fillItems(bool $dryRun): int
    {
        $default = $this->defaultHelpByCode();
        $helpByTemplateCode = $this->templateHelpIndex();
        $templateByProject = DB::table('seo_checklist_projects')->pluck('template_id', 'id');

        $updated = 0;
        DB::table('seo_checklist_items')
            ->where(function ($q) {
                $q->whereNull('client_help')->orWhere('client_help', '');
            })
            ->orderBy('id')
            ->chunkById(300, function ($rows) use ($default, $helpByTemplateCode, $templateByProject, $dryRun, &$updated) {
                foreach ($rows as $row) {
                    $code = (string) $row->code;
                    if ($code === '' || strpos($code, 'sa_auto_') === 0) {
                        continue;
                    }
                    $templateId = (int) ($templateByProject[$row->project_id] ?? 0);
                    $help = '';
                    if ($templateId > 0) {
                        $help = $helpByTemplateCode[$templateId][$code] ?? '';
                    }
                    if ($help === '') {
                        $help = $default[$code] ?? '';
                    }
                    if ($help === '') {
                        continue;
                    }
                    $updated++;
                    if (!$dryRun) {
                        DB::table('seo_checklist_items')
                            ->where('id', $row->id)
                            ->where(function ($q) {
                                $q->whereNull('client_help')->orWhere('client_help', '');
                            })
                            ->update(['client_help' => $help, 'updated_at' => Carbon::now()]);
                    }
                }
            });

        return $updated;
    }

    /**
     * В уже собранном снимке отчёта дописывает пустые пояснения из задач чеклиста.
     * Архивные копии не трогает.
     */
    private function fillReportSnapshots(bool $dryRun): int
    {
        $helpById = [];
        foreach (DB::table('seo_checklist_items')->get(['id', 'client_help']) as $row) {
            $text = trim((string) $row->client_help);
            if ($text !== '') {
                $helpById[(int) $row->id] = $text;
            }
        }
        if ($helpById === []) {
            return 0;
        }

        $query = DB::table('seo_reports')->whereNotNull('snapshot_json');
        if (Schema::hasColumn('seo_reports', 'archived_from_report_id')) {
            $query->whereNull('archived_from_report_id');
        }

        $updated = 0;
        $query->orderBy('id')->chunkById(20, function ($rows) use ($helpById, $dryRun, &$updated) {
            foreach ($rows as $row) {
                $snapshot = json_decode((string) $row->snapshot_json, true);
                if (!is_array($snapshot)) {
                    continue;
                }
                $changed = false;
                foreach (['work_done', 'work_plan'] as $section) {
                    if (!isset($snapshot[$section]['from_checklist']) || !is_array($snapshot[$section]['from_checklist'])) {
                        continue;
                    }
                    foreach ($snapshot[$section]['from_checklist'] as $i => $item) {
                        if (!is_array($item)) {
                            continue;
                        }
                        if (trim((string) ($item['client_help'] ?? '')) !== '') {
                            continue;
                        }
                        $id = (int) ($item['id'] ?? 0);
                        if ($id < 1 || !isset($helpById[$id])) {
                            continue;
                        }
                        $snapshot[$section]['from_checklist'][$i]['client_help'] = $helpById[$id];
                        $changed = true;
                    }
                }
                if (!$changed) {
                    continue;
                }
                $updated++;
                if (!$dryRun) {
                    DB::table('seo_reports')
                        ->where('id', $row->id)
                        ->update([
                            'snapshot_json' => json_encode($snapshot, JSON_UNESCAPED_UNICODE),
                            'updated_at' => Carbon::now(),
                        ]);
                }
            }
        });

        return $updated;
    }

    /**
     * @return array<string, string>
     */
    private function defaultHelpByCode(): array
    {
        $map = SeoChecklistDefaultTemplate::clientHelpByCode();
        $system = SeoChecklistTemplate::systemDefault();
        if (!$system || !Schema::hasColumn('seo_checklist_template_tasks', 'client_help')) {
            return $map;
        }

        $rows = DB::table('seo_checklist_template_tasks')
            ->where('template_id', $system->id)
            ->get(['code', 'client_help']);
        foreach ($rows as $row) {
            $text = trim((string) $row->client_help);
            if ($text !== '') {
                $map[(string) $row->code] = $text;
            }
        }

        return $map;
    }

    /**
     * @return array<int, array<string, string>>
     */
    private function templateHelpIndex(): array
    {
        $index = [];
        if (!Schema::hasColumn('seo_checklist_template_tasks', 'client_help')) {
            return $index;
        }

        $rows = DB::table('seo_checklist_template_tasks')->get(['template_id', 'code', 'client_help']);
        foreach ($rows as $row) {
            $text = trim((string) $row->client_help);
            if ($text === '') {
                continue;
            }
            $index[(int) $row->template_id][(string) $row->code] = $text;
        }

        return $index;
    }
}
