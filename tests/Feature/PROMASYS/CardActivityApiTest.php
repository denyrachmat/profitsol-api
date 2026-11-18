<?php

namespace Tests\Feature\PROMASYS;

use App\Models\PROMASYS\KbActivity;
use App\Models\PROMASYS\KbCard;
use App\Models\PROMASYS\KbProject;
use Illuminate\Support\Facades\DB;

class CardActivityApiTest extends PromasysApiTestCase
{
    public function test_unauthenticated_returns_401(): void
    {
        $project = $this->makeProject('owner_user', $this->uniqueCode('A'));
        $stage = $this->makeStage($project, 'TODO');
        $card = $this->makeCard($project, $stage);

        $this->getJson($this->activityUrl($card))->assertStatus(401);
    }

    public function test_no_portal_access_returns_403(): void
    {
        $this->actingUser('owner_user');
        $this->permissions->hasAppAccess = false;
        $project = $this->makeProject('owner_user', $this->uniqueCode('A'));
        $stage = $this->makeStage($project, 'TODO');
        $card = $this->makeCard($project, $stage);

        $this->getJson($this->activityUrl($card))->assertStatus(403);
    }

    public function test_non_member_returns_403(): void
    {
        $this->actingUser('stranger_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('A'));
        $stage = $this->makeStage($project, 'TODO');
        $card = $this->makeCard($project, $stage);

        $this->getJson($this->activityUrl($card))->assertStatus(403);
    }

    public function test_viewer_member_admin_and_owner_can_read_activity(): void
    {
        $project = $this->makeProject('owner_user', $this->uniqueCode('A'));
        $this->addMember($project, 'viewer_user', 'viewer');
        $this->addMember($project, 'member_user', 'member');
        $this->addMember($project, 'admin_user', 'admin');
        $stage = $this->makeStage($project, 'TODO');
        $card = $this->makeCard($project, $stage);
        $this->makeActivity($project, $card, ['kba_action' => 'card_created']);

        foreach (['viewer_user', 'member_user', 'admin_user', 'owner_user'] as $username) {
            $this->actingUser($username);
            $this->getJson($this->activityUrl($card))->assertStatus(200);
        }
    }

    public function test_activity_is_scoped_to_the_requested_card(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('A'));
        $stage = $this->makeStage($project, 'TODO');
        $cardA = $this->makeCard($project, $stage, ['kbc_title' => 'A']);
        $cardB = $this->makeCard($project, $stage, ['kbc_title' => 'B']);
        $activityA = $this->makeActivity($project, $cardA, ['kba_action' => 'card_created']);
        $activityB = $this->makeActivity($project, $cardB, ['kba_action' => 'card_updated']);

        $responseA = $this->getJson($this->activityUrl($cardA))->assertStatus(200);
        $responseA->assertJsonCount(1, 'data.data');
        $responseA->assertJsonPath('data.data.0.id', (int) $activityA->id);
        $responseA->assertJsonPath('data.data.0.action', 'card_created');

        $responseB = $this->getJson($this->activityUrl($cardB))->assertStatus(200);
        $responseB->assertJsonCount(1, 'data.data');
        $responseB->assertJsonPath('data.data.0.id', (int) $activityB->id);
        $responseB->assertJsonPath('data.data.0.action', 'card_updated');
    }

    public function test_foreign_project_activity_is_not_leaked(): void
    {
        $this->actingUser('owner_user');
        $projectA = $this->makeProject('owner_user', $this->uniqueCode('A'));
        $projectB = $this->makeProject('other_owner', $this->uniqueCode('B'));
        $stageA = $this->makeStage($projectA, 'TODO');
        $stageB = $this->makeStage($projectB, 'TODO');
        $cardA = $this->makeCard($projectA, $stageA);
        $cardB = $this->makeCard($projectB, $stageB);
        $this->makeActivity($projectA, $cardA, ['kba_action' => 'card_created']);
        $this->makeActivity($projectB, $cardB, ['kba_action' => 'card_updated']);

        $this->getJson($this->activityUrl($cardB))->assertStatus(403);

        $response = $this->getJson($this->activityUrl($cardA))->assertStatus(200);
        $response->assertJsonCount(1, 'data.data');
        $response->assertJsonPath('data.data.0.action', 'card_created');
    }

