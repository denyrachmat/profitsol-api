<?php

namespace Tests\Feature\PROMASYS;

use App\Models\PROMASYS\KbActivity;
use App\Models\PROMASYS\KbCard;
use App\Services\PROMASYS\KbCardService;
use App\Services\PROMASYS\KbWipService;
use Illuminate\Support\Facades\DB;

class CardMoveApiTest extends PromasysApiTestCase
{
    public function test_unauthenticated_returns_401(): void
    {
        $project = $this->makeProject('owner_user', $this->uniqueCode('M'));
        $stage = $this->makeStage($project, 'TODO');
        $card = $this->makeCard($project, $stage);

        $this->patchJson('/api/kb/cards/' . $card->id . '/move', [
            'target_stage_id' => $stage->id,
            'kbc_version' => 1,
        ])->assertStatus(401);
    }

    public function test_no_portal_access_returns_403(): void
    {
        $this->actingUser('owner_user');
        $this->permissions->hasAppAccess = false;
        $project = $this->makeProject('owner_user', $this->uniqueCode('M'));
        $stage = $this->makeStage($project, 'TODO');
        $card = $this->makeCard($project, $stage);

        $this->patchJson('/api/kb/cards/' . $card->id . '/move', [
            'target_stage_id' => $stage->id,
            'kbc_version' => 1,
        ])->assertStatus(403);
    }

    public function test_non_member_returns_403(): void
    {
        $this->actingUser('stranger_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('M'));
        $stage = $this->makeStage($project, 'TODO');
        $card = $this->makeCard($project, $stage);

        $this->patchJson('/api/kb/cards/' . $card->id . '/move', [
            'target_stage_id' => $stage->id,
            'kbc_version' => 1,
        ])->assertStatus(403);
    }

    public function test_viewer_cannot_move(): void
    {
        $this->actingUser('viewer_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('M'));
        $this->addMember($project, 'viewer_user', 'viewer');
        $stage = $this->makeStage($project, 'TODO');
        $card = $this->makeCard($project, $stage);

        $this->patchJson('/api/kb/cards/' . $card->id . '/move', [
            'target_stage_id' => $stage->id,
            'kbc_version' => 1,
        ])->assertStatus(403);
    }

    public function test_member_can_move(): void
    {
        $this->actingUser('member_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('M'));
        $this->addMember($project, 'member_user', 'member');
        $source = $this->makeStage($project, 'TODO');
        $target = $this->makeStage($project, 'DOING');
        $card = $this->makeCard($project, $source);

        $this->patchJson('/api/kb/cards/' . $card->id . '/move', [
            'target_stage_id' => $target->id,
            'kbc_version' => 1,
        ])->assertStatus(200)
            ->assertJsonPath('data.stage.id', (int) $target->id)
            ->assertJsonPath('data.kbc_version', 2);
    }

    public function test_admin_can_move(): void
    {
        $this->actingUser('admin_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('M'));
        $this->addMember($project, 'admin_user', 'admin');
        $source = $this->makeStage($project, 'TODO');
        $target = $this->makeStage($project, 'DOING');
        $card = $this->makeCard($project, $source);

        $this->patchJson('/api/kb/cards/' . $card->id . '/move', [
            'target_stage_id' => $target->id,
            'kbc_version' => 1,
        ])->assertStatus(200);
    }

    public function test_owner_can_move(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('M'));
        $source = $this->makeStage($project, 'TODO');
        $target = $this->makeStage($project, 'DOING');
        $card = $this->makeCard($project, $source);

        $this->patchJson('/api/kb/cards/' . $card->id . '/move', [
            'target_stage_id' => $target->id,
            'kbc_version' => 1,
        ])->assertStatus(200);
    }

    public function test_cross_project_card_and_stage_rejected(): void
    {
        $this->actingUser('owner_user');
        $projectA = $this->makeProject('owner_user', $this->uniqueCode('M'));
        $projectB = $this->makeProject('other_owner', $this->uniqueCode('N'));
        $stageA = $this->makeStage($projectA, 'TODO');
        $stageB = $this->makeStage($projectB, 'TODO');
        $cardA = $this->makeCard($projectA, $stageA);
        $cardB = $this->makeCard($projectB, $stageB);

        $this->patchJson('/api/kb/cards/' . $cardB->id . '/move', [
            'target_stage_id' => $stageB->id,
            'kbc_version' => 1,
        ])->assertStatus(403);

        $this->patchJson('/api/kb/cards/' . $cardA->id . '/move', [
            'target_stage_id' => $stageB->id,
            'kbc_version' => 1,
        ])->assertStatus(422)
            ->assertJsonPath('errors.code', 'INVALID_CARD_MOVE');
    }

    public function test_archived_and_cancelled_cards_cannot_move(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('M'));
        $source = $this->makeStage($project, 'TODO');
        $target = $this->makeStage($project, 'DOING');
        $archived = $this->makeCard($project, $source, ['kbc_status' => 'archived']);
        $cancelled = $this->makeCard($project, $source, ['kbc_status' => 'cancelled']);

        $this->patchJson('/api/kb/cards/' . $archived->id . '/move', [
            'target_stage_id' => $target->id,
            'kbc_version' => 1,
        ])->assertStatus(409)
            ->assertJsonPath('errors.code', 'CARD_NOT_ACTIVE');

        $this->patchJson('/api/kb/cards/' . $cancelled->id . '/move', [
            'target_stage_id' => $target->id,
            'kbc_version' => 1,
        ])->assertStatus(409)
            ->assertJsonPath('errors.code', 'CARD_NOT_ACTIVE');
    }

    public function test_stale_version_rejected(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('M'));
        $source = $this->makeStage($project, 'TODO');
        $target = $this->makeStage($project, 'DOING');
        $card = $this->makeCard($project, $source);

        $this->patchJson('/api/kb/cards/' . $card->id . '/move', [
            'target_stage_id' => $target->id,
            'kbc_version' => 999,
        ])->assertStatus(409)
            ->assertJsonPath('errors.code', 'STALE_CARD');

        $this->assertSame((int) $source->id, (int) $card->fresh()->kbs_id);
        $this->assertSame(1, $card->fresh()->kbc_version);
    }

    public function test_inactive_target_stage_rejected(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('M'));
        $source = $this->makeStage($project, 'TODO');
        $target = $this->makeStage($project, 'OLD');
        $target->kbs_is_active = false;
        $target->save();
        $card = $this->makeCard($project, $source);

        $this->patchJson('/api/kb/cards/' . $card->id . '/move', [
            'target_stage_id' => $target->id,
            'kbc_version' => 1,
        ])->assertStatus(422)
            ->assertJsonPath('errors.code', 'INVALID_CARD_MOVE');
    }

