<?php

namespace Tests\Feature\PROMASYS;

use App\Models\PROMASYS\KbCardSeq;
use App\Models\PROMASYS\KbMember;
use App\Models\PROMASYS\KbProject;
use App\Services\PROMASYS\KbProjectService;
use Illuminate\Support\Facades\DB;

class ProjectApiTest extends PromasysApiTestCase
{
    public function test_unauthenticated_returns_401(): void
    {
        $this->getJson('/api/kb/projects')->assertStatus(401);
    }

    public function test_user_without_portal_access_returns_403(): void
    {
        $this->actingUser('no_access');
        $this->permissions->hasAppAccess = false;

        $this->getJson('/api/kb/projects')
            ->assertStatus(403)
            ->assertJson(['status' => false]);
    }

    public function test_create_project_creates_owner_membership_and_card_sequence(): void
    {
        $this->actingUser('owner_user');
        $code = $this->uniqueCode('P');

        $response = $this->postJson('/api/kb/projects', [
            'code' => strtolower($code),
            'name' => 'Promasys Test',
            'description' => 'Project description',
            'visibility' => 'internal',
            'mode' => 'kanban',
            'settings' => ['theme' => 'blue'],
            'owner' => 'spoofed_owner',
            'created_by' => 'spoofed_creator',
        ]);

        $response->assertStatus(200)
            ->assertJson(['status' => true])
            ->assertJsonPath('data.code', $code)
            ->assertJsonPath('data.owner', 'owner_user')
            ->assertJsonPath('data.role', 'owner')
            ->assertJsonPath('data.settings.theme', 'blue');

        $project = KbProject::where('kbp_code', $code)->firstOrFail();

        $this->assertSame('owner_user', $project->kbp_owner);
        $this->assertSame('owner_user', $project->created_by);
        $this->assertSame('owner_user', $project->updated_by);

        $this->assertDatabaseHas('kb_member_map', [
            'kbp_id' => $project->id,
            'kbm_username' => 'owner_user',
            'kbm_role' => 'owner',
        ], 'sqlsrv_kanban');

        $this->assertDatabaseHas('kb_card_seq', [
            'kbp_id' => $project->id,
            'kbsq_last' => 0,
        ], 'sqlsrv_kanban');
    }

    public function test_duplicate_project_code_is_rejected(): void
    {
        $this->actingUser('owner_user');
        $code = $this->uniqueCode('D');

        $this->postJson('/api/kb/projects', [
            'code' => $code,
            'name' => 'First',
        ])->assertStatus(200);

        $this->postJson('/api/kb/projects', [
            'code' => strtolower($code),
            'name' => 'Second',
        ])->assertStatus(422)
            ->assertJsonPath('status', false)
            ->assertJsonStructure(['errors' => ['code']]);
    }

    public function test_project_code_is_immutable(): void
    {
        $this->actingUser('owner_user');
        $code = $this->uniqueCode('I');
        $project = $this->makeProject('owner_user', $code);

        $this->putJson('/api/kb/projects/' . $project->id, [
            'code' => $this->uniqueCode('X'),
            'name' => 'Changed',
        ])->assertStatus(422)
            ->assertJsonPath('message', 'Project code is immutable.');

        $this->assertSame($code, $project->fresh()->kbp_code);
    }

    public function test_owner_can_update_project(): void
    {
        $this->actingUser('owner_user');
        $code = $this->uniqueCode('U');
        $project = $this->makeProject('owner_user', $code);

        $this->putJson('/api/kb/projects/' . $project->id, [
            'name' => 'Updated name',
            'description' => 'Updated description',
            'visibility' => 'internal',
            'settings' => ['updated' => true],
        ])->assertStatus(200)
            ->assertJsonPath('data.name', 'Updated name')
            ->assertJsonPath('data.visibility', 'internal')
            ->assertJsonPath('data.settings.updated', true);

        $project->refresh();

        $this->assertSame('Updated name', $project->kbp_name);
        $this->assertSame('Updated description', $project->kbp_desc);
        $this->assertSame('owner_user', $project->updated_by);
    }

    public function test_admin_cannot_update_project(): void
    {
        $this->actingUser('admin_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('A'));
        $this->addMember($project, 'admin_user', 'admin');

        $this->putJson('/api/kb/projects/' . $project->id, [
            'name' => 'Nope',
        ])->assertStatus(403);
    }

    public function test_viewer_cannot_update_project(): void
    {
        $this->actingUser('viewer_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('V'));
        $this->addMember($project, 'viewer_user', 'viewer');

        $this->putJson('/api/kb/projects/' . $project->id, [
            'name' => 'Nope',
        ])->assertStatus(403);
    }

    public function test_non_member_cannot_view_project(): void
    {
        $this->actingUser('stranger_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('N'));

        $this->getJson('/api/kb/projects/' . $project->id)->assertStatus(403);
    }

    public function test_member_can_view_project(): void
    {
        $this->actingUser('member_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('M'));
        $this->addMember($project, 'member_user', 'member');

        $this->getJson('/api/kb/projects/' . $project->id)
            ->assertStatus(200)
            ->assertJsonPath('data.role', 'member')
            ->assertJsonPath('data.code', $project->kbp_code);
    }

    public function test_cross_project_access_is_blocked(): void
    {
        $this->actingUser('owner_user');
        $ownProject = $this->makeProject('owner_user', $this->uniqueCode('O'));
        $otherProject = $this->makeProject('other_owner', $this->uniqueCode('T'));

        $this->getJson('/api/kb/projects/' . $ownProject->id)->assertStatus(200);
        $this->getJson('/api/kb/projects/' . $otherProject->id)->assertStatus(403);
    }

    public function test_project_list_returns_only_memberships(): void
    {
        $this->actingUser('owner_user');
        $ownProject = $this->makeProject('owner_user', $this->uniqueCode('L'));
        $this->makeProject('other_owner', $this->uniqueCode('Z'));

        $response = $this->getJson('/api/kb/projects')->assertStatus(200);

        $response->assertJsonCount(1, 'data');
        $response->assertJsonPath('data.0.code', $ownProject->kbp_code);
    }

    public function test_project_creation_is_atomic_when_sequence_insert_fails(): void
    {
        $service = $this->app->make(KbProjectService::class);
        $code = $this->uniqueCode('R');
        $actor = 'atomic_owner';
        $failed = false;

        DB::connection('sqlsrv_kanban')->listen(function ($query) use (&$failed) {
            if (!$failed && stripos($query->sql, 'insert') !== false && stripos($query->sql, 'kb_card_seq') !== false) {
                $failed = true;
                throw new \RuntimeException('forced sequence failure');
            }
        });

        $thrown = null;

        try {
            $service->createProject($actor, [
                'code' => $code,
                'name' => 'Atomic project',
            ]);
        } catch (\Throwable $e) {
            $thrown = $e;
        }

        $this->assertNotNull($thrown, 'Expected the forced sequence failure.');
        $this->assertStringContainsString('forced sequence failure', $thrown->getMessage());

        $this->assertSame(0, KbProject::where('kbp_code', $code)->count());
        $this->assertSame(0, KbMember::where('kbm_username', $actor)->count());
        $this->assertSame(0, KbCardSeq::whereHas('project', function ($query) use ($code) {
            $query->where('kbp_code', $code);
        })->count());
    }
}
