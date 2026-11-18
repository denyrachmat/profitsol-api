<?php

namespace Tests\Feature\PROMASYS;

use App\Models\PROMASYS\KbActivity;
use Illuminate\Support\Facades\Log;

class CardAssignNotificationTest extends PromasysApiTestCase
{
    public function test_null_to_user_sends_one_in_app_notification(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('N'));
        $this->addMember($project, 'member_user', 'member');
        $stage = $this->makeStage($project, 'TODO');
        $card = $this->makeCard($project, $stage);
        $this->users->active = ['member_user'];

        $this->patchJson('/api/kb/cards/' . $card->id . '/assign', [
            'assignee' => 'member_user',
            'kbc_version' => 1,
        ])->assertStatus(200);

        $this->assertCount(1, $this->notifications->created);
        $notification = $this->notifications->created[0];

        $this->assertSame('member_user', $notification['pnm_to_users']);
        $this->assertSame('owner_user', $notification['p_u_username']);
        $this->assertSame('Promasys: Card assigned', $notification['pnm_title']);
        $this->assertStringContainsString($card->kbc_code, $notification['pnm_content']);
        $this->assertStringContainsString($card->kbc_title, $notification['pnm_content']);
        $this->assertStringContainsString('owner_user', $notification['pnm_content']);
        $this->assertStringContainsString(
            'Promasys/indexPromasys?project=' . $project->id,
            $notification['pnm_action_url']
        );
        $this->assertStringContainsString(
            'card=' . $card->id,
            $notification['pnm_action_url']
        );
        $this->assertSame('portal', $notification['pnm_notif_loc']);
        $this->assertNull($notification['pnm_end_date']);

        $this->assertSame('member_user', $card->fresh()->kbc_assignee);
        $this->assertSame(2, $card->fresh()->kbc_version);
    }

    public function test_reassignment_notifies_only_the_new_assignee(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('N'));
        $this->addMember($project, 'member_user', 'member');
        $this->addMember($project, 'other_member', 'member');
        $stage = $this->makeStage($project, 'TODO');
        $card = $this->makeCard($project, $stage);
        $this->users->active = ['member_user', 'other_member'];

        $this->patchJson('/api/kb/cards/' . $card->id . '/assign', [
            'assignee' => 'member_user',
            'kbc_version' => 1,
        ])->assertStatus(200);

        $this->patchJson('/api/kb/cards/' . $card->id . '/assign', [
            'assignee' => 'other_member',
            'kbc_version' => 2,
        ])->assertStatus(200);

        $this->assertCount(2, $this->notifications->created);
        $this->assertSame('member_user', $this->notifications->created[0]['pnm_to_users']);
        $this->assertSame('other_member', $this->notifications->created[1]['pnm_to_users']);
        $this->assertSame('other_member', $card->fresh()->kbc_assignee);
        $this->assertSame(3, $card->fresh()->kbc_version);
    }

    public function test_unassign_sends_no_notification(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('N'));
        $this->addMember($project, 'member_user', 'member');
        $stage = $this->makeStage($project, 'TODO');
        $card = $this->makeCard($project, $stage);
        $this->users->active = ['member_user'];

        $this->patchJson('/api/kb/cards/' . $card->id . '/assign', [
            'assignee' => 'member_user',
            'kbc_version' => 1,
        ])->assertStatus(200);

        $this->patchJson('/api/kb/cards/' . $card->id . '/assign', [
            'assignee' => null,
            'kbc_version' => 2,
        ])->assertStatus(200);

        $this->assertCount(1, $this->notifications->created);
        $this->assertNull($card->fresh()->kbc_assignee);
        $this->assertSame(3, $card->fresh()->kbc_version);
    }

    public function test_same_assignee_sends_no_notification_and_keeps_version_activity(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('N'));
        $this->addMember($project, 'member_user', 'member');
        $stage = $this->makeStage($project, 'TODO');
        $card = $this->makeCard($project, $stage);
        $this->users->active = ['member_user'];

        $this->patchJson('/api/kb/cards/' . $card->id . '/assign', [
            'assignee' => 'member_user',
            'kbc_version' => 1,
        ])->assertStatus(200);

        $activityCount = KbActivity::where('kbc_id', $card->id)->count();

        $this->patchJson('/api/kb/cards/' . $card->id . '/assign', [
            'assignee' => 'member_user',
            'kbc_version' => 2,
        ])->assertStatus(200);

        $this->assertCount(1, $this->notifications->created);
        $this->assertSame(2, $card->fresh()->kbc_version);
        $this->assertSame($activityCount, KbActivity::where('kbc_id', $card->id)->count());
    }

    public function test_self_assignment_sends_no_notification(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('N'));
        $stage = $this->makeStage($project, 'TODO');
        $card = $this->makeCard($project, $stage);
        $this->users->active = ['owner_user'];

        $this->patchJson('/api/kb/cards/' . $card->id . '/assign', [
            'assignee' => 'owner_user',
            'kbc_version' => 1,
        ])->assertStatus(200);

        $this->assertSame([], $this->notifications->created);
        $this->assertSame('owner_user', $card->fresh()->kbc_assignee);
        $this->assertSame(2, $card->fresh()->kbc_version);
        $this->assertTrue(KbActivity::where('kbc_id', $card->id)->where('kba_action', 'assigned')->exists());
    }

    public function test_stale_assignment_sends_no_notification(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('N'));
        $this->addMember($project, 'member_user', 'member');
        $stage = $this->makeStage($project, 'TODO');
        $card = $this->makeCard($project, $stage);
        $this->users->active = ['member_user'];

        $this->patchJson('/api/kb/cards/' . $card->id . '/assign', [
            'assignee' => 'member_user',
            'kbc_version' => 999,
        ])->assertStatus(409)
            ->assertJsonPath('errors.code', 'STALE_CARD');

        $this->assertSame([], $this->notifications->created);
        $this->assertNull($card->fresh()->kbc_assignee);
        $this->assertSame(1, $card->fresh()->kbc_version);
    }

    public function test_failed_and_unauthorized_assignment_send_no_notification(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('N'));
        $this->addMember($project, 'member_user', 'member');
        $this->addMember($project, 'viewer_user', 'viewer');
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
        $this->actingUser('viewer_user');
        $this->patchJson('/api/kb/cards/' . $card->id . '/assign', [
            'assignee' => 'member_user',
            'kbc_version' => 1,
        ])->assertStatus(403);

        $this->assertSame([], $this->notifications->created);
        $this->assertNull($card->fresh()->kbc_assignee);
        $this->assertSame(1, $card->fresh()->kbc_version);
    }

    public function test_notification_failure_does_not_undo_assignment_and_is_logged(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('N'));
        $this->addMember($project, 'member_user', 'member');
        $stage = $this->makeStage($project, 'TODO');
        $card = $this->makeCard($project, $stage);
        $this->users->active = ['member_user'];
        $this->notifications->fail = true;
        Log::spy();

        $this->patchJson('/api/kb/cards/' . $card->id . '/assign', [
            'assignee' => 'member_user',
            'kbc_version' => 1,
        ])->assertStatus(200);

        $this->assertSame('member_user', $card->fresh()->kbc_assignee);
        $this->assertSame(2, $card->fresh()->kbc_version);
        $this->assertSame([], $this->notifications->created);

        Log::shouldHaveReceived('error')->withArgs(function ($message, $context) use ($card) {
            return $message === 'Promasys assignment notification failed'
                && ($context['recipient'] ?? null) === 'member_user'
                && ($context['event'] ?? null) === 'assigned'
                && ($context['card_code'] ?? null) === $card->kbc_code;
        });
    }
}
