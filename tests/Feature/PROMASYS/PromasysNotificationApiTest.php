<?php

namespace Tests\Feature\PROMASYS;

use App\Models\PORTAL\PortalNotif;

class PromasysNotificationApiTest extends PromasysApiTestCase
{
    public function test_unauthenticated_returns_401(): void
    {
        $this->getJson('/api/kb/notifications')->assertStatus(401);
    }

    public function test_no_portal_access_returns_403(): void
    {
        $this->actingUser('notif_owner');
        $this->permissions->hasAppAccess = false;

        $this->getJson('/api/kb/notifications')->assertStatus(403);
    }

    public function test_returns_only_actor_promasys_notifications_and_read_state(): void
    {
        $actor = 'notif_actor';
        $this->actingUser($actor);
        $createdIds = [];

        try {
            $createdIds[] = $this->makeNotification($actor, 'Promasys/indexPromasys?project=1&card=1', 0)->id;
            $createdIds[] = $this->makeNotification($actor, 'Promasys/indexPromasys?project=1&card=2', 1)->id;
            $this->makeNotification($actor, 'ams/approvalAction/token/token', 0);
            $this->makeNotification('notif_other', 'Promasys/indexPromasys?project=1&card=3', 0);

            $response = $this->getJson('/api/kb/notifications')
                ->assertStatus(200)
                ->assertJsonCount(2, 'data.notifications')
                ->assertJsonPath('data.unread_count', 1)
                ->json('data');

            $unread = collect($response['notifications'])->firstWhere('id', $createdIds[0]);

            $this->assertFalse($unread['is_read']);
            $this->assertSame('Promasys/indexPromasys?project=1&card=1', $unread['action_url']);

            $this->postJson('/api/kb/notifications/' . $createdIds[0] . '/read')
                ->assertStatus(200);

            $this->getJson('/api/kb/notifications')
                ->assertStatus(200)
                ->assertJsonPath('data.unread_count', 0);

            $this->postJson('/api/kb/notifications/read-all')
                ->assertStatus(200);

            $this->getJson('/api/kb/notifications')
                ->assertStatus(200)
                ->assertJsonPath('data.unread_count', 0);
        } finally {
            PortalNotif::whereIn('pnm_to_users', [$actor, 'notif_other'])
                ->where('pnm_action_url', 'like', '%Promasys/%')
                ->delete();
            PortalNotif::where('pnm_to_users', $actor)
                ->where('pnm_action_url', 'like', 'ams/%')
                ->delete();
        }
    }

    public function test_mark_read_rejects_another_users_notification(): void
    {
        $actor = 'notif_actor_two';
        $other = 'notif_other_two';
        $this->actingUser($actor);
        $notification = null;

        try {
            $notification = $this->makeNotification($other, 'Promasys/indexPromasys?project=1&card=9', 0);

            $this->postJson('/api/kb/notifications/' . $notification->id . '/read')
                ->assertStatus(404);
        } finally {
            if ($notification) {
                PortalNotif::where('id', $notification->id)->delete();
            }
        }
    }

    protected function makeNotification(string $recipient, string $actionUrl, int $isRead): PortalNotif
    {
        return PortalNotif::create([
            'p_u_username' => 'system',
            'pnm_to_users' => $recipient,
            'pnm_title' => 'Promasys notification',
            'pnm_content' => 'Notification content',
            'pnm_action_url' => $actionUrl,
            'pnm_hash_id_location' => null,
            'pnm_start_date' => now(),
            'pnm_end_date' => null,
            'pnm_is_read' => $isRead,
            'pnm_notif_loc' => 'portal',
        ]);
    }
}
