<?php

namespace Tests\Feature\PROMASYS;

use App\Models\PROMASYS\KbMember;

class MemberApiTest extends PromasysApiTestCase
{
    public function test_unauthenticated_returns_401(): void
    {
        $project = $this->makeProject('owner_user', $this->uniqueCode('M'));

        $this->getJson('/api/kb/projects/' . $project->id . '/members')->assertStatus(401);
    }

    public function test_user_without_portal_access_returns_403(): void
    {
        $this->actingUser('no_access');
        $this->permissions->hasAppAccess = false;
        $project = $this->makeProject('owner_user', $this->uniqueCode('M'));

        $this->getJson('/api/kb/projects/' . $project->id . '/members')->assertStatus(403);
    }

    public function test_non_member_cannot_list_members(): void
    {
        $this->actingUser('stranger_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('M'));

        $this->getJson('/api/kb/projects/' . $project->id . '/members')->assertStatus(403);
    }

    public function test_viewer_can_list_members(): void
    {
        $this->actingUser('viewer_user');
        $this->users->names = [
            'owner_user' => 'Owner Name',
            'viewer_user' => 'Viewer Name',
        ];
        $project = $this->makeProject('owner_user', $this->uniqueCode('M'));
        $this->addMember($project, 'viewer_user', 'viewer');

        $response = $this->getJson('/api/kb/projects/' . $project->id . '/members')->assertStatus(200);

        $response->assertJsonCount(2, 'data');
        $response->assertJsonFragment([
            'username' => 'owner_user',
            'role' => 'owner',
            'display_name' => 'Owner Name',
        ]);
        $response->assertJsonFragment([
            'username' => 'viewer_user',
            'role' => 'viewer',
            'display_name' => 'Viewer Name',
        ]);
    }

    public function test_member_cannot_add_member(): void
    {
        $this->actingUser('member_user');
        $this->users->active = ['new_user'];
        $project = $this->makeProject('owner_user', $this->uniqueCode('M'));
        $this->addMember($project, 'member_user', 'member');

        $this->postJson('/api/kb/projects/' . $project->id . '/members', [
            'username' => 'new_user',
            'role' => 'member',
        ])->assertStatus(403);
    }

    public function test_admin_can_add_member(): void
    {
        $this->actingUser('admin_user');
        $this->users->active = ['new_user'];
        $this->users->names = ['new_user' => 'New User'];
        $project = $this->makeProject('owner_user', $this->uniqueCode('M'));
        $this->addMember($project, 'admin_user', 'admin');

        $this->postJson('/api/kb/projects/' . $project->id . '/members', [
            'username' => 'new_user',
            'role' => 'member',
        ])->assertStatus(200)
            ->assertJsonPath('data.username', 'new_user')
            ->assertJsonPath('data.role', 'member')
            ->assertJsonPath('data.display_name', 'New User');

        $member = KbMember::where('kbp_id', $project->id)
            ->where('kbm_username', 'new_user')
            ->firstOrFail();

        $this->assertSame('member', $member->kbm_role);
        $this->assertSame('admin_user', $member->created_by);
    }

    public function test_owner_can_add_member(): void
    {
        $this->actingUser('owner_user');
        $this->users->active = ['new_user'];
        $project = $this->makeProject('owner_user', $this->uniqueCode('M'));

        $this->postJson('/api/kb/projects/' . $project->id . '/members', [
            'username' => 'new_user',
            'role' => 'admin',
        ])->assertStatus(200);
    }

    public function test_member_add_rejects_unknown_user(): void
    {
        $this->actingUser('admin_user');
        $this->users->active = [];
        $project = $this->makeProject('owner_user', $this->uniqueCode('M'));
        $this->addMember($project, 'admin_user', 'admin');

        $this->postJson('/api/kb/projects/' . $project->id . '/members', [
            'username' => 'ghost_user',
            'role' => 'member',
        ])->assertStatus(422)
            ->assertJsonStructure(['errors' => ['username']]);
    }

    public function test_member_add_rejects_owner_role(): void
    {
        $this->actingUser('admin_user');
        $this->users->active = ['new_user'];
        $project = $this->makeProject('owner_user', $this->uniqueCode('M'));
        $this->addMember($project, 'admin_user', 'admin');

        $this->postJson('/api/kb/projects/' . $project->id . '/members', [
            'username' => 'new_user',
            'role' => 'owner',
        ])->assertStatus(422)
            ->assertJsonStructure(['errors' => ['role']]);
    }

    public function test_owner_cannot_be_removed(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('M'));

        $this->deleteJson('/api/kb/projects/' . $project->id . '/members/owner_user')
            ->assertStatus(422)
            ->assertJsonPath('message', 'Project owner cannot be removed.');

        $this->assertDatabaseHas('kb_member_map', [
            'kbp_id' => $project->id,
            'kbm_username' => 'owner_user',
            'kbm_role' => 'owner',
        ], 'sqlsrv_kanban');
    }

    public function test_admin_cannot_remove_owner(): void
    {
        $this->actingUser('admin_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('M'));
        $this->addMember($project, 'admin_user', 'admin');

        $this->deleteJson('/api/kb/projects/' . $project->id . '/members/owner_user')
            ->assertStatus(422);
    }

    public function test_admin_can_remove_member(): void
    {
        $this->actingUser('admin_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('M'));
        $this->addMember($project, 'admin_user', 'admin');
        $this->addMember($project, 'member_user', 'member');

        $this->deleteJson('/api/kb/projects/' . $project->id . '/members/member_user')
            ->assertStatus(200);

        $this->assertDatabaseMissing('kb_member_map', [
            'kbp_id' => $project->id,
            'kbm_username' => 'member_user',
        ], 'sqlsrv_kanban');
    }

    public function test_owner_can_remove_admin(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('M'));
        $this->addMember($project, 'admin_user', 'admin');

        $this->deleteJson('/api/kb/projects/' . $project->id . '/members/admin_user')
            ->assertStatus(200);

        $this->assertDatabaseMissing('kb_member_map', [
            'kbp_id' => $project->id,
            'kbm_username' => 'admin_user',
        ], 'sqlsrv_kanban');
    }

    public function test_member_delete_unknown_returns_404(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('M'));

        $this->deleteJson('/api/kb/projects/' . $project->id . '/members/ghost_user')
            ->assertStatus(404);
    }

    public function test_cross_project_member_access_is_blocked(): void
    {
        $this->actingUser('owner_user');
        $ownProject = $this->makeProject('owner_user', $this->uniqueCode('M'));
        $otherProject = $this->makeProject('other_owner', $this->uniqueCode('N'));

        $this->getJson('/api/kb/projects/' . $ownProject->id . '/members')->assertStatus(200);
        $this->getJson('/api/kb/projects/' . $otherProject->id . '/members')->assertStatus(403);
    }
}
