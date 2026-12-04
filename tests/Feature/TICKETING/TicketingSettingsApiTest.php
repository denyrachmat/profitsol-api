<?php

namespace Tests\Feature\TICKETING;

use App\Models\TICKETING\Ticket;
use App\Models\TICKETING\TicketCategory;
use App\Models\TICKETING\TicketPriority;
use App\Models\TICKETING\TicketQueue;
use Database\Seeders\TicketingSeeder;
use Tests\Feature\PROMASYS\PromasysApiTestCase;

class TicketingSettingsApiTest extends PromasysApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(TicketingSeeder::class);
        config(['ticketing.admin_usernames' => ['ticket_admin']]);
    }

    public function test_category_management_requires_admin(): void
    {
        $code = $this->uniqueCode('CAT');
        $payload = $this->categoryPayload($code);

        $this->actingUser('request_user');
        $this->postJson('/api/ticketing/categories', $payload)->assertStatus(403);

        $this->actingUser('ticket_admin');
        $this->postJson('/api/ticketing/categories', $payload)
            ->assertStatus(200)
            ->assertJsonPath('data.code', $code)
            ->assertJsonPath('data.name', 'Hardware');
    }

    public function test_category_can_be_updated_and_deactivated(): void
    {
        $this->actingUser('ticket_admin');

        $category = $this->postJson('/api/ticketing/categories', $this->categoryPayload($this->uniqueCode('CAT')))
            ->assertStatus(200)
            ->json('data');

        $this->patchJson('/api/ticketing/categories/' . $category['id'], [
            'tktc_name' => 'Hardware Support',
            'tktc_is_active' => true,
        ])->assertStatus(200)
            ->assertJsonPath('data.name', 'Hardware Support');

        $this->deleteJson('/api/ticketing/categories/' . $category['id'])
            ->assertStatus(200)
            ->assertJsonPath('data.is_active', false);
    }

    public function test_priority_management_and_single_default(): void
    {
        $this->actingUser('ticket_admin');

        $this->postJson('/api/ticketing/priorities', [
            'tktp_code' => 'urgent',
            'tktp_name' => 'Urgent',
            'tktp_order' => 0,
            'tktp_is_default' => true,
            'tktp_response_hours' => 1,
            'tktp_resolution_hours' => 4,
            'tktp_color' => 'red',
        ])->assertStatus(200)
            ->assertJsonPath('data.code', 'urgent')
            ->assertJsonPath('data.is_default', true);

        $this->assertSame(1, TicketPriority::where('tktp_is_default', true)->count());
        $this->assertFalse((bool) TicketPriority::where('tktp_code', 'medium')->value('tktp_is_default'));
    }

    public function test_ticketing_admins_can_be_added_and_removed(): void
    {
        $this->actingUser('ticket_admin');

        $this->getJson('/api/ticketing/admins')
            ->assertStatus(200)
            ->assertJsonPath('data.env.0', 'ticket_admin');

        $this->postJson('/api/ticketing/admins', [
            'username' => 'ticket_admin_2',
        ])->assertStatus(200);

        $this->postJson('/api/ticketing/admins', [
            'username' => 'ticket_admin_2',
        ])->assertStatus(422);

        $this->actingUser('ticket_admin_2');
        $this->getJson('/api/ticketing/categories')->assertStatus(200);

        $this->actingUser('ticket_admin');
        $this->deleteJson('/api/ticketing/admins/ticket_admin')->assertStatus(422);
        $this->deleteJson('/api/ticketing/admins/ticket_admin_2')->assertStatus(200);

        $this->actingUser('ticket_admin_2');
        $this->getJson('/api/ticketing/categories')->assertStatus(403);
    }

    public function test_sla_dates_and_manual_needed_by_date(): void
    {
        $this->actingUser('request_user');

        $sla = $this->postJson('/api/ticketing/tickets', [
            'tktt_subject' => 'SLA ticket',
            'tktt_priority' => 'high',
        ])->assertStatus(200)->json('data');

        $this->assertNotNull($sla['first_response_due_at']);
        $this->assertNotNull($sla['resolution_due_at']);
        $this->assertSame('sla', $sla['due_source']);

        $manual = $this->postJson('/api/ticketing/tickets', [
            'tktt_subject' => 'Manual date ticket',
            'tktt_priority' => 'high',
            'tktt_resolution_due_at' => '2026-12-31',
        ])->assertStatus(200)->json('data');

        $this->assertSame('manual', $manual['due_source']);
        $this->assertNotNull($manual['resolution_due_at']);
    }

    public function test_category_with_promasys_mapping_creates_card_without_approval(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('T'));
        $stage = $this->makeStage($project, 'TODO');

        $this->actingUser('ticket_admin');
        $category = $this->postJson('/api/ticketing/categories', array_merge(
            $this->categoryPayload($this->uniqueCode('CAT')),
            [
                'promasys_project_id' => $project->id,
                'promasys_stage_id' => $stage->id,
            ]
        ))->assertStatus(200)->json('data');

        $this->actingUser('request_user');
        $ticket = $this->postJson('/api/ticketing/tickets', [
            'tktt_subject' => 'Printer is broken',
            'tktt_category' => $category['code'],
            'tktt_priority' => 'medium',
        ])->assertStatus(200)
            ->assertJsonPath('data.status', 'open')
            ->assertJsonPath('data.category_info.code', $category['code'])
            ->json('data');

        $this->assertNotNull($ticket['card_link']);
        $this->assertSame((int) $stage->id, (int) Ticket::findOrFail($ticket['id'])->cardLink->card->kbs_id);
    }

    public function test_final_approval_callback_assigns_and_creates_card(): void
    {
        $this->actingUser('owner_user');
        $project = $this->makeProject('owner_user', $this->uniqueCode('A'));
        $stage = $this->makeStage($project, 'TODO');

        $this->actingUser('ticket_admin');
        $category = $this->postJson('/api/ticketing/categories', array_merge(
            $this->categoryPayload($this->uniqueCode('CAT')),
            [
                'web_amsm_id' => 123,
                'promasys_project_id' => $project->id,
                'promasys_stage_id' => $stage->id,
            ]
        ))->assertStatus(200)->json('data');

        $this->actingUser('request_user');
        $ticket = $this->postJson('/api/ticketing/tickets', [
            'tktt_subject' => 'Approval ticket',
            'tktt_category' => $category['code'],
            'tktt_priority' => 'high',
        ])->assertStatus(200)
            ->assertJsonPath('data.status', 'waiting_approval')
            ->json('data');

        config(['ticketing.callback_key' => 'test-callback-key']);

        $this->postJson('/api/ticketing/approval-callback', [
            'ticket_id' => $ticket['id'],
            'approval' => ['status' => 'approve', 'username' => 'it_manager'],
        ], [
            'X-Ticketing-Key' => 'test-callback-key',
        ])->assertStatus(200);

        $this->assertDatabaseHas('tkt_ticket_mstr', [
            'id' => $ticket['id'],
            'tktt_status' => 'open',
            'tktt_approval_status' => 'approved',
        ], 'sqlsrv_kanban');

        $this->assertDatabaseHas('tkt_card_link', [
            'tktt_id' => $ticket['id'],
        ], 'sqlsrv_kanban');
    }

    protected function categoryPayload(string $code): array
    {
        return [
            'tktc_code' => $code,
            'tktc_name' => 'Hardware',
            'queue_id' => TicketQueue::where('tktq_code', 'GENERAL')->value('id'),
            'tktc_is_active' => true,
        ];
    }
}
