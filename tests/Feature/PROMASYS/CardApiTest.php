<?php

namespace Tests\Feature\PROMASYS;

use App\Models\PROMASYS\KbActivity;
use App\Models\PROMASYS\KbCard;
use App\Models\PROMASYS\KbCardLabel;
use App\Models\PROMASYS\KbCardSeq;
use App\Services\PROMASYS\KbCardService;
use Illuminate\Support\Facades\DB;

class CardApiTest extends PromasysApiTestCase
{
    public function test_unauthenticated_returns_401(): void
    {
        $project = $this->makeProject('owner_user', $this->uniqueCode('C'));
        $stage = $this->makeStage($project, 'TODO');
        $card = $this->makeCard($project, $stage);

        $this->getJson('/api/kb/cards/' . $card->id)->assertStatus(401);
        $this->postJson('/api/kb/projects/' . $project->id . '/cards', [
            'stage_id' => $stage->id,
            'title' => 'Unauthorized',
        ])->assertStatus(401);
        $this->putJson('/api/kb/cards/' . $card->id, [
            'title' => 'Unauthorized',
            'kbc_version' => 1,
        ])->assertStatus(401);
        $this->patchJson('/api/kb/cards/' . $card->id . '/assign', [
            'assignee' => null,
            'kbc_version' => 1,
        ])->assertStatus(401);
        $this->postJson('/api/kb/cards/' . $card->id . '/archive', [
            'kbc_version' => 1,
        ])->assertStatus(401);
        $this->postJson('/api/kb/cards/' . $card->id . '/cancel', [
            'kbc_version' => 1,
        ])->assertStatus(401);
    }

    public function test_no_portal_access_returns_403(): void
    {
        $this->actingUser('owner_user');
        $this->permissions->hasAppAccess = false;
        $project = $this->makeProject('owner_user', $this->uniqueCode('C'));
        $stage = $this->makeStage($project, 'TODO');
        $card = $this->makeCard($project, $stage);

        $this->getJson('/api/kb/cards/' . $card->id)->assertStatus(403);
        $this->postJson('/api/kb/projects/' . $project->id . '/cards', [
            'stage_id' => $stage->id,
            'title' => 'No access',
        ])->assertStatus(403);
    }

