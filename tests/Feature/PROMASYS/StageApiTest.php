<?php

namespace Tests\Feature\PROMASYS;

use App\Models\PROMASYS\KbStage;

class StageApiTest extends PromasysApiTestCase
{
    public function test_unauthenticated_returns_401(): void
    {
        $project = $this->makeProject('owner_user', $this->uniqueCode('S'));
        $stage = $this->makeStage($project, 'TODO');

        $this->getJson('/api/kb/projects/' . $project->id . '/stages')->assertStatus(401);
        $this->postJson('/api/kb/projects/' . $project->id . '/stages', [
            'code' => 'DOING',
            'name' => 'Doing',
            'type' => 'doing',
        ])->assertStatus(401);
        $this->putJson('/api/kb/stages/' . $stage->id, ['name' => 'Changed'])->assertStatus(401);
        $this->deleteJson('/api/kb/stages/' . $stage->id)->assertStatus(401);
        $this->postJson('/api/kb/projects/' . $project->id . '/stages/reorder', [
            'stage_ids' => [$stage->id],
        ])->assertStatus(401);
    }

    public function test_user_without_portal_access_returns_403(): void
    {
        $this->actingUser('no_access');
        $this->permissions->hasAppAccess = false;
        $project = $this->makeProject('owner_user', $this->uniqueCode('S'));

        $this->getJson('/api/kb/projects/' . $project->id . '/stages')->assertStatus(403);
        $this->postJson('/api/kb/projects/' . $project->id . '/stages', [
            'code' => 'TODO',
            'name' => 'Todo',
            'type' => 'todo',
        ])->assertStatus(403);
    }

