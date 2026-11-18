<?php

namespace Tests\Feature\PROMASYS;

use App\Models\PROMASYS\KbCardLabel;
use App\Models\PROMASYS\KbLabel;

class LabelApiTest extends PromasysApiTestCase
{
    public function test_unauthenticated_returns_401(): void
    {
        $project = $this->makeProject('owner_user', $this->uniqueCode('L'));

        $this->getJson('/api/kb/projects/' . $project->id . '/labels')->assertStatus(401);
        $this->postJson('/api/kb/projects/' . $project->id . '/labels', [
            'name' => 'backend',
        ])->assertStatus(401);
    }

    public function test_no_portal_access_returns_403(): void
    {
        $this->actingUser('owner_user');
        $this->permissions->hasAppAccess = false;
        $project = $this->makeProject('owner_user', $this->uniqueCode('L'));

        $this->getJson('/api/kb/projects/' . $project->id . '/labels')->assertStatus(403);
        $this->postJson('/api/kb/projects/' . $project->id . '/labels', [
            'name' => 'backend',
        ])->assertStatus(403);
    }

    public function test_non_member_cannot_access_labels(): void
    {
        $this->actingUser('stranger_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('L'));

        $this->getJson('/api/kb/projects/' . $project->id . '/labels')->assertStatus(403);
        $this->postJson('/api/kb/projects/' . $project->id . '/labels', [
            'name' => 'backend',
        ])->assertStatus(403);
    }

    public function test_viewer_can_read_but_not_manage_labels(): void
    {
        $this->actingUser('viewer_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('L'));
        $this->addMember($project, 'viewer_user', 'viewer');
        $label = $this->makeLabel($project, 'backend');

        $this->getJson('/api/kb/projects/' . $project->id . '/labels')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data');

        $this->postJson('/api/kb/projects/' . $project->id . '/labels', [
            'name' => 'frontend',
        ])->assertStatus(403);

        $this->putJson('/api/kb/labels/' . $label->id, [
            'name' => 'renamed',
        ])->assertStatus(403);

        $this->deleteJson('/api/kb/labels/' . $label->id)->assertStatus(403);
    }

    public function test_member_can_read_but_not_manage_labels(): void
    {
        $this->actingUser('member_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('L'));
        $this->addMember($project, 'member_user', 'member');
        $label = $this->makeLabel($project, 'backend');

        $this->getJson('/api/kb/projects/' . $project->id . '/labels')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data');

        $this->postJson('/api/kb/projects/' . $project->id . '/labels', [
            'name' => 'frontend',
        ])->assertStatus(403);

        $this->putJson('/api/kb/labels/' . $label->id, [
            'name' => 'renamed',
        ])->assertStatus(403);

        $this->deleteJson('/api/kb/labels/' . $label->id)->assertStatus(403);
    }

    public function test_admin_can_manage_labels(): void
    {
        $this->actingUser('admin_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('L'));
        $this->addMember($project, 'admin_user', 'admin');

        $created = $this->postJson('/api/kb/projects/' . $project->id . '/labels', [
            'name' => 'backend',
            'color' => '#123456',
        ])->assertStatus(200)
            ->assertJsonPath('data.name', 'backend');

        $labelId = $created->json('data.id');

        $this->putJson('/api/kb/labels/' . $labelId, [
            'name' => 'frontend',
        ])->assertStatus(200)
            ->assertJsonPath('data.name', 'frontend');

        $this->deleteJson('/api/kb/labels/' . $labelId)->assertStatus(200);

        $this->assertTrue(KbLabel::withTrashed()->findOrFail($labelId)->trashed());
    }

    public function test_owner_can_manage_labels(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('L'));

        $created = $this->postJson('/api/kb/projects/' . $project->id . '/labels', [
            'name' => 'backend',
        ])->assertStatus(200);

        $labelId = $created->json('data.id');

        $this->putJson('/api/kb/labels/' . $labelId, [
            'name' => 'frontend',
        ])->assertStatus(200);

        $this->deleteJson('/api/kb/labels/' . $labelId)->assertStatus(200);
    }

    public function test_duplicate_label_name_same_project_rejected(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('L'));

        $this->postJson('/api/kb/projects/' . $project->id . '/labels', [
            'name' => 'backend',
        ])->assertStatus(200);

        $this->postJson('/api/kb/projects/' . $project->id . '/labels', [
            'name' => 'backend',
        ])->assertStatus(422)
            ->assertJsonStructure(['errors' => ['name']]);
    }

    public function test_same_label_name_different_project_allowed(): void
    {
        $this->actingUser('owner_user');
        $projectA = $this->makeProject('owner_user', $this->uniqueCode('L'));
        $projectB = $this->makeProject('owner_user', $this->uniqueCode('M'));

        $this->postJson('/api/kb/projects/' . $projectA->id . '/labels', [
            'name' => 'backend',
        ])->assertStatus(200);

        $this->postJson('/api/kb/projects/' . $projectB->id . '/labels', [
            'name' => 'backend',
        ])->assertStatus(200);
    }

    public function test_label_rename_preserves_card_mappings(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('L'));
        $stage = $this->makeStage($project, 'TODO');
        $label = $this->makeLabel($project, 'backend');
        $card = $this->makeCard($project, $stage);
        $card->labels()->attach($label->id, ['created_by' => 'owner_user']);

        $this->putJson('/api/kb/labels/' . $label->id, [
            'name' => 'frontend',
        ])->assertStatus(200);

        $this->assertTrue(KbCardLabel::where('kbc_id', $card->id)->where('kbl_id', $label->id)->exists());
    }

    public function test_unattached_label_delete_soft_deletes(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('L'));
        $label = $this->makeLabel($project, 'backend');

        $this->deleteJson('/api/kb/labels/' . $label->id)->assertStatus(200);

        $this->assertTrue(KbLabel::withTrashed()->findOrFail($label->id)->trashed());
    }

