<?php

namespace Tests\Feature\PROMASYS;

use App\Models\PROMASYS\KbComment;
use Illuminate\Support\Facades\DB;

class BoardApiTest extends PromasysApiTestCase
{
    public function test_unauthenticated_returns_401(): void
    {
        $project = $this->makeProject('owner_user', $this->uniqueCode('B'));

        $this->getJson($this->boardUrl($project))->assertStatus(401);
    }

    public function test_no_portal_access_returns_403(): void
    {
        $this->actingUser('owner_user');
        $this->permissions->hasAppAccess = false;
        $project = $this->makeProject('owner_user', $this->uniqueCode('B'));

        $this->getJson($this->boardUrl($project))->assertStatus(403);
    }

    public function test_non_member_returns_403(): void
    {
        $this->actingUser('stranger_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('B'));

        $this->getJson($this->boardUrl($project))->assertStatus(403);
    }

    public function test_viewer_can_read_board_with_viewer_permissions(): void
    {
        $this->actingUser('viewer_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('B'));
        $this->addMember($project, 'viewer_user', 'viewer');
        $stage = $this->makeStage($project, 'TODO');
        $this->makeCard($project, $stage);

        $this->getJson($this->boardUrl($project))
            ->assertStatus(200)
            ->assertJsonPath('data.project.role', 'viewer')
            ->assertJsonPath('data.permissions.can_view', true)
            ->assertJsonPath('data.permissions.can_create_card', false)
            ->assertJsonPath('data.permissions.can_edit_card', false)
            ->assertJsonPath('data.permissions.can_move_card', false)
            ->assertJsonPath('data.permissions.can_comment', false)
            ->assertJsonPath('data.permissions.can_manage_stages', false)
            ->assertJsonPath('data.permissions.can_manage_labels', false)
            ->assertJsonPath('data.permissions.can_manage_members', false)
            ->assertJsonPath('data.permissions.can_manage_project', false);
    }

    public function test_member_can_read_board_with_member_permissions(): void
    {
        $this->actingUser('member_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('B'));
        $this->addMember($project, 'member_user', 'member');
        $this->makeStage($project, 'TODO');

        $this->getJson($this->boardUrl($project))
            ->assertStatus(200)
            ->assertJsonPath('data.project.role', 'member')
            ->assertJsonPath('data.permissions.can_create_card', true)
            ->assertJsonPath('data.permissions.can_edit_card', true)
            ->assertJsonPath('data.permissions.can_move_card', true)
            ->assertJsonPath('data.permissions.can_comment', true)
            ->assertJsonPath('data.permissions.can_manage_stages', false)
            ->assertJsonPath('data.permissions.can_manage_labels', false)
            ->assertJsonPath('data.permissions.can_manage_members', false)
            ->assertJsonPath('data.permissions.can_manage_project', false);
    }

    public function test_admin_can_read_board_with_admin_permissions(): void
    {
        $this->actingUser('admin_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('B'));
        $this->addMember($project, 'admin_user', 'admin');
        $this->makeStage($project, 'TODO');

        $this->getJson($this->boardUrl($project))
            ->assertStatus(200)
            ->assertJsonPath('data.project.role', 'admin')
            ->assertJsonPath('data.permissions.can_manage_stages', true)
            ->assertJsonPath('data.permissions.can_manage_labels', true)
            ->assertJsonPath('data.permissions.can_manage_members', true)
            ->assertJsonPath('data.permissions.can_manage_project', false);
    }

    public function test_owner_can_read_board_with_owner_permissions(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('B'));
        $this->makeStage($project, 'TODO');

        $this->getJson($this->boardUrl($project))
            ->assertStatus(200)
            ->assertJsonPath('data.project.role', 'owner')
            ->assertJsonPath('data.permissions.can_manage_stages', true)
            ->assertJsonPath('data.permissions.can_manage_labels', true)
            ->assertJsonPath('data.permissions.can_manage_members', true)
            ->assertJsonPath('data.permissions.can_manage_project', true);
    }

    public function test_project_isolation_and_foreign_label_filter(): void
    {
        $this->actingUser('owner_user');
        $projectA = $this->makeProject('owner_user', $this->uniqueCode('B'));
        $projectB = $this->makeProject('other_owner', $this->uniqueCode('C'));
        $stageA = $this->makeStage($projectA, 'A_STAGE');
        $stageB = $this->makeStage($projectB, 'B_STAGE');
        $cardA = $this->makeCard($projectA, $stageA);
        $cardB = $this->makeCard($projectB, $stageB);
        $labelA = $this->makeLabel($projectA, 'label-a');
        $labelB = $this->makeLabel($projectB, 'label-b');

        $response = $this->getJson($this->boardUrl($projectA))->assertStatus(200);

        $response->assertJsonCount(1, 'data.cards');
        $response->assertJsonCount(1, 'data.stages');
        $response->assertJsonCount(1, 'data.labels');
        $response->assertJsonCount(1, 'data.members');
        $response->assertJsonPath('data.cards.0.code', $cardA->kbc_code);
        $response->assertJsonPath('data.stages.0.code', 'A_STAGE');
        $response->assertJsonPath('data.labels.0.name', 'label-a');
        $response->assertJsonPath('data.members.0.username', 'owner_user');
        $response->assertJsonMissing(['code' => $cardB->kbc_code]);
        $response->assertJsonMissing(['code' => 'B_STAGE']);
        $response->assertJsonMissing(['name' => 'label-b']);
        $response->assertJsonMissing(['username' => 'other_owner']);

        $this->getJson($this->boardUrl($projectA, ['label_id' => $labelB->id]))
            ->assertStatus(422)
            ->assertJsonStructure(['errors' => ['label_id']]);
    }

    public function test_stages_active_ordered_and_wip_metadata(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('B'));
        $first = $this->makeStage($project, 'FIRST', ['kbs_order' => 1, 'kbs_type' => 'todo', 'kbs_wip_limit' => 5]);
        $second = $this->makeStage($project, 'SECOND', ['kbs_order' => 2, 'kbs_type' => 'doing', 'kbs_wip_limit' => null]);
        $inactive = $this->makeStage($project, 'INACTIVE', ['kbs_order' => 3]);
        $inactive->kbs_is_active = false;
        $inactive->save();

        $this->makeCard($project, $first, ['kbc_rank' => '000000001000']);
        $this->makeCard($project, $first, ['kbc_rank' => '000000002000']);
        $this->makeCard($project, $first, ['kbc_rank' => '000000003000']);
        $this->makeCard($project, $first, ['kbc_rank' => '000000004000', 'kbc_status' => 'archived']);
        $this->makeCard($project, $first, ['kbc_rank' => '000000005000', 'kbc_status' => 'cancelled']);
        $this->makeCard($project, $second, ['kbc_rank' => '000000001000']);

        $response = $this->getJson($this->boardUrl($project))->assertStatus(200);

        $response->assertJsonCount(2, 'data.stages');
        $response->assertJsonPath('data.stages.0.code', 'FIRST');
        $response->assertJsonPath('data.stages.0.type', 'todo');
        $response->assertJsonPath('data.stages.0.wip_limit', 5);
        $response->assertJsonPath('data.stages.0.wip_count', 3);
        $response->assertJsonPath('data.stages.1.code', 'SECOND');
        $response->assertJsonPath('data.stages.1.type', 'doing');
        $response->assertJsonPath('data.stages.1.wip_limit', null);
        $response->assertJsonPath('data.stages.1.wip_count', 1);
        $response->assertJsonMissing(['code' => 'INACTIVE']);
        $response->assertJsonCount(4, 'data.cards');
    }

    public function test_wip_count_remains_unfiltered(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('B'));
        $stage = $this->makeStage($project, 'TODO', ['kbs_wip_limit' => 5]);
        $this->makeCard($project, $stage, ['kbc_rank' => '000000001000', 'kbc_assignee' => 'deny']);
        $this->makeCard($project, $stage, ['kbc_rank' => '000000002000', 'kbc_assignee' => 'other']);
        $this->makeCard($project, $stage, ['kbc_rank' => '000000003000', 'kbc_assignee' => 'other']);
        $this->makeCard($project, $stage, ['kbc_rank' => '000000004000', 'kbc_status' => 'archived']);
        $this->makeCard($project, $stage, ['kbc_rank' => '000000005000', 'kbc_status' => 'cancelled']);

        $this->getJson($this->boardUrl($project, ['assignee' => 'deny']))
            ->assertStatus(200)
            ->assertJsonCount(1, 'data.cards')
            ->assertJsonPath('data.stages.0.wip_count', 3);
    }

    public function test_cards_default_active_and_include_archived(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('B'));
        $stage = $this->makeStage($project, 'TODO');
        $active = $this->makeCard($project, $stage, ['kbc_rank' => '000000001000', 'kbc_title' => 'Active']);
        $this->makeCard($project, $stage, ['kbc_rank' => '000000002000', 'kbc_title' => 'Archived', 'kbc_status' => 'archived']);
        $this->makeCard($project, $stage, ['kbc_rank' => '000000003000', 'kbc_title' => 'Cancelled', 'kbc_status' => 'cancelled']);
        $deleted = $this->makeCard($project, $stage, ['kbc_rank' => '000000004000', 'kbc_title' => 'Deleted']);
        $deleted->delete();

        $default = $this->getJson($this->boardUrl($project))->assertStatus(200);
        $default->assertJsonCount(1, 'data.cards');
        $default->assertJsonPath('data.cards.0.title', 'Active');

        $withArchived = $this->getJson($this->boardUrl($project, ['include_archived' => 1]))->assertStatus(200);
        $withArchived->assertJsonCount(2, 'data.cards');
        $withArchived->assertJsonMissing(['title' => 'Cancelled']);
        $withArchived->assertJsonMissing(['title' => 'Deleted']);
    }

