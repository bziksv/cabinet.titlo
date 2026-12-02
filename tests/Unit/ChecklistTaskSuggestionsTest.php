<?php
namespace Tests\Unit;
use App\Support\ChecklistTaskSuggestions;
use PHPUnit\Framework\TestCase;
class ChecklistTaskSuggestionsTest extends TestCase
{
    public function test_titles_are_grouped_by_stage_deduplicated_and_ordered(): void
    {
        $template = (object) ['tasks' => collect([
            (object) ['stage_key' => 'monitor', 'title' => 'Проверить позиции', 'sort' => 2],
            (object) ['stage_key' => 'audit', 'title' => 'Аудит', 'sort' => 1],
            (object) ['stage_key' => 'monitor', 'title' => 'Проверить позиции', 'sort' => 3],
            (object) ['stage_key' => 'monitor', 'title' => ' ', 'sort' => 4],
        ])];
        $this->assertSame(['audit' => ['Аудит'], 'monitor' => ['Проверить позиции']], ChecklistTaskSuggestions::forTemplate($template));
        $this->assertSame([], ChecklistTaskSuggestions::forTemplate(null));
        $this->assertSame([], ChecklistTaskSuggestions::forTemplate((object) ['tasks' => collect()]));
    }
}