    public function test_non_member_cannot_list_stages(): void
    {
        $this->actingUser('stranger_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('S'));

        $this->getJson('/api/kb/projects/' . $project->id . '/stages')->assertStatus(403);
    }

    public function test_viewer_can_list_stages(): void
    {
        $this->actingUser('viewer_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('S'));
        $this->addMember($project, 'viewer_user', 'viewer');
        $this->makeStage($project, 'TODO');

        $response = $this->getJson('/api/kb/projects/' . $project->id . '/stages')->assertStatus(200);

        $response->assertJsonCount(1, 'data');
        $response->assertJsonPath('data.0.code', 'TODO');
    }

    public function test_viewer_cannot_manage_stages(): void
    {
        $this->actingUser('viewer_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('S'));
        $this->addMember($project, 'viewer_user', 'viewer');
        $stage = $this->makeStage($project, 'TODO');

        $this->postJson('/api/kb/projects/' . $project->id . '/stages', [
            'code' => 'DOING',
            'name' => 'Doing',
            'type' => 'doing',
        ])->assertStatus(403);

        $this->putJson('/api/kb/stages/' . $stage->id, ['name' => 'Changed'])->assertStatus(403);
        $this->deleteJson('/api/kb/stages/' . $stage->id)->assertStatus(403);
        $this->postJson('/api/kb/projects/' . $project->id . '/stages/reorder', [
            'stage_ids' => [$stage->id],
        ])->assertStatus(403);
    }

    public function test_member_cannot_manage_stages(): void
    {
        $this->actingUser('member_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('S'));
        $this->addMember($project, 'member_user', 'member');
        $stage = $this->makeStage($project, 'TODO');

        $this->postJson('/api/kb/projects/' . $project->id . '/stages', [
            'code' => 'DOING',
            'name' => 'Doing',
            'type' => 'doing',
        ])->assertStatus(403);

        $this->putJson('/api/kb/stages/' . $stage->id, ['name' => 'Changed'])->assertStatus(403);
        $this->deleteJson('/api/kb/stages/' . $stage->id)->assertStatus(403);
        $this->postJson('/api/kb/projects/' . $project->id . '/stages/reorder', [
            'stage_ids' => [$stage->id],
        ])->assertStatus(403);
    }

    public function test_admin_can_manage_stages(): void
    {
        $this->actingUser('admin_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('S'));
        $this->addMember($project, 'admin_user', 'admin');

        $first = $this->postJson('/api/kb/projects/' . $project->id . '/stages', [
            'code' => 'TODO',
            'name' => 'Todo',
            'type' => 'todo',
        ])->assertStatus(200)
            ->assertJsonPath('data.code', 'TODO')
            ->assertJsonPath('data.order', 1)
            ->assertJsonPath('data.created_by', 'admin_user');

        $firstId = $first->json('data.id');

        $second = $this->postJson('/api/kb/projects/' . $project->id . '/stages', [
            'code' => 'DOING',
            'name' => 'Doing',
            'type' => 'doing',
        ])->assertStatus(200)
            ->assertJsonPath('data.order', 2);

        $secondId = $second->json('data.id');

        $this->putJson('/api/kb/stages/' . $firstId, [
            'name' => 'To Do',
            'type' => 'todo',
            'color' => '#123456',
            'wip_limit' => 5,
        ])->assertStatus(200)
            ->assertJsonPath('data.name', 'To Do')
            ->assertJsonPath('data.wip_limit', 5)
            ->assertJsonPath('data.updated_by', 'admin_user');

        $this->postJson('/api/kb/projects/' . $project->id . '/stages/reorder', [
            'stage_ids' => [$secondId, $firstId],
        ])->assertStatus(200)
            ->assertJsonPath('data.0.id', $secondId)
            ->assertJsonPath('data.0.order', 1)
            ->assertJsonPath('data.1.id', $firstId)
            ->assertJsonPath('data.1.order', 2);

        $this->deleteJson('/api/kb/stages/' . $secondId)->assertStatus(200);
        $this->assertSame(false, KbStage::findOrFail($secondId)->kbs_is_active);
    }

    public function test_owner_can_manage_stages(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('S'));

        $first = $this->postJson('/api/kb/projects/' . $project->id . '/stages', [
            'code' => 'TODO',
            'name' => 'Todo',
            'type' => 'todo',
        ])->assertStatus(200);

        $firstId = $first->json('data.id');

        $this->putJson('/api/kb/stages/' . $firstId, [
            'name' => 'Todo Updated',
            'type' => 'todo',
        ])->assertStatus(200)
            ->assertJsonPath('data.updated_by', 'owner_user');

        $second = $this->postJson('/api/kb/projects/' . $project->id . '/stages', [
            'code' => 'DONE',
            'name' => 'Done',
            'type' => 'done',
        ])->assertStatus(200);

        $secondId = $second->json('data.id');

        $this->postJson('/api/kb/projects/' . $project->id . '/stages/reorder', [
            'stage_ids' => [$secondId, $firstId],
        ])->assertStatus(200);

        $this->deleteJson('/api/kb/stages/' . $firstId)->assertStatus(200);
    }

    public function test_cross_project_stage_mutation_blocked(): void
    {
        $this->actingUser('owner_user');
        $ownProject = $this->makeProject('owner_user', $this->uniqueCode('S'));
        $otherProject = $this->makeProject('other_owner', $this->uniqueCode('T'));
        $otherStage = $this->makeStage($otherProject, 'TODO');

        $this->getJson('/api/kb/projects/' . $otherProject->id . '/stages')->assertStatus(403);
        $this->putJson('/api/kb/stages/' . $otherStage->id, ['name' => 'Nope'])->assertStatus(403);
        $this->deleteJson('/api/kb/stages/' . $otherStage->id)->assertStatus(403);

        $this->getJson('/api/kb/projects/' . $ownProject->id . '/stages')->assertStatus(200);
    }

    public function test_stage_code_is_normalized_uppercase(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('S'));

        $this->postJson('/api/kb/projects/' . $project->id . '/stages', [
            'code' => 'doing',
            'name' => 'Doing',
            'type' => 'doing',
        ])->assertStatus(200)
            ->assertJsonPath('data.code', 'DOING');

        $this->assertDatabaseHas('kb_stage_mstr', [
            'kbp_id' => $project->id,
            'kbs_code' => 'DOING',
        ], 'sqlsrv_kanban');
    }

    public function test_duplicate_stage_code_same_project_rejected(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('S'));

        $this->postJson('/api/kb/projects/' . $project->id . '/stages', [
            'code' => 'TODO',
            'name' => 'Todo',
            'type' => 'todo',
        ])->assertStatus(200);

        $this->postJson('/api/kb/projects/' . $project->id . '/stages', [
            'code' => 'todo',
            'name' => 'Todo duplicate',
            'type' => 'todo',
        ])->assertStatus(422)
            ->assertJsonStructure(['errors' => ['code']]);
    }

    public function test_same_stage_code_different_project_allowed(): void
    {
        $this->actingUser('owner_user');
        $projectA = $this->makeProject('owner_user', $this->uniqueCode('S'));
        $projectB = $this->makeProject('owner_user', $this->uniqueCode('T'));

        $this->postJson('/api/kb/projects/' . $projectA->id . '/stages', [
            'code' => 'TODO',
            'name' => 'Todo',
            'type' => 'todo',
        ])->assertStatus(200);

        $this->postJson('/api/kb/projects/' . $projectB->id . '/stages', [
            'code' => 'TODO',
            'name' => 'Todo',
            'type' => 'todo',
        ])->assertStatus(200);
    }

    public function test_stage_code_is_immutable(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('S'));
        $stage = $this->makeStage($project, 'TODO');

        $this->putJson('/api/kb/stages/' . $stage->id, [
            'code' => 'DONE',
            'name' => 'Changed',
        ])->assertStatus(422)
            ->assertJsonPath('message', 'Stage code is immutable.');

        $this->assertSame('TODO', $stage->fresh()->kbs_code);
    }

    public function test_invalid_stage_code_rejected(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('S'));

        $this->postJson('/api/kb/projects/' . $project->id . '/stages', [
            'code' => 'BAD-CODE',
            'name' => 'Bad code',
            'type' => 'todo',
        ])->assertStatus(422)
            ->assertJsonStructure(['errors' => ['code']]);
    }

