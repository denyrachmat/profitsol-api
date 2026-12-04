<?php

namespace App\Services\TICKETING;

use App\Models\AMS\ApprovalMaster;
use App\Models\TICKETING\Ticket;
use App\Services\PROMASYS\PromasysNotificationMailer;
use App\Services\PROMASYS\PromasysNotificationStore;
use App\Support\AMS\ApprovalContentRenderer;
use Illuminate\Support\Facades\Log;

class TicketNotificationService
{
    public function __construct(
        protected PromasysNotificationStore $store,
        protected PromasysNotificationMailer $mailer
    ) {
    }

    public function notifyCreated(Ticket $ticket, string $actor): int
    {
        return $this->notifyMany(
            [$ticket->tktt_requester],
            'Ticketing: Ticket ' . $ticket->tktt_number . ' created',
            $this->ticketSummary($ticket),
            $ticket,
            $actor,
            'ticketing-created-' . $ticket->id
        );
    }

    public function notifyApprovalRequested(Ticket $ticket, string $actor): int
    {
        $recipients = array_values(array_unique(array_filter(array_merge(
            [(string) $ticket->tktt_requester],
            $this->currentApprovers($ticket)
        ))));

        $workflow = $this->approvalWorkflow($ticket);
        $template = (string) (
            $workflow?->apprvSet?->amssd_content
            ?: $workflow?->ams_content
            ?: ''
        );

        $subject = $workflow?->ams_title
            ? 'Approval required: ' . $workflow->ams_title . ' - ' . $ticket->tktt_number
            : 'Ticketing: Approval required for ' . $ticket->tktt_number;

        return $this->notifyMany(
            $recipients,
            $subject,
            $this->approvalFallbackContent($ticket),
            $ticket,
            $actor,
            'ticketing-approval-requested-' . $ticket->id . '-' . (int) $ticket->tktt_version,
            fn (string $recipient) => $this->renderApprovalContent($ticket, $template, $recipient)
        );
    }

    public function notifyApprovalResult(Ticket $ticket, string $status, ?string $actor): int
    {
        $recipients = array_merge(
            [(string) $ticket->tktt_requester],
            $ticket->tktt_assignee ? [(string) $ticket->tktt_assignee] : []
        );

        return $this->notifyMany(
            $recipients,
            'Ticketing: Ticket ' . $ticket->tktt_number . ' ' . $status,
            $this->ticketSummary($ticket) . "\n\nApproval result: " . $status . '.',
            $ticket,
            $actor ?: 'AMS',
            'ticketing-approval-result-' . $ticket->id . '-' . $status . '-' . (int) $ticket->tktt_version
        );
    }

    public function notifyAssigned(Ticket $ticket, string $actor, ?string $assignee): int
    {
        $assignee = trim((string) $assignee);

        if ($assignee === '' || $assignee === $actor) {
            return 0;
        }

        return $this->notifyMany(
            [$assignee],
            'Ticketing: Ticket ' . $ticket->tktt_number . ' assigned',
            $this->ticketSummary($ticket) . "\n\nAssigned by: " . $actor,
            $ticket,
            $actor,
            'ticketing-assigned-' . $ticket->id . '-' . (int) $ticket->tktt_version . '-' . $assignee
        );
    }