    public function test_non_member_cannot_access_card(): void
    {
        $this->actingUser('stranger_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('C'));
        $stage = $this->makeStage($project, 'TODO');
        $card = $this->makeCard($project, $stage);

        $this->getJson('/api/kb/cards/' . $card->id)->assertStatus(403);
        $this->putJson('/api/kb/cards/' . $card->id, [
            'title' => 'Nope',
            'kbc_version' => 1,
        ])->assertStatus(403);
    }

    public function test_viewer_can_read_but_cannot_mutate_card(): void
    {
        $this->actingUser('viewer_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('C'));
        $this->addMember($project, 'viewer_user', 'viewer');
        $stage = $this->makeStage($project, 'TODO');
        $card = $this->makeCard($project, $stage);

        $this->getJson('/api/kb/cards/' . $card->id)->assertStatus(200);
        $this->postJson('/api/kb/projects/' . $project->id . '/cards', [
            'stage_id' => $stage->id,
            'title' => 'Nope',
        ])->assertStatus(403);
        $this->putJson('/api/kb/cards/' . $card->id, [
            'title' => 'Nope',
            'kbc_version' => 1,
        ])->assertStatus(403);
        $this->patchJson('/api/kb/cards/' . $card->id . '/assign', [
            'assignee' => null,
            'kbc_version' => 1,
        ])->assertStatus(403);
        $this->postJson('/api/kb/cards/' . $card->id . '/archive', [
            'kbc_version' => 1,
        ])->assertStatus(403);
        $this->postJson('/api/kb/cards/' . $card->id . '/cancel', [
            'kbc_version' => 1,
        ])->assertStatus(403);
    }

    public function test_member_can_create_update_assign_archive_cancel_card(): void
    {
        $this->actingUser('member_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('C'));
        $this->addMember($project, 'member_user', 'member');
        $stage = $this->makeStage($project, 'TODO');
        $this->users->active = ['member_user'];

        $created = $this->postJson('/api/kb/projects/' . $project->id . '/cards', [
            'stage_id' => $stage->id,
            'title' => 'Member card',
        ])->assertStatus(200)
            ->assertJsonPath('data.reporter', 'member_user')
            ->assertJsonPath('data.type', 'task')
            ->assertJsonPath('data.priority', 'medium');

        $cardId = $created->json('data.id');

        $this->putJson('/api/kb/cards/' . $cardId, [
            'title' => 'Updated card',
            'description' => 'Updated description',
            'type' => 'bug',
            'priority' => 'high',
            'kbc_version' => 1,
        ])->assertStatus(200)
            ->assertJsonPath('data.title', 'Updated card')
            ->assertJsonPath('data.type', 'bug')
            ->assertJsonPath('data.priority', 'high')
            ->assertJsonPath('data.kbc_version', 2);

        $this->patchJson('/api/kb/cards/' . $cardId . '/assign', [
            'assignee' => 'member_user',
            'kbc_version' => 2,
        ])->assertStatus(200)
            ->assertJsonPath('data.assignee', 'member_user')
            ->assertJsonPath('data.kbc_version', 3);

        $this->postJson('/api/kb/cards/' . $cardId . '/archive', [
            'kbc_version' => 3,
        ])->assertStatus(200)
            ->assertJsonPath('data.status', 'archived')
            ->assertJsonPath('data.kbc_version', 4);

        $second = $this->postJson('/api/kb/projects/' . $project->id . '/cards', [
            'stage_id' => $stage->id,
            'title' => 'Cancel me',
        ])->assertStatus(200);

        $this->postJson('/api/kb/cards/' . $second->json('data.id') . '/cancel', [
            'kbc_version' => 1,
        ])->assertStatus(200)
            ->assertJsonPath('data.status', 'cancelled')
            ->assertJsonPath('data.completed_at', null);
    }

    public function test_card_creation_validates_stage_scope_and_active(): void
    {
        $this->actingUser('owner_user');
        $projectA = $this->makeProject('owner_user', $this->uniqueCode('C'));
        $projectB = $this->makeProject('other_owner', $this->uniqueCode('D'));
        $foreignStage = $this->makeStage($projectB, 'TODO');
        $inactiveStage = $this->makeStage($projectA, 'OLD');
        $inactiveStage->kbs_is_active = false;
        $inactiveStage->save();

        $this->postJson('/api/kb/projects/' . $projectA->id . '/cards', [
            'stage_id' => $foreignStage->id,
            'title' => 'Foreign stage',
        ])->assertStatus(422)
            ->assertJsonStructure(['errors' => ['stage_id']]);

        $this->postJson('/api/kb/projects/' . $projectA->id . '/cards', [
            'stage_id' => $inactiveStage->id,
            'title' => 'Inactive stage',
        ])->assertStatus(422)
            ->assertJsonStructure(['errors' => ['stage_id']]);
    }

    public function test_card_creation_generates_sequential_codes(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('C'));
        $stage = $this->makeStage($project, 'TODO');

        $this->postJson('/api/kb/projects/' . $project->id . '/cards', [
            'stage_id' => $stage->id,
            'title' => 'First',
        ])->assertStatus(200)
            ->assertJsonPath('data.code', $project->kbp_code . '-000001');

        $this->postJson('/api/kb/projects/' . $project->id . '/cards', [
            'stage_id' => $stage->id,
            'title' => 'Second',
        ])->assertStatus(200)
            ->assertJsonPath('data.code', $project->kbp_code . '-000002');
    }

    public function test_card_creation_derives_identity_from_actor(): void
    {
        $this->actingUser('member_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('C'));
        $this->addMember($project, 'member_user', 'member');
        $stage = $this->makeStage($project, 'TODO');

        $response = $this->postJson('/api/kb/projects/' . $project->id . '/cards', [
            'stage_id' => $stage->id,
            'title' => 'Identity card',
            'reporter' => 'spoofed_reporter',
            'created_by' => 'spoofed_creator',
            'updated_by' => 'spoofed_updater',
        ])->assertStatus(200)
            ->assertJsonPath('data.reporter', 'member_user');

        $card = KbCard::findOrFail($response->json('data.id'));

        $this->assertSame('member_user', $card->kbc_reporter);
        $this->assertSame('member_user', $card->created_by);
        $this->assertSame('member_user', $card->updated_by);
    }

    public function test_card_creation_defaults_and_valid_enums(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('C'));
        $stage = $this->makeStage($project, 'TODO');

        $this->postJson('/api/kb/projects/' . $project->id . '/cards', [
            'stage_id' => $stage->id,
            'title' => 'Defaults',
        ])->assertStatus(200)
            ->assertJsonPath('data.type', 'task')
            ->assertJsonPath('data.priority', 'medium');

        $this->postJson('/api/kb/projects/' . $project->id . '/cards', [
            'stage_id' => $stage->id,
            'title' => 'Explicit enums',
            'type' => 'bug',
            'priority' => 'high',
        ])->assertStatus(200)
            ->assertJsonPath('data.type', 'bug')
            ->assertJsonPath('data.priority', 'high');

        $this->postJson('/api/kb/projects/' . $project->id . '/cards', [
            'stage_id' => $stage->id,
            'title' => 'Invalid type',
            'type' => 'invalid',
        ])->assertStatus(422)
            ->assertJsonStructure(['errors' => ['type']]);

        $this->postJson('/api/kb/projects/' . $project->id . '/cards', [
            'stage_id' => $stage->id,
            'title' => 'Invalid priority',
            'priority' => 'invalid',
        ])->assertStatus(422)
            ->assertJsonStructure(['errors' => ['priority']]);
    }

    public function test_card_creation_dates(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('C'));
        $stage = $this->makeStage($project, 'TODO');

        $this->postJson('/api/kb/projects/' . $project->id . '/cards', [
            'stage_id' => $stage->id,
            'title' => 'Dated card',
            'start_date' => '2026-11-10',
            'due_date' => '2026-11-15',
        ])->assertStatus(200)
            ->assertJsonPath('data.start_date', '2026-11-10 00:00:00')
            ->assertJsonPath('data.due_date', '2026-11-15 00:00:00');

        $this->postJson('/api/kb/projects/' . $project->id . '/cards', [
            'stage_id' => $stage->id,
            'title' => 'Bad dates',
            'start_date' => '2026-11-20',
            'due_date' => '2026-11-15',
        ])->assertStatus(422)
            ->assertJsonStructure(['errors' => ['start_date']]);
    }

    public function test_card_creation_assignee_validation(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('C'));
        $this->addMember($project, 'member_user', 'member');
        $stage = $this->makeStage($project, 'TODO');

        $this->users->active = [];
        $this->postJson('/api/kb/projects/' . $project->id . '/cards', [
            'stage_id' => $stage->id,
            'title' => 'Unknown assignee',
            'assignee' => 'ghost_user',
        ])->assertStatus(422)
            ->assertJsonStructure(['errors' => ['assignee']]);

        $this->users->active = ['member_user'];
        $this->postJson('/api/kb/projects/' . $project->id . '/cards', [
            'stage_id' => $stage->id,
            'title' => 'Member assignee',
            'assignee' => 'member_user',
        ])->assertStatus(200)
            ->assertJsonPath('data.assignee', 'member_user');

        $this->users->active = ['outsider_user'];
        $this->postJson('/api/kb/projects/' . $project->id . '/cards', [
            'stage_id' => $stage->id,
            'title' => 'Non-member assignee',
            'assignee' => 'outsider_user',
        ])->assertStatus(422)
            ->assertJsonStructure(['errors' => ['assignee']]);

        $this->postJson('/api/kb/projects/' . $project->id . '/cards', [
            'stage_id' => $stage->id,
            'title' => 'Unassigned',
            'assignee' => null,
        ])->assertStatus(200)
            ->assertJsonPath('data.assignee', null);
    }