    public function test_activity_is_newest_first_with_id_tiebreaker(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('A'));
        $stage = $this->makeStage($project, 'TODO');
        $card = $this->makeCard($project, $stage);
        $old = $this->makeActivity($project, $card, [
            'kba_action' => 'card_created',
            'created_at' => '2026-11-10 10:00:00',
        ]);
        $sameTimeFirst = $this->makeActivity($project, $card, [
            'kba_action' => 'card_updated',
            'created_at' => '2026-11-10 11:00:00',
        ]);
        $sameTimeSecond = $this->makeActivity($project, $card, [
            'kba_action' => 'card_moved',
            'created_at' => '2026-11-10 11:00:00',
        ]);

        $response = $this->getJson($this->activityUrl($card))->assertStatus(200);

        $response->assertJsonPath('data.data.0.id', (int) $sameTimeSecond->id);
        $response->assertJsonPath('data.data.1.id', (int) $sameTimeFirst->id);
        $response->assertJsonPath('data.data.2.id', (int) $old->id);
    }

    public function test_pagination_defaults_and_custom_page_size(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('A'));
        $stage = $this->makeStage($project, 'TODO');
        $card = $this->makeCard($project, $stage);

        for ($i = 0; $i < 25; $i++) {
            $this->makeActivity($project, $card, ['kba_action' => 'card_updated']);
        }

        $default = $this->getJson($this->activityUrl($card))->assertStatus(200);
        $default->assertJsonCount(20, 'data.data');
        $default->assertJsonPath('data.pagination.current_page', 1);
        $default->assertJsonPath('data.pagination.last_page', 2);
        $default->assertJsonPath('data.pagination.per_page', 20);
        $default->assertJsonPath('data.pagination.total', 25);
        $default->assertJsonPath('data.pagination.from', 1);
        $default->assertJsonPath('data.pagination.to', 20);

        $custom = $this->getJson($this->activityUrl($card) . '?page=2&per_page=5')->assertStatus(200);
        $custom->assertJsonCount(5, 'data.data');
        $custom->assertJsonPath('data.pagination.current_page', 2);
        $custom->assertJsonPath('data.pagination.per_page', 5);
        $custom->assertJsonPath('data.pagination.total', 25);

        $max = $this->getJson($this->activityUrl($card) . '?per_page=100')->assertStatus(200);
        $max->assertJsonCount(25, 'data.data');
        $max->assertJsonPath('data.pagination.per_page', 100);
    }

    public function test_invalid_pagination_is_rejected(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('A'));
        $stage = $this->makeStage($project, 'TODO');
        $card = $this->makeCard($project, $stage);
        $url = $this->activityUrl($card);

        foreach ([
            ['page' => 0],
            ['page' => 'abc'],
            ['per_page' => 0],
            ['per_page' => 101],
            ['per_page' => 'abc'],
        ] as $query) {
            $this->getJson($url . '?' . http_build_query($query))->assertStatus(422);
        }
    }

    public function test_activity_item_returns_structured_snapshots_and_actor(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('A'));
        $stage = $this->makeStage($project, 'TODO');
        $card = $this->makeCard($project, $stage);

        $activity = $this->makeActivity($project, $card, [
            'kba_actor_username' => 'owner_user',
            'kba_actor_type' => 'user',
            'kba_action' => 'card_moved',
            'kba_field' => 'stage',
            'kba_before' => [
                'stage' => [
                    'id' => (int) $stage->id,
                    'code' => 'TODO',
                    'name' => 'Todo',
                    'type' => 'todo',
                ],
                'rank' => '000000001000',
            ],
            'kba_after' => [
                'stage' => [
                    'id' => (int) $stage->id,
                    'code' => 'DOING',
                    'name' => 'Doing',
                    'type' => 'doing',
                ],
                'rank' => '000000002000',
            ],
            'kba_meta' => [
                'from_stage' => ['id' => (int) $stage->id, 'name' => 'Todo'],
                'to_stage' => ['id' => (int) $stage->id, 'name' => 'Doing'],
            ],
        ]);

        $response = $this->getJson($this->activityUrl($card))->assertStatus(200);

        $response->assertJsonPath('data.data.0.id', (int) $activity->id);
        $response->assertJsonPath('data.data.0.action', 'card_moved');
        $response->assertJsonPath('data.data.0.actor.username', 'owner_user');
        $response->assertJsonPath('data.data.0.actor.type', 'user');
        $response->assertJsonPath('data.data.0.field', 'stage');
        $response->assertJsonPath('data.data.0.before.stage.name', 'Todo');
        $response->assertJsonPath('data.data.0.after.stage.name', 'Doing');
        $response->assertJsonPath('data.data.0.after.rank', '000000002000');
        $response->assertJsonPath('data.data.0.meta.to_stage.name', 'Doing');
        $this->assertNotNull($response->json('data.data.0.created_at'));
    }

    public function test_null_snapshots_and_system_actor_are_representable(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('A'));
        $stage = $this->makeStage($project, 'TODO');
        $card = $this->makeCard($project, $stage);
        $this->makeActivity($project, $card, [
            'kba_actor_username' => 'SYSTEM',
            'kba_actor_type' => 'system',
            'kba_action' => 'card_created',
            'kba_before' => null,
            'kba_after' => null,
            'kba_meta' => null,
        ]);

        $response = $this->getJson($this->activityUrl($card))->assertStatus(200);

        $response->assertJsonPath('data.data.0.actor.username', 'SYSTEM');
        $response->assertJsonPath('data.data.0.actor.type', 'system');
        $response->assertJsonPath('data.data.0.before', null);
        $response->assertJsonPath('data.data.0.after', null);
        $response->assertJsonPath('data.data.0.meta', null);
    }

    public function test_historical_stage_and_label_snapshots_are_not_rewritten(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('A'));
        $stage = $this->makeStage($project, 'REVIEW', ['kbs_name' => 'Review']);
        $label = $this->makeLabel($project, 'backend');
        $card = $this->makeCard($project, $stage);

        $this->makeActivity($project, $card, [
            'kba_action' => 'label_added',
            'kba_meta' => [
                'stage' => ['id' => (int) $stage->id, 'name' => 'Review'],
                'label' => ['id' => (int) $label->id, 'name' => 'backend'],
            ],
            'kba_after' => ['label' => ['id' => (int) $label->id, 'name' => 'backend']],
        ]);

        $stage->update(['kbs_name' => 'QA']);
        $label->update(['kbl_name' => 'server']);

        $response = $this->getJson($this->activityUrl($card))->assertStatus(200);

        $response->assertJsonPath('data.data.0.meta.stage.name', 'Review');
        $response->assertJsonPath('data.data.0.meta.label.name', 'backend');
        $response->assertJsonPath('data.data.0.after.label.name', 'backend');
    }

    public function test_activity_page_queries_are_bounded_and_do_not_resolve_actor_names(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('A'));
        $stage = $this->makeStage($project, 'TODO');
        $card = $this->makeCard($project, $stage);

        for ($i = 0; $i < 25; $i++) {
            $this->makeActivity($project, $card, ['kba_action' => 'card_updated']);
        }

        $queryCount = 0;
        DB::connection('sqlsrv_kanban')->listen(function () use (&$queryCount) {
            $queryCount++;
        });

        $this->getJson($this->activityUrl($card))->assertStatus(200);

        $this->assertLessThanOrEqual(8, $queryCount);
        $this->assertSame(0, $this->users->displayNameCalls);
    }

    private function activityUrl(KbCard $card): string
    {
        return '/api/kb/cards/' . $card->id . '/activity';
    }

    private function makeActivity(KbProject $project, KbCard $card, array $overrides = []): KbActivity
    {
        $createdAt = $overrides['created_at'] ?? null;
        unset($overrides['created_at']);

        $activity = KbActivity::create(array_merge([
            'kbp_id' => $project->id,
            'kbc_id' => $card->id,
            'kba_actor_username' => 'owner_user',
            'kba_actor_type' => 'user',
            'kba_action' => 'card_updated',
            'kba_field' => null,
            'kba_before' => null,
            'kba_after' => null,
            'kba_meta' => null,
            'kba_correlation_id' => null,
        ], $overrides));

        if ($createdAt !== null) {
            DB::connection('sqlsrv_kanban')
                ->table('kb_activity_hist')
                ->where('id', $activity->id)
                ->update(['created_at' => $createdAt]);
        }

        return $activity;
    }
}
