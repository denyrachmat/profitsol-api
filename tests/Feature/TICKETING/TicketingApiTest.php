<?php

namespace Tests\Feature\TICKETING;

use App\Models\PROMASYS\KbCard;
use App\Models\TICKETING\Ticket;
use App\Models\TICKETING\TicketCardLink;
use App\Models\TICKETING\TicketCategory;
use App\Services\TICKETING\TicketService;
use Database\Seeders\TicketingSeeder;
use Tests\Feature\PROMASYS\PromasysApiTestCase;

class TicketingApiTest extends PromasysApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(TicketingSeeder::class);
    }

    public function test_unauthenticated_returns_401(): void
    {
        $this->getJson('/api/ticketing/tickets')->assertStatus(401);
    }

    public function test_ticket_can_be_created_with_initial_message(): void
    {
        $this->actingUser('request_user');

        $response = $this->postJson('/api/ticketing/tickets', [
            'tktt_subject' => 'VPN access request',
            'tktt_description' => 'Please enable VPN access.',
            'tktt_priority' => 'high',
            'tktt_category' => 'access',
        ])->assertStatus(200)
            ->assertJsonPath('data.status', 'open')
            ->assertJsonPath('data.requester', 'request_user')
            ->assertJsonPath('data.subject', 'VPN access request')
            ->assertJsonCount(1, 'data.messages')
            ->json('data');

        $this->assertStringStartsWith('TKT-', $response['number']);
        $this->assertSame('public', $response['messages'][0]['visibility']);
        $this->assertSame('requester', $response['messages'][0]['author_type']);
        $this->assertTrue($response['can_delete']);
    }

    public function test_ticket_creation_notifies_requester(): void
    {
        $this->actingUser('request_user');

        $this->postJson('/api/ticketing/tickets', [
            'tktt_subject' => 'Notify requester',
            'tktt_priority' => 'medium',
        ])->assertStatus(200);

        $this->assertCount(1, $this->notifications->created);
        $this->assertSame('request_user', $this->notifications->created[0]['pnm_to_users']);
        $this->assertCount(1, $this->notificationMailer->sent);
        $this->assertSame('request_user', $this->notificationMailer->sent[0]['recipient']);
    }

    public function test_idempotency_key_returns_the_same_ticket(): void
    {
        $this->actingUser('request_user');

        $first = $this->postJson('/api/ticketing/tickets', [
            'tktt_subject' => 'CMS intake ticket',
            'tktt_channel' => 'cms',
        ], [
            'Idempotency-Key' => 'cms-submission-1',
        ])->assertStatus(200)->json('data');

        $second = $this->postJson('/api/ticketing/tickets', [
            'tktt_subject' => 'CMS intake ticket',
            'tktt_channel' => 'cms',
        ], [
            'Idempotency-Key' => 'cms-submission-1',
        ])->assertStatus(200)->json('data');

        $this->assertSame($first['id'], $second['id']);
        $this->assertSame(1, Ticket::where('tktt_source_ref', 'cms-submission-1')->count());
    }

    public function test_requester_can_soft_delete_ticket(): void
    {
        $this->actingUser('request_user');
        $ticket = $this->postJson('/api/ticketing/tickets', [
            'tktt_subject' => 'Delete this ticket',
        ])->assertStatus(200)->json('data');

        $this->deleteJson('/api/ticketing/tickets/' . $ticket['id'] . '?tktt_version=' . $ticket['version'])
            ->assertStatus(200);

        $this->assertSoftDeleted('tkt_ticket_mstr', [
            'id' => $ticket['id'],
        ], 'sqlsrv_kanban');

        $this->getJson('/api/ticketing/tickets/' . $ticket['id'])->assertStatus(404);

        $items = $this->getJson('/api/ticketing/tickets')->assertStatus(200)->json('data.items');
        $this->assertNotContains($ticket['id'], array_column($items, 'id'));
        $this->assertSame(0, Ticket::where('id', $ticket['id'])->count());
    }

    public function test_assignee_can_soft_delete_ticket(): void
    {
        $this->actingUser('request_user');
        $ticket = $this->postJson('/api/ticketing/tickets', [
            'tktt_subject' => 'Assignee delete test',
        ])->assertStatus(200)->json('data');

        $model = Ticket::findOrFail($ticket['id']);
        $model->tktt_assignee = 'agent_user';
        $model->save();

        $this->actingUser('agent_user');
        $this->deleteJson('/api/ticketing/tickets/' . $ticket['id'] . '?tktt_version=' . $model->tktt_version)
            ->assertStatus(200);

        $this->assertSoftDeleted('tkt_ticket_mstr', [
            'id' => $ticket['id'],
        ], 'sqlsrv_kanban');
    }

    public function test_other_users_cannot_delete_ticket(): void
    {
        $this->actingUser('request_user');
        $ticket = $this->postJson('/api/ticketing/tickets', [
            'tktt_subject' => 'Forbidden delete test',
        ])->assertStatus(200)->json('data');

        $this->actingUser('other_user');
        $this->deleteJson('/api/ticketing/tickets/' . $ticket['id'] . '?tktt_version=' . $ticket['version'])
            ->assertStatus(403);

        $this->assertNotSoftDeleted('tkt_ticket_mstr', [
            'id' => $ticket['id'],
        ], 'sqlsrv_kanban');
    }

    public function test_delete_rejects_stale_version(): void
    {
        $this->actingUser('request_user');
        $ticket = $this->postJson('/api/ticketing/tickets', [
            'tktt_subject' => 'Stale delete test',
        ])->assertStatus(200)->json('data');

        $this->patchJson('/api/ticketing/tickets/' . $ticket['id'], [
            'tktt_priority' => 'high',
            'tktt_version' => $ticket['version'],
        ])->assertStatus(200);

        $this->deleteJson('/api/ticketing/tickets/' . $ticket['id'] . '?tktt_version=' . $ticket['version'])
            ->assertStatus(409)
            ->assertJsonPath('errors.code', 'STALE_TICKET');
    }

    public function test_ticket_status_update_and_stale_version(): void
    {
        $this->actingUser('request_user');

        $ticket = $this->postJson('/api/ticketing/tickets', [
            'tktt_subject' => 'Status test',
        ])->assertStatus(200)->json('data');

        $this->patchJson('/api/ticketing/tickets/' . $ticket['id'], [
            'tktt_status' => 'open',
            'tktt_version' => $ticket['version'],
        ])->assertStatus(200)
            ->assertJsonPath('data.status', 'open')
            ->assertJsonPath('data.version', $ticket['version'] + 1);

        $this->patchJson('/api/ticketing/tickets/' . $ticket['id'], [
            'tktt_status' => 'closed',
            'tktt_version' => $ticket['version'],
        ])->assertStatus(409)
            ->assertJsonPath('errors.code', 'STALE_TICKET');
    }

    public function test_internal_notes_are_hidden_from_requester(): void
    {
        $this->actingUser('request_user');
        $ticket = $this->postJson('/api/ticketing/tickets', [
            'tktt_subject' => 'Internal note test',
        ])->assertStatus(200)->json('data');

        $this->actingUser('agent_user');
        $this->postJson('/api/ticketing/tickets/' . $ticket['id'] . '/messages', [
            'tktm_body' => 'Internal investigation note.',
            'tktm_visibility' => 'internal_note',
        ])->assertStatus(200);

        $this->actingUser('request_user');
        $this->getJson('/api/ticketing/tickets/' . $ticket['id'])
            ->assertStatus(200)
            ->assertJsonMissing(['body' => 'Internal investigation note.']);
    }

    public function test_ticket_can_create_and_link_a_promasys_card(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('T'));
        $stage = $this->makeStage($project, 'TODO');

        $ticket = $this->postJson('/api/ticketing/tickets', [
            'tktt_subject' => 'Engineering fix needed',
            'tktt_description' => 'Please investigate the failure.',
            'tktt_priority' => 'high',
        ])->assertStatus(200)->json('data');

        $this->postJson('/api/ticketing/tickets/' . $ticket['id'] . '/link-card', [
            'project_id' => $project->id,
            'stage_id' => $stage->id,
        ])->assertStatus(200)
            ->assertJsonPath('data.ticket.card_link.project_id', (int) $project->id)
            ->assertJsonPath('data.ticket.card_link.card_title', 'Engineering fix needed');

        $this->assertDatabaseHas('tkt_card_link', [
            'tktt_id' => $ticket['id'],
            'kbp_id' => $project->id,
        ], 'sqlsrv_kanban');

        $this->assertSame(1, Ticket::where('id', $ticket['id'])->first()->cardLink()->count());
    }

    public function test_cms_edit_updates_linked_ticket_without_creating_another(): void
    {
        $this->actingUser('request_user');

        $created = $this->postJson('/api/ticketing/tickets', [
            'tktt_subject' => 'Original CMS subject',
            'tktt_description' => 'Original CMS description',
            'tktt_priority' => 'low',
            'tktt_category' => 'access',
        ])->assertStatus(200)->json('data');

        $updated = app(TicketService::class)->updateFromCms(
            Ticket::findOrFail($created['id']),
            'request_user',
            [
                'tktt_subject' => 'Edited CMS subject',
                'tktt_description' => 'Edited CMS description',
                'tktt_priority' => 'critical',
                'tktt_category' => 'incident',
            ]
        );

        $this->assertSame($created['id'], (int) $updated->id);
        $this->assertSame('Edited CMS subject', $updated->tktt_subject);
        $this->assertSame('Edited CMS description', $updated->tktt_description);
        $this->assertSame('critical', $updated->tktt_priority);
        $this->assertSame('incident', $updated->tktt_category);
        $this->assertSame((int) $created['version'] + 1, (int) $updated->tktt_version);
        $this->assertSame(0, Ticket::where('tktt_subject', 'Original CMS subject')->count());
        $this->assertSame(1, Ticket::where('tktt_subject', 'Edited CMS subject')->count());
        $this->assertSame(
            1,
            $updated->messages()->where('tktm_author_type', 'system')->count()
        );
    }

    public function test_cms_delete_cancels_linked_ticket_with_audit(): void
    {
        $this->actingUser('request_user');

        $created = $this->postJson('/api/ticketing/tickets', [
            'tktt_subject' => 'Ticket to cancel from CMS',
            'tktt_priority' => 'medium',
        ])->assertStatus(200)->json('data');

        $ticket = Ticket::findOrFail($created['id']);
        $cancelled = app(TicketService::class)->cancelFromCms(
            $ticket,
            'request_user',
            'CMS form submission deleted. Ticket cancelled automatically.'
        );

        $this->assertSame('cancelled', $cancelled->tktt_status);
        $this->assertNotNull($cancelled->tktt_closed_at);
        $this->assertSame((int) $created['version'] + 1, (int) $cancelled->tktt_version);
        $this->assertSame(
            1,
            $cancelled->messages()->where('tktm_author_type', 'system')->count()
        );
        $this->assertDatabaseHas('tkt_event_hist', [
            'tktt_id' => $ticket->id,
            'tkte_action' => 'source_cancelled',
        ], 'sqlsrv_kanban');
    }

    public function test_ticketing_notification_links_to_index_ticketing(): void
    {
        $this->actingUser('request_user');

        $ticket = $this->postJson('/api/ticketing/tickets', [
            'tktt_subject' => 'Notification link',
        ])->assertStatus(200)->json('data');

        $this->assertSame(
            'Ticketing/indexTicketing?ticket=' . $ticket['id'],
            $this->notifications->created[0]['pnm_action_url']
        );
    }

    public function test_category_promasys_link_creates_updates_and_cancels_card(): void
    {
        $this->actingUser('request_user');
        $project = $this->makeProject('request_user', $this->uniqueCode('L'));
        $stage = $this->makeStage($project, 'TODO');

        $category = TicketCategory::create([
            'tktc_code' => 'linked_' . strtolower($this->uniqueCode('C')),
            'tktc_name' => 'Linked category',
            'tktc_is_active' => true,
            'tktc_kbp_id' => $project->id,
            'tktc_kbs_id' => $stage->id,
            'created_by' => 'request_user',
            'updated_by' => 'request_user',
        ]);

        $ticket = $this->postJson('/api/ticketing/tickets', [
            'tktt_subject' => 'Auto linked card',
            'tktt_priority' => 'high',
            'tktt_category' => $category->tktc_code,
        ])->assertStatus(200)->json('data');

        $link = TicketCardLink::where('tktt_id', $ticket['id'])->first();
        $this->assertNotNull($link);

        $card = KbCard::findOrFail($link->kbc_id);
        $this->assertSame('Auto linked card', $card->kbc_title);
        $this->assertSame('high', $card->kbc_priority);

        $model = Ticket::findOrFail($ticket['id']);
        app(TicketService::class)->update($model, 'request_user', [
            'tktt_priority' => 'critical',
        ], (int) $model->tktt_version);

        $this->assertSame('critical', $card->refresh()->kbc_priority);

        $fresh = Ticket::findOrFail($ticket['id']);
        app(TicketService::class)->delete($fresh, 'request_user', (int) $fresh->tktt_version);

        $this->assertSame('cancelled', $card->refresh()->kbc_status);
    }
}
