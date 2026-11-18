<?php

namespace Tests\Feature\PROMASYS;

use App\Models\PROMASYS\KbActivity;
use App\Models\PROMASYS\KbProject;

class MemberRemovalActiveCardsTest extends PromasysApiTestCase
{
    public function test_member_with_no_assigned_cards_can_be_removed(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('M'));
        $this->addMember($project, 'member_user', 'member');

        $this->deleteJson($this->memberUrl($project, 'member_user'))
            ->assertStatus(200);

        $this->assertDatabaseMissing('kb_member_map', [
            'kbp_id' => $project->id,
            'kbm_username' => 'member_user',
        ], 'sqlsrv_kanban');
    }

    public function test_active_todo_card_blocks_member_removal(): void
    {
        [$project, $member, $card] = $this->memberWithAssignedCard('TODO', 'todo');

        $this->deleteJson($this->memberUrl($project, 'member_user'))
            ->assertStatus(409)
            ->assertJsonPath('errors.code', 'MEMBER_HAS_ACTIVE_CARDS')
            ->assertJsonPath('errors.count', 1)
            ->assertJsonPath('errors.cards.0.id', (int) $card->id);

        $this->assertMemberStillPresent($project, 'member_user');
        $this->assertSame('member_user', $card->refresh()->kbc_assignee);
    }

    public function test_active_doing_card_blocks_member_removal(): void
    {
        [$project] = $this->memberWithAssignedCard('DOING', 'doing');

        $this->deleteJson($this->memberUrl($project, 'member_user'))
            ->assertStatus(409)
            ->assertJsonPath('errors.code', 'MEMBER_HAS_ACTIVE_CARDS');
    }

    public function test_active_done_stage_card_still_blocks_member_removal(): void
    {
        [$project] = $this->memberWithAssignedCard('DONE', 'done');

        $this->deleteJson($this->memberUrl($project, 'member_user'))
            ->assertStatus(409)
            ->assertJsonPath('errors.code', 'MEMBER_HAS_ACTIVE_CARDS');
    }

    public function test_archived_card_does_not_block_member_removal(): void
    {
        [$project, , $card] = $this->memberWithAssignedCard('TODO', 'todo', [
            'kbc_status' => 'archived',
        ]);

        $this->deleteJson($this->memberUrl($project, 'member_user'))
            ->assertStatus(200);

        $this->assertMemberRemoved($project, 'member_user');
        $this->assertSame('member_user', $card->refresh()->kbc_assignee);
    }

    public function test_cancelled_card_does_not_block_member_removal(): void
    {
        [$project, , $card] = $this->memberWithAssignedCard('TODO', 'todo', [
            'kbc_status' => 'cancelled',
        ]);

        $this->deleteJson($this->memberUrl($project, 'member_user'))
            ->assertStatus(200);

        $this->assertMemberRemoved($project, 'member_user');
        $this->assertSame('member_user', $card->refresh()->kbc_assignee);
    }

    public function test_soft_deleted_card_does_not_block_member_removal(): void
    {
        [$project, , $card] = $this->memberWithAssignedCard('TODO', 'todo');
        $card->delete();

        $this->deleteJson($this->memberUrl($project, 'member_user'))
            ->assertStatus(200);

        $this->assertMemberRemoved($project, 'member_user');
        $this->assertSoftDeleted('kb_card_mstr', ['id' => $card->id], 'sqlsrv_kanban');
    }

    public function test_multiple_active_cards_return_authoritative_count_and_bounded_preview(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('M'));
        $this->addMember($project, 'member_user', 'member');
        $stage = $this->makeStage($project, 'DOING', ['kbs_type' => 'doing']);
        $cards = [];

        for ($i = 0; $i < 6; $i++) {
            $cards[] = $this->makeCard($project, $stage, [
                'kbc_title' => 'Assigned card ' . $i,
                'kbc_assignee' => 'member_user',
                'kbc_status' => 'active',
            ]);
        }

        $response = $this->deleteJson($this->memberUrl($project, 'member_user'))
            ->assertStatus(409)
            ->assertJsonPath('errors.code', 'MEMBER_HAS_ACTIVE_CARDS')
            ->assertJsonPath('errors.count', 6)
            ->assertJsonCount(5, 'errors.cards');

        $response->assertJsonPath('errors.cards.0.id', (int) $cards[0]->id);
        $response->assertJsonPath('errors.cards.0.code', $cards[0]->kbc_code);
        $response->assertJsonPath('errors.cards.0.title', $cards[0]->kbc_title);
        $response->assertJsonPath('errors.cards.0.stage.name', $stage->kbs_name);

        $this->assertMemberStillPresent($project, 'member_user');
    }

    public function test_blocked_removal_has_no_side_effects(): void
    {
        [$project, , $card] = $this->memberWithAssignedCard('DOING', 'doing');
        $version = (int) $card->kbc_version;
        $activityCount = KbActivity::where('kbc_id', $card->id)->count();

        $this->deleteJson($this->memberUrl($project, 'member_user'))
            ->assertStatus(409);

        $this->assertMemberStillPresent($project, 'member_user');
        $card->refresh();
        $this->assertSame('member_user', $card->kbc_assignee);
        $this->assertSame($version, (int) $card->kbc_version);
        $this->assertSame(
            $activityCount,
            KbActivity::where('kbc_id', $card->id)->count()
        );
    }

    public function test_member_assigned_in_another_project_does_not_block_removal(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('M'));
        $otherProject = $this->makeProject('other_owner', $this->uniqueCode('N'));
        $this->addMember($project, 'member_user', 'member');
        $otherStage = $this->makeStage($otherProject, 'DOING', ['kbs_type' => 'doing']);
        $otherCard = $this->makeCard($otherProject, $otherStage, [
            'kbc_assignee' => 'member_user',
            'kbc_status' => 'active',
        ]);

        $this->deleteJson($this->memberUrl($project, 'member_user'))
            ->assertStatus(200);

        $this->assertMemberRemoved($project, 'member_user');
        $this->assertSame('member_user', $otherCard->refresh()->kbc_assignee);
    }

    public function test_member_role_cannot_remove_members(): void
    {
        $this->actingUser('member_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('M'));
        $this->addMember($project, 'member_user', 'member');
        $this->addMember($project, 'viewer_user', 'viewer');

        $this->deleteJson($this->memberUrl($project, 'viewer_user'))
            ->assertStatus(403);

        $this->assertMemberStillPresent($project, 'viewer_user');
    }

    public function test_owner_removal_protection_remains(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('M'));

        $this->deleteJson($this->memberUrl($project, 'owner_user'))
            ->assertStatus(422)
            ->assertJsonPath('message', 'Project owner cannot be removed.');

        $this->assertMemberStillPresent($project, 'owner_user');
    }

    private function memberWithAssignedCard(
        string $stageCode,
        string $stageType,
        array $cardOverrides = []
    ): array {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('M'));
        $member = $this->addMember($project, 'member_user', 'member');
        $stage = $this->makeStage($project, $stageCode, ['kbs_type' => $stageType]);
        $card = $this->makeCard($project, $stage, array_merge([
            'kbc_assignee' => 'member_user',
            'kbc_status' => 'active',
        ], $cardOverrides));

        return [$project, $member, $card];
    }

    private function memberUrl(KbProject $project, string $username): string
    {
        return '/api/kb/projects/' . $project->id . '/members/' . $username;
    }

    private function assertMemberStillPresent(KbProject $project, string $username): void
    {
        $this->assertDatabaseHas('kb_member_map', [
            'kbp_id' => $project->id,
            'kbm_username' => $username,
        ], 'sqlsrv_kanban');
    }

    private function assertMemberRemoved(KbProject $project, string $username): void
    {
        $this->assertDatabaseMissing('kb_member_map', [
            'kbp_id' => $project->id,
            'kbm_username' => $username,
        ], 'sqlsrv_kanban');
    }
}
