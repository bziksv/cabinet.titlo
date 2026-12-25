<?php

namespace App\SeoReports;

/**
 * Журнал работ для договора «часы»: задача попадает в месяц по последней смене статуса
 * в периоде на рабочий статус; «дата работ» — дата этой смены.
 */
final class SeoReportWorkLog
{
    public const WORK_STATUSES = ['doing', 'rework', 'clarify', 'review', 'done'];

    private const STATUS_LABELS = [
        'doing' => 'В работе',
        'rework' => 'На доработке',
        'clarify' => 'Согласование с клиентом',
        'review' => 'Согласование между специалистами',
        'done' => 'Выполнено',
    ];

    public static function statusLabel(string $status): string
    {
        return self::STATUS_LABELS[$status] ?? $status;
    }

    /**
     * @param list<array{item_id:int,to:string,at:string,user_id:int}> $statusLogs смены статусов за период
     * @param array<int,array{title:string,assignee_user_id:?int,include_in_report:bool}> $items
     * @param array<int,list<array{user_id:int,body:string,at:string}>> $notesByItem заметки до конца периода
     * @param list<int> $staffUserIds команда проекта; заметки остальных — комментарий клиента
     * @param array<int,string> $userNames
     * @return list<array{n:int,item_id:int,title:string,date:string,status:string,status_label:string,assignee:?string,specialist_comment:?string,needs_client_approval:bool,client_comment:?string}>
     */
    public static function build(
        array $statusLogs,
        array $items,
        array $notesByItem,
        array $staffUserIds,
        array $userNames,
        string $periodFrom
    ): array {
        $lastByItem = [];
        foreach ($statusLogs as $log) {
            $itemId = (int) ($log['item_id'] ?? 0);
            if ($itemId < 1 || !isset($items[$itemId])) {
                continue;
            }
            $prev = $lastByItem[$itemId] ?? null;
            if ($prev === null || strcmp((string) $log['at'], (string) $prev['at']) >= 0) {
                $lastByItem[$itemId] = $log;
            }
        }

        $staff = array_flip(array_map('intval', $staffUserIds));
        $periodStart = substr($periodFrom, 0, 10);
        $rows = [];
        foreach ($lastByItem as $itemId => $log) {
            $item = $items[$itemId];
            $status = (string) ($log['to'] ?? '');
            if (empty($item['include_in_report']) || !in_array($status, self::WORK_STATUSES, true)) {
                continue;
            }

            $notes = $notesByItem[$itemId] ?? [];
            usort($notes, static function ($a, $b) {
                return strcmp((string) $a['at'], (string) $b['at']);
            });
            $staffInPeriod = [];
            $staffBefore = null;
            $client = [];
            foreach ($notes as $note) {
                $body = self::plainText((string) ($note['body'] ?? ''));
                if ($body === '') {
                    continue;
                }
                $inPeriod = substr((string) $note['at'], 0, 10) >= $periodStart;
                if (isset($staff[(int) ($note['user_id'] ?? 0)])) {
                    if ($inPeriod) {
                        $staffInPeriod[] = $body;
                    } else {
                        $staffBefore = $body;
                    }
                } elseif ($inPeriod) {
                    $client[] = $body;
                }
            }
            $specialist = $staffInPeriod !== [] ? implode("\n", $staffInPeriod) : $staffBefore;

            $assigneeId = (int) ($item['assignee_user_id'] ?? 0) ?: (int) ($log['user_id'] ?? 0);

            $rows[] = [
                'n' => 0,
                'item_id' => $itemId,
                'title' => (string) $item['title'],
                'date' => substr((string) $log['at'], 0, 10),
                'at' => (string) $log['at'],
                'status' => $status,
                'status_label' => self::statusLabel($status),
                'assignee' => $userNames[$assigneeId] ?? null,
                'specialist_comment' => $specialist,
                'needs_client_approval' => $status === 'clarify',
                'client_comment' => $client !== [] ? implode("\n", $client) : null,
            ];
        }

        usort($rows, static function ($a, $b) {
            return strcmp($a['at'], $b['at']) ?: ($a['item_id'] <=> $b['item_id']);
        });
        foreach ($rows as $i => $row) {
            unset($rows[$i]['at']);
            $rows[$i]['n'] = $i + 1;
        }

        return array_values($rows);
    }

    private static function plainText(string $html): string
    {
        $text = html_entity_decode(strip_tags(str_replace(['<br>', '<br/>', '<br />', '</p>'], "\n", $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace("/[ \t\x{00A0}]+/u", ' ', $text);
        $text = preg_replace("/\n\s*\n+/", "\n", (string) $text);

        return trim((string) $text);
    }
}
