<?php

namespace Tests\Feature\PROMASYS;

class CardHierarchyApiTest extends PromasysApiTestCase
{
    public function test_parent_can_create_child_and_progress_rolls_up(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('H'));
        $stage = $this->makeStage($project, 'TODO');
        $done = $this->makeStage($project, 'DONE', ['kbs_type' => 'done']);
        $parent = $this->makeCard($project, $stage, ['kbc_title' => 'Parent']);

        $first = $this->postJson($this->cardsUrl($project), [
            'stage_id' => $stage->id,
            'parent_id' => $parent->id,
            'title' => 'Child one',
            'progress' => 20,
        ])->assertStatus(200)
            ->assertJsonPath('data.parent_id', (int) $parent->id)
            ->json('data');

        $this->postJson($this->cardsUrl($project), [
            'stage_id' => $done->id,
            'parent_id' => $parent->id,
            'title' => 'Child two',
            'progress' => 100,
        ])->assertStatus(200)
            ->assertJsonPath('data.completed_at', fn ($value) => $value !== null);

        $detail = $this->getJson('/api/kb/cards/' . $parent->id)
            ->assertStatus(200)
            ->assertJsonCount(2, 'data.children')
            ->assertJsonPath('data.child_count', 2)
            ->assertJsonPath('data.completed_child_count', 1)
            ->assertJsonPath('data.progress', 60)
            ->json('data');

        $this->assertSame('Child one', $detail['children'][0]['title']);
        $this->assertSame(20, $detail['children'][0]['progress']);
        $this->assertSame(100, $detail['children'][1]['progress']);

        $this->putJson('/api/kb/cards/' . $first['id'], [
            'progress' => 80,
            'kbc_version' => $first['kbc_version'],
        ])->assertStatus(200)
            ->assertJsonPath('data.progress', 80)
            ->assertJsonPath('data.manual_progress', 80);

        $this->getJson('/api/kb/cards/' . $parent->id)
            ->assertStatus(200)
            ->assertJsonPath('data.progress', 90)
            ->assertJsonPath('data.completed_child_count', 1);
    }

    public function test_board_and_timeline_hide_child_cards_but_expose_parent_progress(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('H'));
        $stage = $this->makeStage($project, 'TODO', ['kbs_wip_limit' => 1]);
        $parent = $this->makeCard($project, $stage, ['kbc_title' => 'Parent']);

        $this->postJson($this->cardsUrl($project), [
            'stage_id' => $stage->id,
            'parent_id' => $parent->id,
            'title' => 'Child',
            'progress' => 40,
        ])->assertStatus(200);

        $board = $this->getJson('/api/kb/projects/' . $project->id . '/board')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data.cards')
            ->assertJsonPath('data.cards.0.title', 'Parent')
            ->assertJsonPath('data.cards.0.child_count', 1)
            ->assertJsonPath('data.cards.0.progress', 40)
            ->assertJsonPath('data.stages.0.wip_count', 1)
            ->json('data');

        $this->assertNotNull($board);

        $this->getJson('/api/kb/timeline')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data.cards')
            ->assertJsonPath('data.cards.0.title', 'Parent')
            ->assertJsonPath('data.cards.0.child_count', 1)
            ->assertJsonPath('data.cards.0.progress', 40);
    }

    public function test_child_parent_must_belong_to_same_project_and_be_top_level(): void
    {
        $this->actingUser('owner_user');
        $projectA = $this->makeProject('owner_user', $this->uniqueCode('H'));
        $projectB = $this->makeProject('owner_user', $this->uniqueCode('H'));
        $stageA = $this->makeStage($projectA, 'TODO');
        $stageB = $this->makeStage($projectB, 'TODO');
        $foreignParent = $this->makeCard($projectB, $stageB, ['kbc_title' => 'Foreign parent']);
        $parent = $this->makeCard($projectA, $stageA, ['kbc_title' => 'Parent']);

        $this->postJson($this->cardsUrl($projectA), [
            'stage_id' => $stageA->id,
            'parent_id' => $foreignParent->id,
            'title' => 'Invalid child',
        ])->assertStatus(422)
            ->assertJsonStructure(['errors' => ['parent_id']]);

        $child = $this->postJson($this->cardsUrl($projectA), [
            'stage_id' => $stageA->id,
            'parent_id' => $parent->id,
            'title' => 'Child',
        ])->assertStatus(200)->json('data');

        $this->postJson($this->cardsUrl($projectA), [
            'stage_id' => $stageA->id,
            'parent_id' => $child['id'],
            'title' => 'Nested child',
        ])->assertStatus(422)
            ->assertJsonStructure(['errors' => ['parent_id']]);
    }

    public function test_progress_is_validated_between_zero_and_one_hundred(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('H'));
        $stage = $this->makeStage($project, 'TODO');
        $card = $this->makeCard($project, $stage);

        $this->postJson($this->cardsUrl($project), [
            'stage_id' => $stage->id,
            'title' => 'Invalid progress child',
            'progress' => 101,
        ])->assertStatus(422)
            ->assertJsonStructure(['errors' => ['progress']]);

        $this->putJson('/api/kb/cards/' . $card->id, [
            'progress' => -1,
            'kbc_version' => $card->kbc_version,
        ])->assertStatus(422)
            ->assertJsonStructure(['errors' => ['progress']]);
    }

    protected function cardsUrl($project): string
    {
        return '/api/kb/projects/' . $project->id . '/cards';
    }
}