    public function test_attached_label_delete_returns_conflict_and_preserves_mapping(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('L'));
        $stage = $this->makeStage($project, 'TODO');
        $label = $this->makeLabel($project, 'backend');
        $card = $this->makeCard($project, $stage);
        $card->labels()->attach($label->id, ['created_by' => 'owner_user']);

        $this->deleteJson('/api/kb/labels/' . $label->id)
            ->assertStatus(409)
            ->assertJsonPath('errors.code', 'LABEL_IN_USE');

        $this->assertTrue(KbCardLabel::where('kbc_id', $card->id)->where('kbl_id', $label->id)->exists());
        $this->assertFalse(KbLabel::withTrashed()->findOrFail($label->id)->trashed());
    }

    public function test_cross_project_label_mutation_blocked(): void
    {
        $this->actingUser('owner_user');
        $projectA = $this->makeProject('owner_user', $this->uniqueCode('L'));
        $projectB = $this->makeProject('other_owner', $this->uniqueCode('M'));
        $labelB = $this->makeLabel($projectB, 'backend');

        $this->putJson('/api/kb/labels/' . $labelB->id, [
            'name' => 'nope',
        ])->assertStatus(403);

        $this->deleteJson('/api/kb/labels/' . $labelB->id)->assertStatus(403);

        $this->getJson('/api/kb/projects/' . $projectA->id . '/labels')->assertStatus(200);
    }

    public function test_blank_label_name_rejected(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('L'));

        $this->postJson('/api/kb/projects/' . $project->id . '/labels', [
            'name' => '   ',
        ])->assertStatus(422)
            ->assertJsonStructure(['errors' => ['name']]);
    }

    public function test_label_list_scoped_to_project(): void
    {
        $this->actingUser('owner_user');
        $projectA = $this->makeProject('owner_user', $this->uniqueCode('L'));
        $projectB = $this->makeProject('owner_user', $this->uniqueCode('M'));
        $this->makeLabel($projectA, 'alpha');
        $this->makeLabel($projectB, 'beta');

        $responseA = $this->getJson('/api/kb/projects/' . $projectA->id . '/labels')->assertStatus(200);
        $responseA->assertJsonCount(1, 'data');
        $responseA->assertJsonPath('data.0.name', 'alpha');

        $responseB = $this->getJson('/api/kb/projects/' . $projectB->id . '/labels')->assertStatus(200);
        $responseB->assertJsonCount(1, 'data');
        $responseB->assertJsonPath('data.0.name', 'beta');
    }
}
