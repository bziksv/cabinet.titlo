<?php
namespace Tests\Unit;
use App\Support\RelevanceJobOrigin;
use PHPUnit\Framework\TestCase;
class RelevanceJobOriginTest extends TestCase
{
    public function test_legacy_is_unknown_not_assumed_manual(): void
    {
        $result = RelevanceJobOrigin::describe((object) ['job' => 'RelevanceAnalyseQueue']);
        $this->assertSame('Не определено', $result['source_label']);
        $this->assertSame('Не определено', $result['launch_label']);
    }
    public function test_explicit_manual_and_batch_metadata(): void
    {
        $result = RelevanceJobOrigin::describe((object) ['_launch_source' => 'cabinet', '_launch_mode' => 'batch', '_launch_id' => 'launch-1']);
        $this->assertSame('Кабинет', $result['source_label']);
        $this->assertSame('Массовый', $result['launch_label']);
        $this->assertSame('launch-1', $result['launch_id']);
    }

    public function test_api_single_job_uses_analysis_id_as_launch_id(): void
    {
        $analysis = (object) ['public_id' => 'analysis-uuid', 'request_payload' => []];
        $result = RelevanceJobOrigin::describe((object) [], $analysis);
        $this->assertSame('analysis-uuid', $result['launch_id']);
    }

    public function test_api_tracking_and_batch_membership_override_missing_metadata(): void
    {
        $analysis = (object) ['request_payload' => []];
        $result = RelevanceJobOrigin::describe((object) [], $analysis, (object) ['batch_id' => 5]);
        $this->assertSame('API', $result['source_label']);
        $this->assertSame('Массовый', $result['launch_label']);
        $this->assertSame('5', $result['launch_id']);
    }
}