    public function test_invalid_stage_type_rejected(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('S'));

        $this->postJson('/api/kb/projects/' . $project->id . '/stages', [
            'code' => 'TYPE',
            'name' => 'Invalid',
            'type' => 'invalid',
        ])->assertStatus(422)
            ->assertJsonStructure(['errors' => ['type']]);
    }

    public function test_invalid_wip_rejected(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('S'));

        foreach ([0, -1, 'abc'] as $wip) {
            $this->postJson('/api/kb/projects/' . $project->id . '/stages', [
                'code' => 'WIP',
                'name' => 'WIP',
                'type' => 'todo',
                'wip_limit' => $wip,
            ])->assertStatus(422)
                ->assertJsonStructure(['errors' => ['wip_limit']]);
        }
    }

    public function test_null_wip_accepted(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('S'));

        $this->postJson('/api/kb/projects/' . $project->id . '/stages', [
            'code' => 'NULLWIP',
            'name' => 'No WIP',
            'type' => 'todo',
            'wip_limit' => null,
        ])->assertStatus(200)
            ->assertJsonPath('data.wip_limit', null);

        $this->assertDatabaseHas('kb_stage_mstr', [
            'kbp_id' => $project->id,
            'kbs_code' => 'NULLWIP',
            'kbs_wip_limit' => null,
        ], 'sqlsrv_kanban');
    }

    public function test_new_stages_append_in_deterministic_order(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('S'));

        $this->postJson('/api/kb/projects/' . $project->id . '/stages', [
            'code' => 'A',
            'name' => 'A',
            'type' => 'backlog',
        ])->assertStatus(200)->assertJsonPath('data.order', 1);

        $this->postJson('/api/kb/projects/' . $project->id . '/stages', [
            'code' => 'B',
            'name' => 'B',
            'type' => 'todo',
        ])->assertStatus(200)->assertJsonPath('data.order', 2);

        $this->postJson('/api/kb/projects/' . $project->id . '/stages', [
            'code' => 'C',
            'name' => 'C',
            'type' => 'doing',
        ])->assertStatus(200)->assertJsonPath('data.order', 3);
    }

    public function test_new_stage_appends_after_highest_active_stage(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('S'));
        $first = $this->makeStage($project, 'A');
        $second = $this->makeStage($project, 'B');

        $this->deleteJson('/api/kb/stages/' . $second->id)->assertStatus(200);

        $this->postJson('/api/kb/projects/' . $project->id . '/stages', [
            'code' => 'C',
            'name' => 'C',
            'type' => 'todo',
        ])->assertStatus(200)
            ->assertJsonPath('data.order', 2);

        $this->assertSame(1, $first->fresh()->kbs_order);
    }

    public function test_reorder_produces_contiguous_order(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('S'));
        $a = $this->makeStage($project, 'A');
        $b = $this->makeStage($project, 'B');
        $c = $this->makeStage($project, 'C');

        $this->postJson('/api/kb/projects/' . $project->id . '/stages/reorder', [
            'stage_ids' => [$c->id, $b->id, $a->id],
        ])->assertStatus(200)
            ->assertJsonPath('data.0.id', $c->id)
            ->assertJsonPath('data.0.order', 1)
            ->assertJsonPath('data.1.id', $b->id)
            ->assertJsonPath('data.1.order', 2)
            ->assertJsonPath('data.2.id', $a->id)
            ->assertJsonPath('data.2.order', 3);

        $this->assertSame(1, $c->fresh()->kbs_order);
        $this->assertSame(2, $b->fresh()->kbs_order);
        $this->assertSame(3, $a->fresh()->kbs_order);
    }

    public function test_duplicate_reorder_ids_rejected(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('S'));
        $a = $this->makeStage($project, 'A');
        $b = $this->makeStage($project, 'B');
        $c = $this->makeStage($project, 'C');

        $this->postJson('/api/kb/projects/' . $project->id . '/stages/reorder', [
            'stage_ids' => [$a->id, $a->id, $b->id],
        ])->assertStatus(422)
            ->assertJsonStructure(['errors']);

        $this->assertSame(1, $a->fresh()->kbs_order);
        $this->assertSame(2, $b->fresh()->kbs_order);
        $this->assertSame(3, $c->fresh()->kbs_order);
    }

    public function test_foreign_project_ids_rejected(): void
    {
        $this->actingUser('owner_user');
        $projectA = $this->makeProject('owner_user', $this->uniqueCode('S'));
        $projectB = $this->makeProject('owner_user', $this->uniqueCode('T'));
        $a1 = $this->makeStage($projectA, 'A1');
        $a2 = $this->makeStage($projectA, 'A2');
        $b1 = $this->makeStage($projectB, 'B1');

        $this->postJson('/api/kb/projects/' . $projectA->id . '/stages/reorder', [
            'stage_ids' => [$a1->id, $b1->id],
        ])->assertStatus(422)
            ->assertJsonStructure(['errors' => ['stage_ids']]);

        $this->assertSame(1, $a1->fresh()->kbs_order);
        $this->assertSame(2, $a2->fresh()->kbs_order);
    }

    public function test_partial_reorder_rejected(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('S'));
        $a = $this->makeStage($project, 'A');
        $b = $this->makeStage($project, 'B');
        $c = $this->makeStage($project, 'C');

        $this->postJson('/api/kb/projects/' . $project->id . '/stages/reorder', [
            'stage_ids' => [$a->id, $b->id],
        ])->assertStatus(422)
            ->assertJsonStructure(['errors' => ['stage_ids']]);

        $this->assertSame(1, $a->fresh()->kbs_order);
        $this->assertSame(2, $b->fresh()->kbs_order);
        $this->assertSame(3, $c->fresh()->kbs_order);
    }

    public function test_failed_reorder_leaves_previous_ordering_unchanged(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('S'));
        $a = $this->makeStage($project, 'A');
        $b = $this->makeStage($project, 'B');
        $c = $this->makeStage($project, 'C');

        $this->postJson('/api/kb/projects/' . $project->id . '/stages/reorder', [
            'stage_ids' => [$c->id, $a->id],
        ])->assertStatus(422);

        $this->assertSame(1, $a->fresh()->kbs_order);
        $this->assertSame(2, $b->fresh()->kbs_order);
        $this->assertSame(3, $c->fresh()->kbs_order);
    }

    public function test_stage_with_card_cannot_be_removed(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('S'));
        $stage = $this->makeStage($project, 'TODO');
        $card = $this->makeCard($project, $stage);

        $this->deleteJson('/api/kb/stages/' . $stage->id)
            ->assertStatus(409)
            ->assertJsonPath('errors.code', 'STAGE_HAS_CARDS');

        $this->assertSame(true, $stage->fresh()->kbs_is_active);
        $this->assertSame((int) $stage->id, (int) $card->fresh()->kbs_id);
    }

    public function test_stage_without_cards_is_deactivated(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('S'));
        $stage = $this->makeStage($project, 'TODO');

        $this->deleteJson('/api/kb/stages/' . $stage->id)->assertStatus(200);

        $this->assertSame(false, $stage->fresh()->kbs_is_active);

        $response = $this->getJson('/api/kb/projects/' . $project->id . '/stages')->assertStatus(200);
        $response->assertJsonCount(0, 'data');
    }

    public function test_client_cannot_spoof_created_by_updated_by(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('S'));

        $response = $this->postJson('/api/kb/projects/' . $project->id . '/stages', [
            'code' => 'TODO',
            'name' => 'Todo',
            'type' => 'todo',
            'created_by' => 'spoofed_user',
            'updated_by' => 'spoofed_user',
        ])->assertStatus(200);

        $stageId = $response->json('data.id');
        $stage = KbStage::findOrFail($stageId);

        $this->assertSame('owner_user', $stage->created_by);
        $this->assertSame('owner_user', $stage->updated_by);

        $this->putJson('/api/kb/stages/' . $stageId, [
            'name' => 'Updated',
            'updated_by' => 'spoofed_user',
        ])->assertStatus(200);

        $this->assertSame('owner_user', $stage->fresh()->updated_by);
    }

    public function test_project_isolation_preserved(): void
    {
        $this->actingUser('owner_user');
        $projectA = $this->makeProject('owner_user', $this->uniqueCode('S'));
        $projectB = $this->makeProject('owner_user', $this->uniqueCode('T'));
        $this->makeStage($projectA, 'TODO');
        $this->makeStage($projectB, 'DONE');

        $responseA = $this->getJson('/api/kb/projects/' . $projectA->id . '/stages')->assertStatus(200);
        $responseA->assertJsonCount(1, 'data');
        $responseA->assertJsonPath('data.0.code', 'TODO');

        $responseB = $this->getJson('/api/kb/projects/' . $projectB->id . '/stages')->assertStatus(200);
        $responseB->assertJsonCount(1, 'data');
        $responseB->assertJsonPath('data.0.code', 'DONE');
    }
}