    protected function notifyMany(
        array $recipients,
        string $subject,
        string $content,
        Ticket $ticket,
        string $actor,
        string $idempotencyBase,
        ?callable $contentResolver = null
    ): int {
        $recipients = array_values(array_unique(array_filter(array_map(
            fn ($recipient) => trim((string) $recipient),
            $recipients
        ), fn ($recipient) => $recipient !== '')));

        $sent = 0;
        $link = 'Ticketing/indexTicketing?ticket=' . (int) $ticket->id;

        foreach ($recipients as $recipient) {
            $body = $contentResolver ? (string) $contentResolver($recipient) : $content;

            if (trim($body) === '') {
                $body = $content;
            }

            try {
                $this->store->create([
                    'p_u_username' => $actor,
                    'pnm_to_users' => $recipient,
                    'pnm_title' => $subject,
                    'pnm_content' => $body,
                    'pnm_action_url' => $link,
                    'pnm_hash_id_location' => null,
                    'pnm_start_date' => now(),
                    'pnm_end_date' => null,
                    'pnm_notif_loc' => 'portal',
                ]);
                $sent++;
            } catch (\Throwable $e) {
                Log::error('Ticketing in-app notification failed', [
                    'ticket_id' => (int) $ticket->id,
                    'recipient' => $recipient,
                    'error' => $e->getMessage(),
                ]);
            }

            try {
                $this->mailer->send(
                    $recipient,
                    $subject,
                    $body,
                    $link,
                    $idempotencyBase . '-' . $recipient
                );
            } catch (\Throwable $e) {
                Log::error('Ticketing notification email failed', [
                    'ticket_id' => (int) $ticket->id,
                    'recipient' => $recipient,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $sent;
    }

    protected function approvalWorkflow(Ticket $ticket): ?ApprovalMaster
    {
        $workflowId = (int) ($ticket->tktt_approval_amsm_id ?? 0);

        if ($workflowId <= 0) {
            return null;
        }

        try {
            return ApprovalMaster::with('apprvSet')->find($workflowId);
        } catch (\Throwable $e) {
            Log::error('Ticketing approval workflow lookup failed', [
                'ticket_id' => (int) $ticket->id,
                'amsm_id' => $workflowId,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    protected function approvalFallbackContent(Ticket $ticket): string
    {
        return $this->ticketSummary($ticket) . "\n\nWaiting for approval.";
    }

    protected function renderApprovalContent(
        Ticket $ticket,
        string $template,
        string $recipient
    ): string {
        if (trim($template) === '') {
            return $this->approvalFallbackContent($ticket);
        }

        $params = [
            'linkapproval' => 'Ticketing/indexTicketing?ticket=' . (int) $ticket->id,
            'ticket_number' => $ticket->tktt_number,
            'ticket_subject' => $ticket->tktt_subject,
            'ticket_status' => $ticket->tktt_status,
            'ticket_priority' => $ticket->tktt_priority,
            'ticket_category' => $ticket->tktt_category,
            'ticket_requester' => $ticket->tktt_requester,
            'ticket_description' => $ticket->tktt_description,
            'data' => [
                'ticket_id' => (int) $ticket->id,
                'ticket_number' => $ticket->tktt_number,
                'subject' => $ticket->tktt_subject,
                'description' => $ticket->tktt_description,
                'category' => $ticket->tktt_category,
                'priority' => $ticket->tktt_priority,
                'channel' => $ticket->tktt_channel,
            ],
            'item_det' => [],
        ];

        try {
            return ApprovalContentRenderer::render(
                $template,
                (string) $ticket->tktt_requester,
                $recipient,
                $params
            );
        } catch (\Throwable $e) {
            Log::warning('Ticketing: approval template render failed', [
                'ticket_id' => (int) $ticket->id,
                'error' => $e->getMessage(),
            ]);

            return $this->approvalFallbackContent($ticket);
        }
    }

    protected function currentApprovers(Ticket $ticket): array
    {
        $workflowId = (int) ($ticket->tktt_approval_amsm_id ?? 0);

        if ($workflowId <= 0) {
            return [];
        }

        try {
            $workflow = ApprovalMaster::with('det')->find($workflowId);
        } catch (\Throwable $e) {
            Log::error('Ticketing approval recipient lookup failed', [
                'ticket_id' => (int) $ticket->id,
                'amsm_id' => $workflowId,
                'error' => $e->getMessage(),
            ]);

            return [];
        }

        if (!$workflow || $workflow->det->isEmpty()) {
            return [];
        }

        $firstOrder = $workflow->det->min('amsmd_order');

        return $workflow->det
            ->where('amsmd_order', $firstOrder)
            ->pluck('amsmd_username')
            ->map(fn ($username) => trim((string) $username))
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    protected function ticketSummary(Ticket $ticket): string
    {
        return $ticket->tktt_number . ' - ' . $ticket->tktt_subject
            . "\nStatus: " . $ticket->tktt_status
            . "\nPriority: " . $ticket->tktt_priority
            . ($ticket->tktt_category ? "\nCategory: " . $ticket->tktt_category : '')
            . "\nRequester: " . $ticket->tktt_requester;
    }
}
