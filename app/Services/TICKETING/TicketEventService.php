<?php

namespace App\Services\TICKETING;

use App\Models\TICKETING\Ticket;
use App\Models\TICKETING\TicketEvent;

class TicketEventService
{
    public function record(
        Ticket $ticket,
        string $actor,
        string $action,
        ?array $before = null,
        ?array $after = null,
        ?array $meta = null
    ): TicketEvent {
        return TicketEvent::create([
            'tktt_id' => $ticket->id,
            'tkte_actor' => $actor,
            'tkte_action' => $action,
            'tkte_before' => $before,
            'tkte_after' => $after,
            'tkte_meta' => $meta,
        ]);
    }
}
