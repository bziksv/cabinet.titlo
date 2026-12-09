<?php
namespace Tests\Unit;
use App\Support\IntegrationRelevancePriority;
use PHPUnit\Framework\TestCase;
class IntegrationRelevancePriorityTest extends TestCase
{
    public function test_priority_is_allowlisted_and_legacy_defaults_to_normal(): void
    {
        $this->assertSame('relevance_normal_priority', IntegrationRelevancePriority::normalize(null));
        $this->assertSame('relevance_normal_priority', IntegrationRelevancePriority::normalize('evil'));
        $this->assertSame('relevance_high_priority', IntegrationRelevancePriority::normalize('relevance_high_priority'));
        $this->assertSame('relevance_medium_priority', IntegrationRelevancePriority::normalize('relevance_medium_priority'));
    }
}
