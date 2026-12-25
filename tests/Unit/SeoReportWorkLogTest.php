<?php

namespace Tests\Unit;

use App\SeoReports\SeoReportWorkLog;
use PHPUnit\Framework\TestCase;

class SeoReportWorkLogTest extends TestCase
{
    private function items(): array
    {
        return [
            10 => ['title' => 'Аудит сайта', 'assignee_user_id' => 7, 'include_in_report' => true],
            11 => ['title' => 'Тексты категорий', 'assignee_user_id' => null, 'include_in_report' => true],
            12 => ['title' => 'Скрытая задача', 'assignee_user_id' => 7, 'include_in_report' => false],
            13 => ['title' => 'Вернули в план', 'assignee_user_id' => 7, 'include_in_report' => true],
        ];
    }

    public function test_task_lands_on_last_status_change_in_period(): void
    {
        $rows = SeoReportWorkLog::build(
            [
                ['item_id' => 10, 'to' => 'doing', 'at' => '2026-11-03 10:00:00', 'user_id' => 7],
                ['item_id' => 10, 'to' => 'done', 'at' => '2026-11-20 12:00:00', 'user_id' => 7],
                ['item_id' => 11, 'to' => 'clarify', 'at' => '2026-11-05 09:00:00', 'user_id' => 8],
                ['item_id' => 12, 'to' => 'done', 'at' => '2026-11-06 09:00:00', 'user_id' => 7],
                ['item_id' => 13, 'to' => 'todo', 'at' => '2026-11-07 09:00:00', 'user_id' => 7],
            ],
            $this->items(),
            [],
            [7, 8],
            [7 => 'Иван Петров', 8 => 'Мария'],
            '2026-11-01'
        );

        $this->assertCount(2, $rows);
        $this->assertSame('Тексты категорий', $rows[0]['title']);
        $this->assertSame(1, $rows[0]['n']);
        $this->assertSame('2026-11-05', $rows[0]['date']);
        $this->assertTrue($rows[0]['needs_client_approval']);
        $this->assertSame('Мария', $rows[0]['assignee']);

        $this->assertSame('Аудит сайта', $rows[1]['title']);
        $this->assertSame('2026-11-20', $rows[1]['date']);
        $this->assertSame('done', $rows[1]['status']);
        $this->assertFalse($rows[1]['needs_client_approval']);
        $this->assertSame('Иван Петров', $rows[1]['assignee']);
    }

    public function test_notes_split_into_specialist_and_client_comments(): void
    {
        $rows = SeoReportWorkLog::build(
            [['item_id' => 10, 'to' => 'done', 'at' => '2026-11-20 12:00:00', 'user_id' => 7]],
            $this->items(),
            [
                10 => [
                    ['user_id' => 7, 'body' => 'Старая заметка', 'at' => '2026-10-02 10:00:00'],
                    ['user_id' => 7, 'body' => '<p>Исправили 83 URL</p>', 'at' => '2026-11-19 10:00:00'],
                    ['user_id' => 99, 'body' => 'Согласовано', 'at' => '2026-11-21 10:00:00'],
                ],
            ],
            [7],
            [7 => 'Иван Петров'],
            '2026-11-01'
        );

        $this->assertSame('Исправили 83 URL', $rows[0]['specialist_comment']);
        $this->assertSame('Согласовано', $rows[0]['client_comment']);
    }

    public function test_falls_back_to_last_staff_note_before_period(): void
    {
        $rows = SeoReportWorkLog::build(
            [['item_id' => 10, 'to' => 'doing', 'at' => '2026-11-20 12:00:00', 'user_id' => 7]],
            $this->items(),
            [10 => [['user_id' => 7, 'body' => 'План работ согласован', 'at' => '2026-10-28 10:00:00']]],
            [7],
            [7 => 'Иван Петров'],
            '2026-11-01'
        );

        $this->assertSame('План работ согласован', $rows[0]['specialist_comment']);
        $this->assertNull($rows[0]['client_comment']);
    }
}