    public function test_cards_ordered_by_stage_then_rank(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('B'));
        $first = $this->makeStage($project, 'FIRST', ['kbs_order' => 1]);
        $second = $this->makeStage($project, 'SECOND', ['kbs_order' => 2]);
        $this->makeCard($project, $first, ['kbc_rank' => '000000001000', 'kbc_title' => 'A']);
        $this->makeCard($project, $first, ['kbc_rank' => '000000002000', 'kbc_title' => 'B']);
        $this->makeCard($project, $second, ['kbc_rank' => '000000001000', 'kbc_title' => 'C']);
        $this->makeCard($project, $second, ['kbc_rank' => '000000002000', 'kbc_title' => 'D']);

        $response = $this->getJson($this->boardUrl($project))->assertStatus(200);

        $this->assertSame(
            ['A', 'B', 'C', 'D'],
            array_column($response->json('data.cards'), 'title')
        );
    }

    public function test_card_labels_and_comment_count(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('B'));
        $stage = $this->makeStage($project, 'TODO');
        $label = $this->makeLabel($project, 'backend');
        $card = $this->makeCard($project, $stage);
        $card->labels()->attach($label->id, ['created_by' => 'owner_user']);
        KbComment::create([
            'kbc_id' => $card->id,
            'kbp_id' => $project->id,
            'kbc_comment_author' => 'owner_user',
            'kbc_comment_body' => 'First comment',
        ]);
        KbComment::create([
            'kbc_id' => $card->id,
            'kbp_id' => $project->id,
            'kbc_comment_author' => 'owner_user',
            'kbc_comment_body' => 'Second comment',
        ]);

        $response = $this->getJson($this->boardUrl($project))->assertStatus(200);
        $row = collect($response->json('data.cards'))->firstWhere('id', (int) $card->id);

        $this->assertSame('backend', $row['labels'][0]['name']);
        $this->assertSame(2, $row['comment_count']);
        $this->assertSame(0, $row['link_count']);
    }

    public function test_filters_apply_and_combine(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('B'));
        $stage = $this->makeStage($project, 'TODO');
        $labelA = $this->makeLabel($project, 'alpha');
        $labelB = $this->makeLabel($project, 'beta');
        $c1 = $this->makeCard($project, $stage, [
            'kbc_rank' => '000000001000',
            'kbc_title' => 'C1',
            'kbc_assignee' => 'deny',
            'kbc_priority' => 'high',
            'kbc_type' => 'bug',
        ]);
        $c2 = $this->makeCard($project, $stage, [
            'kbc_rank' => '000000002000',
            'kbc_title' => 'C2',
            'kbc_assignee' => 'deny',
            'kbc_priority' => 'low',
            'kbc_type' => 'task',
        ]);
        $c3 = $this->makeCard($project, $stage, [
            'kbc_rank' => '000000003000',
            'kbc_title' => 'C3',
            'kbc_assignee' => 'other',
            'kbc_priority' => 'high',
            'kbc_type' => 'task',
        ]);
        $c1->labels()->attach($labelA->id, ['created_by' => 'owner_user']);
        $c2->labels()->attach($labelB->id, ['created_by' => 'owner_user']);
        $c3->labels()->attach($labelA->id, ['created_by' => 'owner_user']);

        $this->assertSame(['C1', 'C2'], $this->titles($this->getJson($this->boardUrl($project, ['assignee' => 'deny']))));
        $this->assertSame(['C1', 'C3'], $this->titles($this->getJson($this->boardUrl($project, ['label_id' => $labelA->id]))));
        $this->assertSame(['C1', 'C3'], $this->titles($this->getJson($this->boardUrl($project, ['priority' => 'high']))));
        $this->assertSame(['C1'], $this->titles($this->getJson($this->boardUrl($project, ['type' => 'bug']))));

        $combined = $this->getJson($this->boardUrl($project, [
            'assignee' => 'deny',
            'label_id' => $labelA->id,
            'priority' => 'high',
        ]))->assertStatus(200);
        $this->assertSame(['C1'], array_column($combined->json('data.cards'), 'title'));
        $combined->assertJsonPath('data.stages.0.wip_count', 3);

        $projectB = $this->makeProject('other_owner', $this->uniqueCode('C'));
        $foreignLabel = $this->makeLabel($projectB, 'foreign');

        $this->getJson($this->boardUrl($project, ['label_id' => $foreignLabel->id]))
            ->assertStatus(422)
            ->assertJsonStructure(['errors' => ['label_id']]);

        $this->getJson($this->boardUrl($project, ['priority' => 'invalid']))
            ->assertStatus(422)
            ->assertJsonStructure(['errors' => ['priority']]);

        $this->getJson($this->boardUrl($project, ['type' => 'invalid']))
            ->assertStatus(422)
            ->assertJsonStructure(['errors' => ['type']]);

        $this->getJson($this->boardUrl($project, ['include_archived' => 'not-a-bool']))
            ->assertStatus(422)
            ->assertJsonStructure(['errors' => ['include_archived']]);
    }

    public function test_members_and_display_name_batch(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('B'));
        $this->addMember($project, 'member_user', 'member');
        $this->addMember($project, 'viewer_user', 'viewer');
        $this->users->names = [
            'owner_user' => 'Owner Name',
            'member_user' => 'Member Name',
        ];

        $response = $this->getJson($this->boardUrl($project))->assertStatus(200);
        $members = collect($response->json('data.members'));

        $this->assertCount(3, $members);
        $this->assertSame('owner', $members->firstWhere('username', 'owner_user')['role']);
        $this->assertSame('Owner Name', $members->firstWhere('username', 'owner_user')['display_name']);
        $this->assertSame('member', $members->firstWhere('username', 'member_user')['role']);
        $this->assertSame('Member Name', $members->firstWhere('username', 'member_user')['display_name']);
        $this->assertSame('viewer', $members->firstWhere('username', 'viewer_user')['role']);
        $this->assertSame('viewer_user', $members->firstWhere('username', 'viewer_user')['display_name']);
        $this->assertSame(1, $this->users->displayNameCalls);
    }

    public function test_labels_returned_active_only(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('B'));
        $this->makeLabel($project, 'active-label');
        $deleted = $this->makeLabel($project, 'deleted-label');
        $deleted->delete();

        $response = $this->getJson($this->boardUrl($project))->assertStatus(200);

        $response->assertJsonCount(1, 'data.labels');
        $response->assertJsonPath('data.labels.0.name', 'active-label');
        $response->assertJsonMissing(['name' => 'deleted-label']);
    }

    public function test_small_board_query_count(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('B'));
        $stage = $this->makeStage($project, 'TODO');
        $this->makeCard($project, $stage);
        $count = 0;

        DB::connection('sqlsrv_kanban')->listen(function () use (&$count) {
            $count++;
        });

        $this->getJson($this->boardUrl($project))->assertStatus(200);

        fwrite(STDERR, "BOARD_QUERY_COUNT_SMALL={$count}\n");
        $this->assertLessThanOrEqual(12, $count);
    }

    public function test_representative_100_card_board_query_count(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('B'));
        $stages = [];

        for ($i = 0; $i < 5; $i++) {
            $stages[] = $this->makeStage($project, 'S' . $i, ['kbs_order' => $i + 1]);
        }

        $cards = [];

        for ($i = 0; $i < 100; $i++) {
            $cards[] = $this->makeCard($project, $stages[$i % 5], [
                'kbc_rank' => str_pad((string) (($i + 1) * 1000), 12, '0', STR_PAD_LEFT),
                'kbc_title' => 'Bulk ' . $i,
            ]);
        }

        $label = $this->makeLabel($project, 'bulk');

        foreach (array_slice($cards, 0, 20) as $card) {
            $card->labels()->attach($label->id, ['created_by' => 'owner_user']);
        }

        for ($i = 0; $i < 20; $i++) {
            KbComment::create([
                'kbc_id' => $cards[$i]->id,
                'kbp_id' => $project->id,
                'kbc_comment_author' => 'owner_user',
                'kbc_comment_body' => 'Bulk comment ' . $i,
            ]);
        }

        $this->addMember($project, 'member_user', 'member');
        $this->addMember($project, 'viewer_user', 'viewer');
        $count = 0;

        DB::connection('sqlsrv_kanban')->listen(function () use (&$count) {
            $count++;
        });

        $response = $this->getJson($this->boardUrl($project))->assertStatus(200);

        $response->assertJsonCount(100, 'data.cards');
        fwrite(STDERR, "BOARD_QUERY_COUNT_100={$count}\n");
        $this->assertLessThanOrEqual(20, $count);
        $this->assertSame(1, $this->users->displayNameCalls);
    }

    private function boardUrl($project, array $query = []): string
    {
        $url = '/api/kb/projects/' . $project->id . '/board';

        return $query === [] ? $url : $url . '?' . http_build_query($query);
    }

    private function titles($response): array
    {
        $response->assertStatus(200);

        return array_column($response->json('data.cards'), 'title');
    }
}
