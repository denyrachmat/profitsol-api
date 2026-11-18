<?php

namespace Tests\Feature\PROMASYS;

class PromasysNotificationDispatchTest extends PromasysApiTestCase
{
    public function test_assignment_creates_in_app_and_email_notifications(): void
    {
        $this->actingUser('owner_user');
        $this->users->active = ['member_user'];
        $project = $this->makeProject('owner_user', $this->uniqueCode('N'));
        $stage = $this->makeStage($project, 'TODO');
        $this->addMember($project, 'member_user', 'member');
        $card = $this->makeCard($project, $stage);

        $this->patchJson('/api/kb/cards/' . $card->id . '/assign', [
            'assignee' => 'member_user',
            'kbc_version' => $card->kbc_version,
        ])->assertStatus(200);

        $this->assertCount(1, $this->notifications->created);
        $this->assertSame('member_user', $this->notifications->created[0]['pnm_to_users']);
        $this->assertStringContainsString(
            'project=' . $project->id,
            $this->notifications->created[0]['pnm_action_url']
        );

        $this->assertCount(1, $this->notificationMailer->sent);
        $this->assertSame('member_user', $this->notificationMailer->sent[0]['recipient']);
        $this->assertStringContainsString(
            'card=' . $card->id,
            $this->notificationMailer->sent[0]['link']
        );
    }

    public function test_comment_notifies_assignee_and_reporter_excluding_actor(): void
    {
        $this->actingUser('member_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('N'));
        $stage = $this->makeStage($project, 'TODO');
        $this->addMember($project, 'member_user', 'member');
        $this->addMember($project, 'reporter_user', 'member');
        $card = $this->makeCard($project, $stage, [
            'kbc_assignee' => 'owner_user',
            'kbc_reporter' => 'reporter_user',
        ]);

        $this->postJson('/api/kb/cards/' . $card->id . '/comments', [
            'body' => 'Please check this update.',
        ])->assertStatus(200);

        $recipients = array_column($this->notifications->created, 'pnm_to_users');
        sort($recipients);

        $this->assertSame(['owner_user', 'reporter_user'], $recipients);
        $this->assertCount(2, $this->notificationMailer->sent);
        $this->assertNotContains(
            'member_user',
            array_column($this->notificationMailer->sent, 'recipient')
        );
    }

    public function test_comment_does_not_notify_the_actor_when_they_are_also_assignee(): void
    {
        $this->actingUser('member_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('N'));
        $stage = $this->makeStage($project, 'TODO');
        $this->addMember($project, 'member_user', 'member');
        $card = $this->makeCard($project, $stage, [
            'kbc_assignee' => 'member_user',
            'kbc_reporter' => 'member_user',
        ]);

        $this->postJson('/api/kb/cards/' . $card->id . '/comments', [
            'body' => 'Self note.',
        ])->assertStatus(200);

        $this->assertCount(0, $this->notifications->created);
        $this->assertCount(0, $this->notificationMailer->sent);
    }
}
