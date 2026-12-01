<?php

namespace Tests\Unit;

use App\SiteAuditProject;
use PHPUnit\Framework\TestCase;

class SiteAuditSettingsPermissionTest extends TestCase
{
    public function test_settings_permissions_do_not_expand_deletion_permissions(): void
    {
        foreach (['owner', 'pm', 'auditor', 'participant', null] as $role) {
            $project = new class extends SiteAuditProject {
                public $testRole;
                public function teamMemberRoleFor(int $userId): ?string { return $this->testRole; }
            };
            $project->user_id = 4;
            $project->testRole = $role;
            $this->assertTrue($project->canEditSettingsBy(4));
            $this->assertSame(in_array($role, ['owner', 'pm', 'auditor'], true), $project->canEditSettingsBy(5));
            $this->assertFalse($project->canManageBy(5));
        }
    }
}