    public function test_card_creation_labels(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('C'));
        $otherProject = $this->makeProject('other_owner', $this->uniqueCode('D'));
        $stage = $this->makeStage($project, 'TODO');
        $label = $this->makeLabel($project, 'backend');
        $foreignLabel = $this->makeLabel($otherProject, 'backend');

        $this->postJson('/api/kb/projects/' . $project->id . '/cards', [
            'stage_id' => $stage->id,
            'title' => 'Labeled card',
            'label_ids' => [$label->id],
        ])->assertStatus(200)
            ->assertJsonPath('data.labels.0.name', 'backend');

        $this->postJson('/api/kb/projects/' . $project->id . '/cards', [
            'stage_id' => $stage->id,
            'title' => 'Foreign label card',
            'label_ids' => [$foreignLabel->id],
        ])->assertStatus(422)
            ->assertJsonStructure(['errors' => ['label_ids']]);
    }

    public function test_card_created_activity_written(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('C'));
        $stage = $this->makeStage($project, 'TODO');

        $response = $this->postJson('/api/kb/projects/' . $project->id . '/cards', [
            'stage_id' => $stage->id,
            'title' => 'Activity card',
        ])->assertStatus(200);

        $this->assertTrue(KbActivity::where('kbc_id', $response->json('data.id'))
            ->where('kba_action', 'card_created')
            ->exists());
    }

    public function test_card_creation_failure_rolls_back_card_labels_activity(): void
    {
        $project = $this->makeProject('owner_user', $this->uniqueCode('C'));
        $stage = $this->makeStage($project, 'TODO');
        $label = $this->makeLabel($project, 'rollback');
        $service = $this->app->make(KbCardService::class);
        $failed = false;

        DB::connection('sqlsrv_kanban')->listen(function ($query) use (&$failed) {
            if (!$failed && stripos($query->sql, 'insert') !== false && stripos($query->sql, 'kb_activity_hist') !== false) {
                $failed = true;
                throw new \RuntimeException('forced activity failure');
            }
        });

        $thrown = null;

        try {
            $service->createCard($project, 'owner_user', [
                'stage_id' => $stage->id,
                'title' => 'Rollback card',
                'label_ids' => [$label->id],
            ]);
        } catch (\Throwable $e) {
            $thrown = $e;
        }

        $this->assertNotNull($thrown);
        $this->assertStringContainsString('forced activity failure', $thrown->getMessage());
        $this->assertSame(0, KbCard::where('kbc_title', 'Rollback card')->count());
        $this->assertSame(0, KbCardLabel::where('kbl_id', $label->id)->count());
        $this->assertSame(0, KbActivity::where('kba_action', 'card_created')->where('kba_actor_username', 'owner_user')->count());
        $this->assertSame(0, (int) KbCardSeq::where('kbp_id', $project->id)->value('kbsq_last'));
    }

    public function test_card_update_allowed_fields_and_version(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('C'));
        $stage = $this->makeStage($project, 'TODO');
        $label = $this->makeLabel($project, 'backend');
        $card = $this->makeCard($project, $stage, [
            'kbc_title' => 'Old title',
            'kbc_desc' => 'Old description',
            'kbc_type' => 'task',
            'kbc_priority' => 'low',
        ]);

        $this->putJson('/api/kb/cards/' . $card->id, [
            'title' => 'New title',
            'description' => 'New description',
            'type' => 'bug',
            'priority' => 'high',
            'start_date' => '2026-11-10',
            'due_date' => '2026-11-15',
            'label_ids' => [$label->id],
            'kbc_version' => 1,
        ])->assertStatus(200)
            ->assertJsonPath('data.title', 'New title')
            ->assertJsonPath('data.description', 'New description')
            ->assertJsonPath('data.type', 'bug')
            ->assertJsonPath('data.priority', 'high')
            ->assertJsonPath('data.kbc_version', 2)
            ->assertJsonPath('data.labels.0.name', 'backend');

        $card->refresh();
        $this->assertSame('New title', $card->kbc_title);
        $this->assertSame('New description', $card->kbc_desc);
        $this->assertSame('bug', $card->kbc_type);
        $this->assertSame('high', $card->kbc_priority);
        $this->assertSame(2, $card->kbc_version);
        $this->assertTrue(KbCardLabel::where('kbc_id', $card->id)->where('kbl_id', $label->id)->exists());
    }

    public function test_card_update_protected_fields_cannot_change(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('C'));
        $stage = $this->makeStage($project, 'TODO');
        $otherStage = $this->makeStage($project, 'DONE');
        $card = $this->makeCard($project, $stage);

        $originalStage = (int) $card->kbs_id;
        $originalCode = $card->kbc_code;
        $originalReporter = $card->kbc_reporter;
        $originalRank = $card->kbc_rank;
        $originalStatus = $card->kbc_status;
        $originalCreatedBy = $card->created_by;
        $originalUpdatedBy = $card->updated_by;
        $originalProject = (int) $card->kbp_id;

        $this->putJson('/api/kb/cards/' . $card->id, [
            'stage_id' => $otherStage->id,
            'project_id' => 999,
            'code' => 'HACK-000001',
            'reporter' => 'hacker',
            'rank' => 'hack',
            'status' => 'archived',
            'completed_at' => '2026-01-01 00:00:00',
            'created_by' => 'hacker',
            'updated_by' => 'hacker',
            'kbc_version' => 1,
        ])->assertStatus(200);

        $card->refresh();

        $this->assertSame($originalStage, (int) $card->kbs_id);
        $this->assertSame($originalProject, (int) $card->kbp_id);
        $this->assertSame($originalCode, $card->kbc_code);
        $this->assertSame($originalReporter, $card->kbc_reporter);
        $this->assertSame($originalRank, $card->kbc_rank);
        $this->assertSame($originalStatus, $card->kbc_status);
        $this->assertNull($card->kbc_completed_at);
        $this->assertSame($originalCreatedBy, $card->created_by);
        $this->assertSame($originalUpdatedBy, $card->updated_by);
        $this->assertSame(1, $card->kbc_version);
    }

    public function test_card_update_stale_version(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('C'));
        $stage = $this->makeStage($project, 'TODO');
        $card = $this->makeCard($project, $stage, ['kbc_title' => 'Original']);

        $this->putJson('/api/kb/cards/' . $card->id, [
            'title' => 'Stale update',
            'kbc_version' => 999,
        ])->assertStatus(409)
            ->assertJsonPath('errors.code', 'STALE_CARD');

        $this->assertSame('Original', $card->fresh()->kbc_title);
        $this->assertSame(1, $card->fresh()->kbc_version);
    }

    public function test_card_update_increments_version_once(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('C'));
        $stage = $this->makeStage($project, 'TODO');
        $card = $this->makeCard($project, $stage);

        $this->putJson('/api/kb/cards/' . $card->id, [
            'title' => 'Version once',
            'description' => 'Version once',
            'type' => 'improvement',
            'priority' => 'critical',
            'kbc_version' => 1,
        ])->assertStatus(200)
            ->assertJsonPath('data.kbc_version', 2);
    }

    public function test_card_update_unchanged_no_activity(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('C'));
        $stage = $this->makeStage($project, 'TODO');
        $card = $this->makeCard($project, $stage, [
            'kbc_title' => 'Same',
            'kbc_desc' => 'Same description',
            'kbc_type' => 'task',
            'kbc_priority' => 'medium',
        ]);
        $before = KbActivity::where('kbc_id', $card->id)->count();

        $this->putJson('/api/kb/cards/' . $card->id, [
            'title' => 'Same',
            'description' => 'Same description',
            'type' => 'task',
            'priority' => 'medium',
            'kbc_version' => 1,
        ])->assertStatus(200)
            ->assertJsonPath('data.kbc_version', 1);

        $this->assertSame($before, KbActivity::where('kbc_id', $card->id)->count());
    }

    public function test_card_update_date_activities(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('C'));
        $stage = $this->makeStage($project, 'TODO');
        $card = $this->makeCard($project, $stage);

        $this->putJson('/api/kb/cards/' . $card->id, [
            'start_date' => '2026-11-10',
            'kbc_version' => 1,
        ])->assertStatus(200);

        $this->assertTrue(KbActivity::where('kbc_id', $card->id)
            ->where('kba_action', 'start_date_changed')
            ->exists());

        $this->putJson('/api/kb/cards/' . $card->id, [
            'due_date' => '2026-11-15',
            'kbc_version' => 2,
        ])->assertStatus(200);

        $this->assertTrue(KbActivity::where('kbc_id', $card->id)
            ->where('kba_action', 'due_date_changed')
            ->exists());
    }

    public function test_card_update_label_activities(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('C'));
        $stage = $this->makeStage($project, 'TODO');
        $card = $this->makeCard($project, $stage);
        $labelA = $this->makeLabel($project, 'alpha');
        $labelB = $this->makeLabel($project, 'beta');

        $this->putJson('/api/kb/cards/' . $card->id, [
            'label_ids' => [$labelA->id],
            'kbc_version' => 1,
        ])->assertStatus(200);

        $this->assertSame(1, KbActivity::where('kbc_id', $card->id)->where('kba_action', 'label_added')->count());

        $this->putJson('/api/kb/cards/' . $card->id, [
            'label_ids' => [$labelB->id],
            'kbc_version' => 2,
        ])->assertStatus(200);

        $this->assertSame(2, KbActivity::where('kbc_id', $card->id)->where('kba_action', 'label_added')->count());
        $this->assertSame(1, KbActivity::where('kbc_id', $card->id)->where('kba_action', 'label_removed')->count());

        $this->putJson('/api/kb/cards/' . $card->id, [
            'label_ids' => [$labelB->id],
            'kbc_version' => 3,
        ])->assertStatus(200)
            ->assertJsonPath('data.kbc_version', 3);

        $this->assertSame(2, KbActivity::where('kbc_id', $card->id)->where('kba_action', 'label_added')->count());
        $this->assertSame(1, KbActivity::where('kbc_id', $card->id)->where('kba_action', 'label_removed')->count());
    }

    public function test_card_assign_flows(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('C'));
        $this->addMember($project, 'member_user', 'member');
        $this->addMember($project, 'other_member', 'member');
        $stage = $this->makeStage($project, 'TODO');
        $card = $this->makeCard($project, $stage);
        $this->users->active = ['member_user', 'other_member'];

        $this->patchJson('/api/kb/cards/' . $card->id . '/assign', [
            'assignee' => 'member_user',
            'kbc_version' => 1,
        ])->assertStatus(200)
            ->assertJsonPath('data.assignee', 'member_user')
            ->assertJsonPath('data.kbc_version', 2);

        $this->patchJson('/api/kb/cards/' . $card->id . '/assign', [
            'assignee' => 'other_member',
            'kbc_version' => 2,
        ])->assertStatus(200)
            ->assertJsonPath('data.assignee', 'other_member')
            ->assertJsonPath('data.kbc_version', 3);

        $this->patchJson('/api/kb/cards/' . $card->id . '/assign', [
            'assignee' => null,
            'kbc_version' => 3,
        ])->assertStatus(200)
            ->assertJsonPath('data.assignee', null)
            ->assertJsonPath('data.kbc_version', 4);

        $assigned = KbActivity::where('kbc_id', $card->id)->where('kba_action', 'assigned')->first();
        $this->assertNotNull($assigned);
        $this->assertNull($assigned->kba_before);
        $this->assertSame('member_user', $assigned->kba_after);

        $reassigned = KbActivity::where('kbc_id', $card->id)->where('kba_action', 'reassigned')->orderBy('id')->get();
        $this->assertCount(2, $reassigned);
        $this->assertSame('member_user', $reassigned[0]->kba_before);
        $this->assertSame('other_member', $reassigned[0]->kba_after);
        $this->assertSame('other_member', $reassigned[1]->kba_before);
        $this->assertNull($reassigned[1]->kba_after);
    }

    public function test_card_assign_validation(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('C'));
        $this->addMember($project, 'member_user', 'member');
        $stage = $this->makeStage($project, 'TODO');
        $card = $this->makeCard($project, $stage);

        $this->users->active = [];
        $this->patchJson('/api/kb/cards/' . $card->id . '/assign', [
            'assignee' => 'ghost_user',
            'kbc_version' => 1,
        ])->assertStatus(422)
            ->assertJsonStructure(['errors' => ['assignee']]);

        $this->users->active = ['outsider_user'];
        $this->patchJson('/api/kb/cards/' . $card->id . '/assign', [
            'assignee' => 'outsider_user',
            'kbc_version' => 1,
        ])->assertStatus(422)
            ->assertJsonStructure(['errors' => ['assignee']]);

        $this->users->active = ['member_user'];
        $this->patchJson('/api/kb/cards/' . $card->id . '/assign', [
            'assignee' => 'member_user',
            'kbc_version' => 999,
        ])->assertStatus(409)
            ->assertJsonPath('errors.code', 'STALE_CARD');
    }

    public function test_card_archive_and_cancel(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('C'));
        $stage = $this->makeStage($project, 'TODO');
        $archiveCard = $this->makeCard($project, $stage);
        $cancelCard = $this->makeCard($project, $stage);

        $this->postJson('/api/kb/cards/' . $archiveCard->id . '/archive', [
            'kbc_version' => 1,
        ])->assertStatus(200)
            ->assertJsonPath('data.status', 'archived')
            ->assertJsonPath('data.completed_at', null)
            ->assertJsonPath('data.kbc_version', 2);

        $this->postJson('/api/kb/cards/' . $cancelCard->id . '/cancel', [
            'kbc_version' => 1,
        ])->assertStatus(200)
            ->assertJsonPath('data.status', 'cancelled')
            ->assertJsonPath('data.completed_at', null)
            ->assertJsonPath('data.kbc_version', 2);

        $this->assertTrue(KbActivity::where('kbc_id', $archiveCard->id)->where('kba_action', 'archived')->exists());
        $this->assertTrue(KbActivity::where('kbc_id', $cancelCard->id)->where('kba_action', 'cancelled')->exists());
    }

    public function test_card_lifecycle_invalid_transitions(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('C'));
        $stage = $this->makeStage($project, 'TODO');
        $archived = $this->makeCard($project, $stage);
        $cancelled = $this->makeCard($project, $stage);

        $this->postJson('/api/kb/cards/' . $archived->id . '/archive', [
            'kbc_version' => 1,
        ])->assertStatus(200);

        $this->postJson('/api/kb/cards/' . $archived->id . '/archive', [
            'kbc_version' => 2,
        ])->assertStatus(409)
            ->assertJsonPath('errors.code', 'INVALID_CARD_STATUS_TRANSITION');

        $this->postJson('/api/kb/cards/' . $archived->id . '/cancel', [
            'kbc_version' => 2,
        ])->assertStatus(409)
            ->assertJsonPath('errors.code', 'INVALID_CARD_STATUS_TRANSITION');

        $this->postJson('/api/kb/cards/' . $cancelled->id . '/cancel', [
            'kbc_version' => 1,
        ])->assertStatus(200);

        $this->postJson('/api/kb/cards/' . $cancelled->id . '/cancel', [
            'kbc_version' => 2,
        ])->assertStatus(409)
            ->assertJsonPath('errors.code', 'INVALID_CARD_STATUS_TRANSITION');

        $this->postJson('/api/kb/cards/' . $cancelled->id . '/archive', [
            'kbc_version' => 2,
        ])->assertStatus(409)
            ->assertJsonPath('errors.code', 'INVALID_CARD_STATUS_TRANSITION');
    }

    public function test_card_lifecycle_stale_version(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('C'));
        $stage = $this->makeStage($project, 'TODO');
        $card = $this->makeCard($project, $stage);

        $this->postJson('/api/kb/cards/' . $card->id . '/archive', [
            'kbc_version' => 999,
        ])->assertStatus(409)
            ->assertJsonPath('errors.code', 'STALE_CARD');

        $this->assertSame('active', $card->fresh()->kbc_status);
        $this->assertSame(1, $card->fresh()->kbc_version);
    }

    public function test_cross_project_card_access_blocked(): void
    {
        $this->actingUser('owner_user');
        $projectA = $this->makeProject('owner_user', $this->uniqueCode('C'));
        $projectB = $this->makeProject('other_owner', $this->uniqueCode('D'));
        $stageB = $this->makeStage($projectB, 'TODO');
        $cardB = $this->makeCard($projectB, $stageB);

        $this->getJson('/api/kb/cards/' . $cardB->id)->assertStatus(403);
        $this->putJson('/api/kb/cards/' . $cardB->id, [
            'title' => 'Nope',
            'kbc_version' => 1,
        ])->assertStatus(403);
        $this->patchJson('/api/kb/cards/' . $cardB->id . '/assign', [
            'assignee' => null,
            'kbc_version' => 1,
        ])->assertStatus(403);
        $this->postJson('/api/kb/cards/' . $cardB->id . '/archive', [
            'kbc_version' => 1,
        ])->assertStatus(403);
        $this->postJson('/api/kb/cards/' . $cardB->id . '/cancel', [
            'kbc_version' => 1,
        ])->assertStatus(403);

        $this->getJson('/api/kb/cards/' . $this->makeCard($projectA, $this->makeStage($projectA, 'TODO'))->id)
            ->assertStatus(200);
    }

    public function test_card_get_payload(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('C'));
        $stage = $this->makeStage($project, 'TODO');
        $label = $this->makeLabel($project, 'backend');
        $card = $this->makeCard($project, $stage, [
            'kbc_title' => 'Payload card',
            'kbc_desc' => 'Payload description',
            'kbc_start_date' => '2026-11-10',
            'kbc_due_date' => '2026-11-15',
        ]);
        $card->labels()->attach($label->id, ['created_by' => 'owner_user']);

        $this->getJson('/api/kb/cards/' . $card->id)
            ->assertStatus(200)
            ->assertJsonPath('data.code', $card->kbc_code)
            ->assertJsonPath('data.project_id', (int) $project->id)
            ->assertJsonPath('data.stage.code', 'TODO')
            ->assertJsonPath('data.stage.name', 'Stage TODO')
            ->assertJsonPath('data.stage.type', 'todo')
            ->assertJsonPath('data.title', 'Payload card')
            ->assertJsonPath('data.description', 'Payload description')
            ->assertJsonPath('data.type', 'task')
            ->assertJsonPath('data.priority', 'medium')
            ->assertJsonPath('data.assignee', null)
            ->assertJsonPath('data.reporter', 'owner_user')
            ->assertJsonPath('data.start_date', '2026-11-10 00:00:00')
            ->assertJsonPath('data.due_date', '2026-11-15 00:00:00')
            ->assertJsonPath('data.completed_at', null)
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.rank', $card->kbc_rank)
            ->assertJsonPath('data.kbc_version', 1)
            ->assertJsonPath('data.labels.0.name', 'backend')
            ->assertJsonPath('data.comment_count', 0)
            ->assertJsonPath('data.permissions.can_edit_card', true);
    }

    public function test_card_created_in_done_stage_sets_completed_at(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('C'));
        $doneStage = $this->makeStage($project, 'DONE', ['kbs_type' => 'done']);

        $response = $this->postJson('/api/kb/projects/' . $project->id . '/cards', [
            'stage_id' => $doneStage->id,
            'title' => 'Done stage card',
        ])->assertStatus(200)
            ->assertJsonPath('data.stage.type', 'done');

        $this->assertNotNull($response->json('data.completed_at'));
        $this->assertNotNull(KbCard::findOrFail($response->json('data.id'))->kbc_completed_at);
        $this->assertTrue(KbActivity::where('kbc_id', $response->json('data.id'))
            ->where('kba_action', 'completed')
            ->exists());
    }

    public function test_card_created_in_non_done_stage_has_no_completed_at(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('C'));
        $stage = $this->makeStage($project, 'TODO', ['kbs_type' => 'todo']);

        $this->postJson('/api/kb/projects/' . $project->id . '/cards', [
            'stage_id' => $stage->id,
            'title' => 'Todo stage card',
        ])->assertStatus(200)
            ->assertJsonPath('data.stage.type', 'todo')
            ->assertJsonPath('data.completed_at', null);
    }
}
