<?php

namespace Tests\Feature\PROMASYS;

use App\Models\PROMASYS\KbComment;

class TimelineApiTest extends PromasysApiTestCase
{
    public function test_unauthenticated_returns_401(): void
    {
        $this->getJson('/api/kb/timeline')->assertStatus(401);
    }

    public function test_no_portal_access_returns_403(): void
    {
        $this->actingUser('owner_user');
        $this->permissions->hasAppAccess = false;

        $this->getJson('/api/kb/timeline')->assertStatus(403);
    }

    public function test_user_without_projects_receives_empty_timeline(): void
    {
        $this->actingUser('owner_user');

        $this->getJson('/api/kb/timeline')
            ->assertStatus(200)
            ->assertJsonCount(0, 'data.projects')
            ->assertJsonCount(0, 'data.stages')
            ->assertJsonCount(0, 'data.cards')
            ->assertJsonCount(0, 'data.members')
            ->assertJsonCount(0, 'data.labels');
    }

    public function test_timeline_only_returns_accessible_active_cards(): void
    {
        $this->actingUser('owner_user');
        $projectA = $this->makeProject('owner_user', $this->uniqueCode('T'));
        $projectB = $this->makeProject('other_owner', $this->uniqueCode('T'));
        $stageA = $this->makeStage($projectA, 'TODO');
        $stageB = $this->makeStage($projectB, 'TODO');
        $inactiveStage = $this->makeStage($projectA, 'OLD', ['kbs_is_active' => false]);

        $active = $this->makeCard($projectA, $stageA, ['kbc_title' => 'Active']);
        $this->makeCard($projectB, $stageB, ['kbc_title' => 'Foreign']);
        $this->makeCard($projectA, $stageA, ['kbc_title' => 'Archived', 'kbc_status' => 'archived']);
        $this->makeCard($projectA, $stageA, ['kbc_title' => 'Cancelled', 'kbc_status' => 'cancelled']);
        $deleted = $this->makeCard($projectA, $stageA, ['kbc_title' => 'Deleted']);
        $deleted->delete();
        $this->makeCard($projectA, $inactiveStage, ['kbc_title' => 'Inactive stage']);

        $response = $this->getJson('/api/kb/timeline')->assertStatus(200);

        $response->assertJsonCount(1, 'data.projects');
        $response->assertJsonCount(1, 'data.stages');
        $response->assertJsonCount(1, 'data.cards');
        $response->assertJsonPath('data.projects.0.code', $projectA->kbp_code);
        $response->assertJsonPath('data.cards.0.title', 'Active');
        $response->assertJsonPath('data.cards.0.code', $active->kbc_code);
        $response->assertJsonPath('data.cards.0.project_id', (int) $projectA->id);
        $response->assertJsonMissing(['title' => 'Foreign']);
        $response->assertJsonMissing(['title' => 'Archived']);
        $response->assertJsonMissing(['title' => 'Cancelled']);
        $response->assertJsonMissing(['title' => 'Deleted']);
        $response->assertJsonMissing(['title' => 'Inactive stage']);
    }

    public function test_timeline_includes_project_card_stage_member_and_label_data(): void
    {
        $this->actingUser('owner_user');
        $this->users->names['member_user'] = 'Member User';

        $projectA = $this->makeProject('owner_user', $this->uniqueCode('T'));
        $projectB = $this->makeProject('owner_user', $this->uniqueCode('T'));
        $this->addMember($projectA, 'member_user', 'member');

        $stageA = $this->makeStage($projectA, 'MILESTONE', [
            'kbs_order' => 2,
            'kbs_type' => 'done',
            'kbs_color' => '#00AA00',
        ]);
        $stageB = $this->makeStage($projectB, 'TODO');

        $card = $this->makeCard($projectA, $stageA, [
            'kbc_title' => 'Timeline card',
            'kbc_start_date' => '2026-11-01 00:00:00',
            'kbc_due_date' => '2026-11-10 00:00:00',
            'kbc_completed_at' => '2026-11-09 12:00:00',
            'kbc_priority' => 'high',
            'kbc_type' => 'bug',
            'kbc_assignee' => 'member_user',
        ]);
        $this->makeCard($projectB, $stageB, ['kbc_title' => 'Second project card']);

        $label = $this->makeLabel($projectA, 'Release', ['kbl_color' => '#123456']);
        $card->labels()->attach($label->id, ['created_by' => 'owner_user']);

        KbComment::create([
            'kbc_id' => $card->id,
            'kbp_id' => $projectA->id,
            'kbc_comment_author' => 'member_user',
            'kbc_comment_body' => 'Timeline comment',
        ]);

        $response = $this->getJson('/api/kb/timeline')->assertStatus(200);

        $response->assertJsonCount(2, 'data.projects');
        $response->assertJsonCount(2, 'data.stages');
        $response->assertJsonCount(2, 'data.cards');
        $response->assertJsonCount(2, 'data.members');
        $response->assertJsonCount(1, 'data.labels');

        $timelineCard = collect($response->json('data.cards'))
            ->firstWhere('code', $card->kbc_code);

        $this->assertSame('Timeline card', $timelineCard['title']);
        $this->assertSame($projectA->kbp_code, $timelineCard['project_code']);
        $this->assertSame($projectA->kbp_name, $timelineCard['project_name']);
        $this->assertSame((int) $stageA->id, $timelineCard['stage_id']);
        $this->assertSame('2026-11-01 00:00:00', $timelineCard['start_date']);
        $this->assertSame('2026-11-10 00:00:00', $timelineCard['due_date']);
        $this->assertSame('2026-11-09 12:00:00', $timelineCard['completed_at']);
        $this->assertSame('high', $timelineCard['priority']);
        $this->assertSame('bug', $timelineCard['type']);
        $this->assertSame(1, $timelineCard['comment_count']);
        $this->assertSame('Release', $timelineCard['labels'][0]['name']);
        $this->assertSame('#123456', $timelineCard['labels'][0]['color']);

        $timelineStage = collect($response->json('data.stages'))
            ->firstWhere('id', (int) $stageA->id);

        $this->assertSame((int) $projectA->id, $timelineStage['project_id']);
        $this->assertSame('done', $timelineStage['type']);
        $this->assertSame('#00AA00', $timelineStage['color']);
        $response->assertJsonPath('data.labels.0.project_id', (int) $projectA->id);
        $response->assertJsonFragment([
            'username' => 'member_user',
            'display_name' => 'Member User',
        ]);
    }
}
