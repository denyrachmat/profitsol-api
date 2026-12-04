<?php

namespace App\Services\TICKETING;

use App\Models\TICKETING\Ticket;
use App\Models\TICKETING\TicketMessage;
use Illuminate\Support\Facades\DB;

class TicketMessageService
{
    public function __construct(protected TicketEventService $events)
    {
    }

    public function add(Ticket $ticket, string $actor, array $data): TicketMessage
    {
        return DB::connection('sqlsrv_kanban')->transaction(function () use ($ticket, $actor, $data) {
            $isRequester = $actor === $ticket->tktt_requester;
            $visibility = $isRequester ? 'public' : ($data['tktm_visibility'] ?? 'public');

            $message = TicketMessage::create([
                'tktt_id' => $ticket->id,
                'tktm_author' => $actor,
                'tktm_author_type' => $isRequester ? 'requester' : 'agent',
                'tktm_visibility' => $visibility,
                'tktm_channel' => $data['tktm_channel'] ?? 'web',
                'tktm_body' => trim((string) $data['tktm_body']),
                'tktm_external_message_id' => $data['tktm_external_message_id'] ?? null,
            ]);

            $changes = [];
            $before = [];
            $after = [];

            if (!$isRequester && $visibility === 'public' && $ticket->tktt_first_response_at === null) {
                $changes['tktt_first_response_at'] = now();
                $before['first_response_at'] = null;
                $after['first_response_at'] = $changes['tktt_first_response_at'];
            }

            if ($isRequester && $ticket->tktt_status === 'pending') {
                $changes['tktt_status'] = 'open';
                $before['status'] = 'pending';
                $after['status'] = 'open';
            }

            if ($changes !== []) {
                $changes['updated_at'] = now();
                $changes['tktt_version'] = (int) $ticket->tktt_version + 1;
                $changes['updated_by'] = $actor;
                Ticket::where('id', $ticket->id)->update($changes);
            } else {
                Ticket::where('id', $ticket->id)->update(['updated_at' => now()]);
            }

            $fresh = Ticket::findOrFail($ticket->id);

            $this->events->record(
                $fresh,
                $actor,
                $visibility === 'internal_note' ? 'internal_note_added' : 'message_added',
                $before ?: null,
                $after ?: null,
                ['message_id' => (int) $message->id]
            );

            return $message->refresh();
        });
    }
}
