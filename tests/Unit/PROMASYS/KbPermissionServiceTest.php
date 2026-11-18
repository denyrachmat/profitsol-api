<?php

namespace Tests\Unit\PROMASYS;

use App\Services\PROMASYS\KbPermissionService;
use PHPUnit\Framework\TestCase;

class KbPermissionServiceTest extends TestCase
{
    private KbPermissionService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new KbPermissionService();
    }

    public function test_owner_can_do_everything(): void
    {
        foreach (KbPermissionService::ABILITIES as $ability) {
            $this->assertTrue($this->service->roleAllows('owner', $ability), $ability);
        }
    }

    public function test_admin_cannot_manage_project(): void
    {
        $this->assertTrue($this->service->roleAllows('admin', KbPermissionService::ABILITY_MANAGE_STAGES));
        $this->assertTrue($this->service->roleAllows('admin', KbPermissionService::ABILITY_MANAGE_LABELS));
        $this->assertTrue($this->service->roleAllows('admin', KbPermissionService::ABILITY_MANAGE_MEMBERS));
        $this->assertFalse($this->service->roleAllows('admin', KbPermissionService::ABILITY_MANAGE_PROJECT));
    }

    public function test_member_can_work_but_not_manage(): void
    {
        $this->assertTrue($this->service->roleAllows('member', KbPermissionService::ABILITY_CREATE_CARD));
        $this->assertTrue($this->service->roleAllows('member', KbPermissionService::ABILITY_EDIT_CARD));
        $this->assertTrue($this->service->roleAllows('member', KbPermissionService::ABILITY_MOVE_CARD));
        $this->assertTrue($this->service->roleAllows('member', KbPermissionService::ABILITY_COMMENT));
        $this->assertFalse($this->service->roleAllows('member', KbPermissionService::ABILITY_MANAGE_STAGES));
        $this->assertFalse($this->service->roleAllows('member', KbPermissionService::ABILITY_MANAGE_LABELS));
        $this->assertFalse($this->service->roleAllows('member', KbPermissionService::ABILITY_MANAGE_MEMBERS));
        $this->assertFalse($this->service->roleAllows('member', KbPermissionService::ABILITY_MANAGE_PROJECT));
    }

    public function test_viewer_can_only_view(): void
    {
        $this->assertTrue($this->service->roleAllows('viewer', KbPermissionService::ABILITY_VIEW));
        $this->assertFalse($this->service->roleAllows('viewer', KbPermissionService::ABILITY_CREATE_CARD));
        $this->assertFalse($this->service->roleAllows('viewer', KbPermissionService::ABILITY_EDIT_CARD));
        $this->assertFalse($this->service->roleAllows('viewer', KbPermissionService::ABILITY_MOVE_CARD));
        $this->assertFalse($this->service->roleAllows('viewer', KbPermissionService::ABILITY_COMMENT));
        $this->assertFalse($this->service->roleAllows('viewer', KbPermissionService::ABILITY_MANAGE_STAGES));
        $this->assertFalse($this->service->roleAllows('viewer', KbPermissionService::ABILITY_MANAGE_LABELS));
        $this->assertFalse($this->service->roleAllows('viewer', KbPermissionService::ABILITY_MANAGE_MEMBERS));
        $this->assertFalse($this->service->roleAllows('viewer', KbPermissionService::ABILITY_MANAGE_PROJECT));
    }

    public function test_null_role_is_denied(): void
    {
        foreach (KbPermissionService::ABILITIES as $ability) {
            $this->assertFalse($this->service->roleAllows(null, $ability), $ability);
        }
    }

    public function test_unknown_ability_is_denied(): void
    {
        $this->assertFalse($this->service->roleAllows('owner', 'fly'));
    }

    public function test_permissions_for_role_contains_all_abilities(): void
    {
        $permissions = $this->service->permissionsForRole('member');

        $this->assertSame('member', $permissions['role']);

        foreach (KbPermissionService::ABILITIES as $ability) {
            $this->assertArrayHasKey('can_' . $ability, $permissions);
        }
    }

    public function test_permissions_for_null_role_are_all_false(): void
    {
        $permissions = $this->service->permissionsForRole(null);

        $this->assertNull($permissions['role']);

        foreach (KbPermissionService::ABILITIES as $ability) {
            $this->assertFalse($permissions['can_' . $ability], $ability);
        }
    }
}
