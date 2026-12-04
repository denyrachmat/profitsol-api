<?php

namespace App\Services\TICKETING;

use App\Models\PROMASYS\KbCard;
use App\Models\TICKETING\Ticket;
use App\Models\TICKETING\TicketCardLink;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Promasys is the source of truth for a linked ticket's work status and
 * execution fields. This service pushes card changes back onto the ticket so
 * the ticket follows the board (and closing/archiving the card closes the
 * ticket) instead of requiring the user to act in both systems.
 */
class TicketCardSyncService
{
    public function __construct(protected TicketEventService $events)
    {
    }

    public function syncTicketFromCard(KbCard $card, string $actor = 'Promasys'): ?Ticket
    {
        $link = TicketCardLink::where('kbc_id', $card->id)->first();

        if (!$link) {
            return null;
        }

        $ticket = Ticket::find($link->tktt_id);

        if (!$ticket) {
            return null;
        }

        $card->loadMissing('stage');

        $changes = [];
        $before = [];
        $after = [];

        $targetStatus = $this->mapCardToTicketStatus($card);

        if ($targetStatus !== null && $targetStatus !== $ticket->tktt_status) {
            $changes['tktt_status'] = $targetStatus;
            $before['status'] = $ticket->tktt_status;
            $after['status'] = $targetStatus;

            // Maintain the status timestamps / reopen counter.
            if ($targetStatus === 'resolved') {
                $changes['tktt_resolved_at'] = now();
            } elseif ($targetStatus === 'closed') {
                $changes['tktt_closed_at'] = $ticket->tktt_closed_at ?: now();
            } elseif (in_array($targetStatus, ['open', 'pending', 'new', 'reopened'], true)
                && in_array($ticket->tktt_status, ['resolved', 'closed'], true)) {
                $changes['tktt_resolved_at'] = null;
                $changes['tktt_closed_at'] = null;
                $changes['tktt_reopened_count'] = (int) $ticket->tktt_reopened_count + 1;
            }
        }

        // Execution fields are Promasys-owned once linked.
        if ($card->kbc_assignee !== null && $card->kbc_assignee !== $ticket->tktt_assignee) {
            $changes['tktt_assignee'] = $card->kbc_assignee;
            $before['assignee'] = $ticket->tktt_assignee;
            $after['assignee'] = $card->kbc_assignee;
        }

        if ($card->kbc_priority !== null && $card->kbc_priority !== $ticket->tktt_priority) {
            $changes['tktt_priority'] = $card->kbc_priority;
            $before['priority'] = $ticket->tktt_priority;
            $after['priority'] = $card->kbc_priority;
        }

        $cardDueDate = $card->kbc_due_date?->toDateString();
        $ticketDueDate = $ticket->tktt_resolution_due_at?->toDateString();

        if ($cardDueDate !== $ticketDueDate) {
            $changes['tktt_resolution_due_at'] = $card->kbc_due_date;
            $changes['tktt_due_source'] = 'promasys';
            $before['resolution_due_at'] = $ticket->tktt_resolution_due_at;
            $after['resolution_due_at'] = $cardDueDate;
        }

        if ($changes === []) {
            return $ticket;
        }

        try {
            DB::connection('sqlsrv_kanban')->transaction(function () use ($ticket, $changes, $before, $after, $actor, $card) {
                $ticket->update(array_merge($changes, [
                    'updated_by' => $actor,
                    'updated_at' => now(),
                    'tktt_version' => (int) $ticket->tktt_version + 1,
                ]));

                $this->events->record($ticket, $actor, 'card_synced', $before, $after, [
                    'card_id' => (int) $card->id,
                ]);
            });
        } catch (\Throwable $e) {
            Log::warning('Ticketing: card -> ticket sync failed', [
                'card_id' => (int) $card->id,
                'ticket_id' => (int) $ticket->id,
                'error' => $e->getMessage(),
            ]);

            return $ticket;
        }

        return $ticket->refresh();
    }

    public function mapCardToTicketStatus(KbCard $card): ?string
    {
        if ($card->kbc_status === 'archived') {
            return 'closed';
        }

        if ($card->kbc_status === 'cancelled') {
            return 'cancelled';
        }

        if ($card->kbc_status !== 'active') {
            return null;
        }

        $type = strtolower((string) ($card->stage?->kbs_type ?? ''));
        $map = (array) config('ticketing.promasys_status_map', []);

        return $map[$type] ?? null;
    }

    /**
     * Safety net: align every linked ticket with its card.
     *
     * @return int number of tickets updated
     */
    public function reconcileAll(): int
    {
        $updated = 0;

        TicketCardLink::query()
            ->with('card.stage')
            ->orderBy('id')
            ->chunk(200, function ($links) use (&$updated) {
                foreach ($links as $link) {
                    $card = $link->card;

                    if (!$card) {
                        continue;
                    }

                    $ticket = Ticket::find($link->tktt_id);

                    if (!$ticket) {
                        continue;
                    }

                    $beforeStatus = $ticket->tktt_status;
                    $result = $this->syncTicketFromCard($card, 'Promasys');

                    if ($result && $result->tktt_status !== $beforeStatus) {
                        $updated++;
                    }
                }
            });

        return $updated;
    }
}