    public function test_move_to_empty_stage_appends(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('M'));
        $source = $this->makeStage($project, 'TODO');
        $target = $this->makeStage($project, 'DOING');
        $card = $this->makeCard($project, $source);

        $this->patchJson('/api/kb/cards/' . $card->id . '/move', [
            'target_stage_id' => $target->id,
            'before_card_id' => null,
            'after_card_id' => null,
            'kbc_version' => 1,
        ])->assertStatus(200)
            ->assertJsonPath('data.stage.id', (int) $target->id)
            ->assertJsonPath('data.rank', '000000001000');

        $this->assertCardOrder($target->id, [$card->id]);
    }

    public function test_cross_stage_prepend_append_and_between(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('M'));
        $source = $this->makeStage($project, 'TODO');
        $target = $this->makeStage($project, 'DOING');
        $a = $this->makeCard($project, $target, ['kbc_rank' => '000000001000', 'kbc_title' => 'A']);
        $c = $this->makeCard($project, $target, ['kbc_rank' => '000000002000', 'kbc_title' => 'C']);
        $b1 = $this->makeCard($project, $source, ['kbc_rank' => '000000001000', 'kbc_title' => 'B1']);
        $b2 = $this->makeCard($project, $source, ['kbc_rank' => '000000002000', 'kbc_title' => 'B2']);
        $b3 = $this->makeCard($project, $source, ['kbc_rank' => '000000003000', 'kbc_title' => 'B3']);

        $this->patchJson('/api/kb/cards/' . $b1->id . '/move', [
            'target_stage_id' => $target->id,
            'before_card_id' => null,
            'after_card_id' => $a->id,
            'kbc_version' => 1,
        ])->assertStatus(200);

        $this->assertCardOrder($target->id, [$b1->id, $a->id, $c->id]);

        $this->patchJson('/api/kb/cards/' . $b2->id . '/move', [
            'target_stage_id' => $target->id,
            'before_card_id' => $c->id,
            'after_card_id' => null,
            'kbc_version' => 1,
        ])->assertStatus(200);

        $this->assertCardOrder($target->id, [$b1->id, $a->id, $c->id, $b2->id]);

        $this->patchJson('/api/kb/cards/' . $b3->id . '/move', [
            'target_stage_id' => $target->id,
            'before_card_id' => $a->id,
            'after_card_id' => $c->id,
            'kbc_version' => 1,
        ])->assertStatus(200);

        $this->assertCardOrder($target->id, [$b1->id, $a->id, $b3->id, $c->id, $b2->id]);
    }

    public function test_same_stage_reorder(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('M'));
        $stage = $this->makeStage($project, 'TODO');
        $a = $this->makeCard($project, $stage, ['kbc_rank' => '000000001000', 'kbc_title' => 'A']);
        $b = $this->makeCard($project, $stage, ['kbc_rank' => '000000002000', 'kbc_title' => 'B']);
        $c = $this->makeCard($project, $stage, ['kbc_rank' => '000000003000', 'kbc_title' => 'C']);

        $this->patchJson('/api/kb/cards/' . $c->id . '/move', [
            'target_stage_id' => $stage->id,
            'before_card_id' => $a->id,
            'after_card_id' => $b->id,
            'kbc_version' => 1,
        ])->assertStatus(200)
            ->assertJsonPath('data.kbc_version', 2);

        $this->assertCardOrder($stage->id, [$a->id, $c->id, $b->id]);
        $this->assertTrue(KbActivity::where('kbc_id', $c->id)->where('kba_action', 'card_reordered')->exists());
    }

    public function test_same_stage_noop_does_not_increment_version_or_write_activity(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('M'));
        $stage = $this->makeStage($project, 'TODO');
        $a = $this->makeCard($project, $stage, ['kbc_rank' => '000000001000']);
        $b = $this->makeCard($project, $stage, ['kbc_rank' => '000000002000']);
        $c = $this->makeCard($project, $stage, ['kbc_rank' => '000000003000']);
        $before = KbActivity::where('kbc_id', $b->id)->count();

        $this->patchJson('/api/kb/cards/' . $b->id . '/move', [
            'target_stage_id' => $stage->id,
            'before_card_id' => $a->id,
            'after_card_id' => $c->id,
            'kbc_version' => 1,
        ])->assertStatus(200)
            ->assertJsonPath('data.kbc_version', 1);

        $this->assertSame($before, KbActivity::where('kbc_id', $b->id)->count());
    }

    public function test_invalid_neighbors_rejected(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('M'));
        $source = $this->makeStage($project, 'TODO');
        $target = $this->makeStage($project, 'DOING');
        $other = $this->makeStage($project, 'OTHER');
        $a = $this->makeCard($project, $target, ['kbc_rank' => '000000001000']);
        $b = $this->makeCard($project, $target, ['kbc_rank' => '000000002000']);
        $c = $this->makeCard($project, $target, ['kbc_rank' => '000000003000']);
        $wrongStage = $this->makeCard($project, $other);
        $moving = $this->makeCard($project, $source);

        $invalidPayloads = [
            ['before_card_id' => $a->id, 'after_card_id' => $c->id],
            ['before_card_id' => $a->id, 'after_card_id' => $a->id],
            ['before_card_id' => $moving->id, 'after_card_id' => $a->id],
            ['before_card_id' => $a->id, 'after_card_id' => $wrongStage->id],
            ['before_card_id' => null, 'after_card_id' => $b->id],
            ['before_card_id' => $a->id, 'after_card_id' => null],
            ['before_card_id' => null, 'after_card_id' => null],
        ];

        foreach ($invalidPayloads as $payload) {
            $this->patchJson('/api/kb/cards/' . $moving->id . '/move', array_merge($payload, [
                'target_stage_id' => $target->id,
                'kbc_version' => 1,
            ]))->assertStatus(422)
                ->assertJsonPath('errors.code', 'INVALID_CARD_MOVE');
        }

        $this->assertSame((int) $source->id, (int) $moving->fresh()->kbs_id);
        $this->assertSame(1, $moving->fresh()->kbc_version);
    }

    public function test_rank_space_exhaustion_rebalances_target_stage(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('M'));
        $source = $this->makeStage($project, 'TODO');
        $target = $this->makeStage($project, 'DOING');
        $a = $this->makeCard($project, $target, ['kbc_rank' => '000000001000']);
        $c = $this->makeCard($project, $target, ['kbc_rank' => '000000001001']);
        $moving = $this->makeCard($project, $source);

        $this->patchJson('/api/kb/cards/' . $moving->id . '/move', [
            'target_stage_id' => $target->id,
            'before_card_id' => $a->id,
            'after_card_id' => $c->id,
            'kbc_version' => 1,
        ])->assertStatus(200)
            ->assertJsonPath('data.kbc_version', 2);

        $this->assertCardOrder($target->id, [$a->id, $moving->id, $c->id]);
        $this->assertSame('000000001000', $a->fresh()->kbc_rank);
        $this->assertSame('000000002000', $c->fresh()->kbc_rank);
        $this->assertSame('000000001500', $moving->fresh()->kbc_rank);
        $this->assertSame(1, $a->fresh()->kbc_version);
        $this->assertSame(1, $c->fresh()->kbc_version);
    }

    public function test_wip_null_allows_move(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('M'));
        $source = $this->makeStage($project, 'TODO');
        $target = $this->makeStage($project, 'DOING', ['kbs_wip_limit' => null]);
        $card = $this->makeCard($project, $source);

        $this->patchJson('/api/kb/cards/' . $card->id . '/move', [
            'target_stage_id' => $target->id,
            'kbc_version' => 1,
        ])->assertStatus(200);
    }

    public function test_wip_under_limit_allows_move(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('M'));
        $source = $this->makeStage($project, 'TODO');
        $target = $this->makeStage($project, 'DOING', ['kbs_wip_limit' => 2]);
        $existing = $this->makeCard($project, $target, ['kbc_rank' => '000000001000']);
        $card = $this->makeCard($project, $source);

        $this->patchJson('/api/kb/cards/' . $card->id . '/move', [
            'target_stage_id' => $target->id,
            'before_card_id' => $existing->id,
            'after_card_id' => null,
            'kbc_version' => 1,
        ])->assertStatus(200);
    }

    public function test_wip_limit_reached(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('M'));
        $source = $this->makeStage($project, 'TODO');
        $target = $this->makeStage($project, 'DOING', ['kbs_wip_limit' => 1]);
        $existing = $this->makeCard($project, $target, ['kbc_rank' => '000000001000']);
        $card = $this->makeCard($project, $source);

        $this->patchJson('/api/kb/cards/' . $card->id . '/move', [
            'target_stage_id' => $target->id,
            'before_card_id' => $existing->id,
            'after_card_id' => null,
            'kbc_version' => 1,
        ])->assertStatus(409)
            ->assertJsonPath('errors.code', 'WIP_LIMIT_REACHED')
            ->assertJsonPath('errors.stage.id', (int) $target->id)
            ->assertJsonPath('errors.current', 1)
            ->assertJsonPath('errors.limit', 1);

        $this->assertSame((int) $source->id, (int) $card->fresh()->kbs_id);
        $this->assertSame(1, $card->fresh()->kbc_version);
        $this->assertSame(1, KbCard::where('kbs_id', $target->id)->where('kbc_status', 'active')->count());
    }

    public function test_same_stage_reorder_ignores_wip(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('M'));
        $stage = $this->makeStage($project, 'TODO', ['kbs_wip_limit' => 1]);
        $a = $this->makeCard($project, $stage, ['kbc_rank' => '000000001000']);
        $b = $this->makeCard($project, $stage, ['kbc_rank' => '000000002000']);

        $this->patchJson('/api/kb/cards/' . $b->id . '/move', [
            'target_stage_id' => $stage->id,
            'before_card_id' => null,
            'after_card_id' => $a->id,
            'kbc_version' => 1,
        ])->assertStatus(200);

        $this->assertCardOrder($stage->id, [$b->id, $a->id]);
    }

    public function test_archived_and_cancelled_do_not_consume_wip(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('M'));
        $source = $this->makeStage($project, 'TODO');
        $target = $this->makeStage($project, 'DOING', ['kbs_wip_limit' => 1]);
        $this->makeCard($project, $target, ['kbc_rank' => '000000001000', 'kbc_status' => 'archived']);
        $this->makeCard($project, $target, ['kbc_rank' => '000000002000', 'kbc_status' => 'cancelled']);
        $card = $this->makeCard($project, $source);

        $this->patchJson('/api/kb/cards/' . $card->id . '/move', [
            'target_stage_id' => $target->id,
            'kbc_version' => 1,
        ])->assertStatus(200);

        $this->assertSame(1, KbCard::where('kbs_id', $target->id)->where('kbc_status', 'active')->count());
    }

    public function test_failed_wip_move_changes_nothing(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('M'));
        $source = $this->makeStage($project, 'TODO');
        $target = $this->makeStage($project, 'DOING', ['kbs_wip_limit' => 1]);
        $existing = $this->makeCard($project, $target, ['kbc_rank' => '000000001000']);
        $card = $this->makeCard($project, $source);
        $originalRank = $card->kbc_rank;
        $originalVersion = $card->kbc_version;

        $this->patchJson('/api/kb/cards/' . $card->id . '/move', [
            'target_stage_id' => $target->id,
            'before_card_id' => $existing->id,
            'after_card_id' => null,
            'kbc_version' => 1,
        ])->assertStatus(409);

        $card->refresh();

        $this->assertSame((int) $source->id, (int) $card->kbs_id);
        $this->assertSame($originalRank, $card->kbc_rank);
        $this->assertSame($originalVersion, $card->kbc_version);
        $this->assertNull($card->kbc_completed_at);
        $this->assertSame(0, KbActivity::where('kbc_id', $card->id)->count());
    }

    public function test_wip_lock_query_uses_update_and_hold_locks(): void
    {
        $project = $this->makeProject('owner_user', $this->uniqueCode('M'));
        $stage = $this->makeStage($project, 'TODO', ['kbs_wip_limit' => 1]);
        $wip = $this->app->make(KbWipService::class);
        $sql = null;

        DB::connection('sqlsrv_kanban')->listen(function ($query) use (&$sql) {
            if (stripos($query->sql, 'UPDLOCK') !== false) {
                $sql = $query->sql;
            }
        });

        DB::connection('sqlsrv_kanban')->transaction(function () use ($wip, $stage) {
            $wip->lockAndCount($stage);
        });

        $this->assertNotNull($sql);
        $this->assertStringContainsString('UPDLOCK', $sql);
        $this->assertStringContainsString('HOLDLOCK', $sql);
    }

    public function test_todo_to_done_sets_completed_at_and_completed_activity(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('M'));
        $todo = $this->makeStage($project, 'TODO');
        $done = $this->makeStage($project, 'DONE', ['kbs_type' => 'done']);
        $card = $this->makeCard($project, $todo);

        $this->patchJson('/api/kb/cards/' . $card->id . '/move', [
            'target_stage_id' => $done->id,
            'kbc_version' => 1,
        ])->assertStatus(200);

        $this->assertNotNull($card->fresh()->kbc_completed_at);
        $this->assertTrue(KbActivity::where('kbc_id', $card->id)->where('kba_action', 'card_moved')->exists());
        $this->assertTrue(KbActivity::where('kbc_id', $card->id)->where('kba_action', 'completed')->exists());
    }

    public function test_done_to_todo_clears_completed_at_and_writes_reopened(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('M'));
        $todo = $this->makeStage($project, 'TODO');
        $done = $this->makeStage($project, 'DONE', ['kbs_type' => 'done']);
        $card = $this->makeCard($project, $done, ['kbc_completed_at' => '2026-01-01 10:00:00']);

        $this->patchJson('/api/kb/cards/' . $card->id . '/move', [
            'target_stage_id' => $todo->id,
            'kbc_version' => 1,
        ])->assertStatus(200);

        $this->assertNull($card->fresh()->kbc_completed_at);
        $this->assertTrue(KbActivity::where('kbc_id', $card->id)->where('kba_action', 'reopened')->exists());
    }

    public function test_done_to_done_preserves_completed_at(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('M'));
        $doneA = $this->makeStage($project, 'DONE_A', ['kbs_type' => 'done']);
        $doneB = $this->makeStage($project, 'DONE_B', ['kbs_type' => 'done']);
        $card = $this->makeCard($project, $doneA, ['kbc_completed_at' => '2026-01-01 10:00:00']);

        $this->patchJson('/api/kb/cards/' . $card->id . '/move', [
            'target_stage_id' => $doneB->id,
            'kbc_version' => 1,
        ])->assertStatus(200);

        $this->assertSame('2026-01-01 10:00:00', $card->fresh()->kbc_completed_at?->toDateTimeString());
        $this->assertTrue(KbActivity::where('kbc_id', $card->id)->where('kba_action', 'card_moved')->exists());
        $this->assertFalse(KbActivity::where('kbc_id', $card->id)->where('kba_action', 'completed')->exists());
        $this->assertFalse(KbActivity::where('kbc_id', $card->id)->where('kba_action', 'reopened')->exists());
    }

    public function test_non_done_to_non_done_leaves_completed_at_null(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('M'));
        $todo = $this->makeStage($project, 'TODO');
        $doing = $this->makeStage($project, 'DOING');
        $card = $this->makeCard($project, $todo);

        $this->patchJson('/api/kb/cards/' . $card->id . '/move', [
            'target_stage_id' => $doing->id,
            'kbc_version' => 1,
        ])->assertStatus(200);

        $this->assertNull($card->fresh()->kbc_completed_at);
        $this->assertFalse(KbActivity::where('kbc_id', $card->id)->where('kba_action', 'completed')->exists());
        $this->assertFalse(KbActivity::where('kbc_id', $card->id)->where('kba_action', 'reopened')->exists());
    }

    public function test_same_stage_reorder_preserves_completed_at(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('M'));
        $done = $this->makeStage($project, 'DONE', ['kbs_type' => 'done']);
        $a = $this->makeCard($project, $done, [
            'kbc_rank' => '000000001000',
            'kbc_completed_at' => '2026-01-01 10:00:00',
        ]);
        $b = $this->makeCard($project, $done, [
            'kbc_rank' => '000000002000',
            'kbc_completed_at' => '2026-01-02 10:00:00',
        ]);

        $this->patchJson('/api/kb/cards/' . $b->id . '/move', [
            'target_stage_id' => $done->id,
            'before_card_id' => null,
            'after_card_id' => $a->id,
            'kbc_version' => 1,
        ])->assertStatus(200);

        $this->assertSame('2026-01-02 10:00:00', $b->fresh()->kbc_completed_at?->toDateTimeString());
        $this->assertTrue(KbActivity::where('kbc_id', $b->id)->where('kba_action', 'card_reordered')->exists());
    }

    public function test_cancelled_card_remains_not_completed(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('M'));
        $todo = $this->makeStage($project, 'TODO');
        $done = $this->makeStage($project, 'DONE', ['kbs_type' => 'done']);
        $card = $this->makeCard($project, $todo, ['kbc_status' => 'cancelled']);

        $this->assertNull($card->kbc_completed_at);

        $this->patchJson('/api/kb/cards/' . $card->id . '/move', [
            'target_stage_id' => $done->id,
            'kbc_version' => 1,
        ])->assertStatus(409)
            ->assertJsonPath('errors.code', 'CARD_NOT_ACTIVE');
    }

    public function test_move_activity_failure_rolls_back_everything(): void
    {
        $project = $this->makeProject('owner_user', $this->uniqueCode('M'));
        $source = $this->makeStage($project, 'TODO');
        $target = $this->makeStage($project, 'DOING');
        $card = $this->makeCard($project, $source);
        $originalRank = $card->kbc_rank;
        $service = $this->app->make(KbCardService::class);
        $failed = false;

        DB::connection('sqlsrv_kanban')->listen(function ($query) use (&$failed) {
            if (!$failed && stripos($query->sql, 'insert') !== false && stripos($query->sql, 'kb_activity_hist') !== false) {
                $failed = true;
                throw new \RuntimeException('forced move activity failure');
            }
        });

        $thrown = null;

        try {
            $service->moveCard($card, 'owner_user', (int) $target->id, null, null, 1);
        } catch (\Throwable $e) {
            $thrown = $e;
        }

        $this->assertNotNull($thrown);
        $this->assertStringContainsString('forced move activity failure', $thrown->getMessage());

        $card->refresh();

        $this->assertSame((int) $source->id, (int) $card->kbs_id);
        $this->assertSame($originalRank, $card->kbc_rank);
        $this->assertNull($card->kbc_completed_at);
        $this->assertSame(1, $card->kbc_version);
        $this->assertSame(0, KbActivity::where('kbc_id', $card->id)->count());
    }

    private function assertCardOrder(int $stageId, array $expectedIds): void
    {
        $actual = KbCard::where('kbs_id', $stageId)
            ->where('kbc_status', 'active')
            ->orderBy('kbc_rank')
            ->orderBy('id')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $this->assertSame(array_map('intval', $expectedIds), $actual);
    }
}
