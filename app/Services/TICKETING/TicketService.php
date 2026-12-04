<?php

namespace App\Services\TICKETING;

use App\Exceptions\TICKETING\TicketConflictException;
use App\Models\AMS\ApprovalHistDetail;
use App\Models\AMS\ApprovalTokenDetail;
use App\Models\PROMASYS\KbMember;
use App\Models\PROMASYS\KbProject;
use App\Models\PROMASYS\KbStage;
use App\Models\TICKETING\Ticket;
use App\Models\TICKETING\TicketCardLink;
use App\Models\TICKETING\TicketCategory;
use App\Models\TICKETING\TicketMessage;
use App\Models\TICKETING\TicketPriority;
use App\Models\TICKETING\TicketQueue;
use App\Models\User;
use App\Services\PROMASYS\KbCardService;
use App\Services\PROMASYS\KbPermissionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class TicketService
{
    public function __construct(
        protected TicketNumberService $numbers,
        protected TicketEventService $events,
        protected KbPermissionService $promasysPermissions,
        protected KbCardService $cards,
        protected TicketApprovalService $approvals,
        protected TicketAdminService $admins,
        protected TicketNotificationService $notifications
    ) {
    }

    public function list(string $actor, array $filters = []): array
    {
        $query = Ticket::query()->with(['queue', 'category', 'cardLink.card.stage']);

        if (!empty($filters['status'])) {
            $query->where('tktt_status', $filters['status']);
        }

        if (!empty($filters['queue_id'])) {
            $query->where('tktq_id', (int) $filters['queue_id']);
        }

        if (!empty($filters['assignee'])) {
            $query->where('tktt_assignee', $filters['assignee']);
        }

        if (!empty($filters['requester'])) {
            $query->where('tktt_requester', $filters['requester']);
        }

        if (!empty($filters['search'])) {
            $search = '%' . $filters['search'] . '%';
            $query->where(function ($nested) use ($search) {
                $nested->where('tktt_number', 'like', $search)
                    ->orWhere('tktt_subject', 'like', $search);
            });
        }

        $perPage = min(100, max(1, (int) ($filters['per_page'] ?? 25)));
        $page = max(1, (int) ($filters['page'] ?? 1));
        $total = (clone $query)->count();
        $items = $query->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->forPage($page, $perPage)
            ->get();

        // The AMS onDone callback is best-effort; reconcile pending approvals
        // from AMS so the list doesn't show tickets stuck in waiting_approval.
        $items = $items->map(function (Ticket $ticket) {
            return $this->reconcileApproval($ticket)
                ->load(['queue', 'category', 'cardLink.card.stage']);
        });

        return [
            'items' => $items->map(fn (Ticket $ticket) => $this->payload($ticket, $actor, false))->values(),
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
        ];
    }

    public function show(Ticket $ticket, string $actor): array
    {
        // Reconcile against AMS before rendering (lost onDone callback safety net).
        $ticket = $this->reconcileApproval($ticket);
        $ticket->load(['queue', 'category', 'cardLink.card.stage', 'events']);

        $messages = $ticket->messages()
            ->when(
                $actor === $ticket->tktt_requester && $actor !== $ticket->tktt_assignee,
                fn ($query) => $query->where('tktm_visibility', 'public')
            )
            ->get();

        $data = $this->payload($ticket, $actor, true);
        $data['messages'] = $messages->map(fn (TicketMessage $message) => [
            'id' => (int) $message->id,
            'author' => $message->tktm_author,
            'author_type' => $message->tktm_author_type,
            'visibility' => $message->tktm_visibility,
            'channel' => $message->tktm_channel,
            'body' => $message->tktm_body,
            'created_at' => $message->created_at,
        ])->values()->all();

        return $data;
    }

    public function create(string $actor, array $data): Ticket
    {
        $channel = strtolower(trim((string) ($data['tktt_channel'] ?? 'web')));
        if (!in_array($channel, ['web', 'cms', 'phone'], true)) {
            $channel = 'web';
        }

        $source = strtolower(trim((string) ($data['tktt_source'] ?? $channel)));
        $sourceRef = trim((string) ($data['tktt_source_ref'] ?? ''));

        if ($sourceRef !== '') {
            $existing = Ticket::where('tktt_source', $source)
                ->where('tktt_source_ref', $sourceRef)
                ->first();

            if ($existing) {
                return $existing;
            }
        }

        $category = $this->resolveCategory($data['tktt_category'] ?? null);
        $priority = $this->resolvePriority($data['tktt_priority'] ?? null);
        [$requester, $requesterEmail] = $this->resolveRequester($actor, $channel, $data);
        $queue = $this->activeQueue($data['tktq_id'] ?? null) ?? $category?->queue;
        $workflowId = $category
            ? ($channel === 'phone' ? $category->tktc_phone_amsm_id : $category->tktc_web_amsm_id)
            : null;
        $requiresApproval = $workflowId !== null;
        $assignee = $this->normalizeAssignee($data['tktt_assignee'] ?? null);

        // Show the category's default assignee immediately, even while the
        // ticket waits for approval. An invalid/inactive default is ignored
        // rather than blocking ticket creation.
        if ($assignee === null && $category?->tktc_default_assignee) {
            $assignee = $this->safeNormalizeAssignee($category->tktc_default_assignee);
        }

        $status = $requiresApproval ? 'waiting_approval' : ($category ? 'open' : 'new');
        [$firstResponseDue, $resolutionDue, $dueSource] = $this->dueDates($priority, $data);

        $ticket = DB::connection('sqlsrv_kanban')->transaction(function () use (
            $actor,
            $data,
            $queue,
            $assignee,
            $requester,
            $requesterEmail,
            $channel,
            $source,
            $sourceRef,
            $category,
            $priority,
            $workflowId,
            $requiresApproval,
            $status,
            $firstResponseDue,
            $resolutionDue,
            $dueSource
        ) {
            $ticket = Ticket::create([
                'tenant_id' => $data['tenant_id'] ?? null,
                'tktt_number' => $this->numbers->next(),
                'tktq_id' => $queue?->id,
                'tktt_requester_type' => $data['tktt_requester_type'] ?? 'internal_user',
                'tktt_requester' => $requester,
                'tktt_requester_email' => $requesterEmail,
                'tktt_assignee' => $assignee,
                'tktt_status' => $status,
                'tktt_priority' => $priority->tktp_code,
                'tktt_category' => $category?->tktc_code,
                'tktt_subject' => $data['tktt_subject'],
                'tktt_description' => $data['tktt_description'] ?? null,
                'tktt_channel' => $channel,
                'tktt_first_response_due_at' => $firstResponseDue,
                'tktt_resolution_due_at' => $resolutionDue,
                'tktt_due_source' => $dueSource,
                'tktt_approval_amsm_id' => $workflowId,
                'tktt_approval_status' => $requiresApproval ? 'pending' : null,
                'tktt_source' => $source,
                'tktt_source_ref' => $sourceRef === '' ? null : $sourceRef,
                'tktt_version' => 1,
                'created_by' => $actor,
                'updated_by' => $actor,
            ]);

            $description = trim((string) ($data['tktt_description'] ?? ''));

            if ($description !== '') {
                TicketMessage::create([
                    'tktt_id' => $ticket->id,
                    'tktm_author' => $requester,
                    'tktm_author_type' => 'requester',
                    'tktm_visibility' => 'public',
                    'tktm_channel' => $ticket->tktt_channel,
                    'tktm_body' => $description,
                ]);
            }

            $this->events->record($ticket, $actor, 'created', null, [
                'number' => $ticket->tktt_number,
                'status' => $ticket->tktt_status,
                'queue_id' => $ticket->tktq_id,
                'assignee' => $ticket->tktt_assignee,
                'category' => $ticket->tktt_category,
                'priority' => $ticket->tktt_priority,
            ]);

            if (!$requiresApproval) {
                $this->routeImmediately($ticket, $actor, $category);
            }

            return $ticket->refresh();
        });

        if ($requiresApproval) {
            $approvalStarted = false;

            try {
                $this->approvals->start($ticket, $category, $channel);
                $approvalStarted = true;
            } catch (\Throwable $e) {
                $ticket->update(['tktt_approval_status' => 'failed']);
                Log::error('Ticketing AMS approval start failed', [
                    'ticket_id' => (int) $ticket->id,
                    'ticket_number' => $ticket->tktt_number,
                    'error' => $e->getMessage(),
                ]);
            }

            if ($approvalStarted) {
                $this->notifications->notifyApprovalRequested($ticket, $actor);
            } else {
                $this->notifications->notifyCreated($ticket, $actor);
            }
        } else {
            $this->notifications->notifyCreated($ticket, $actor);

            if ($ticket->tktt_assignee) {
                $this->notifications->notifyAssigned($ticket, $actor, $ticket->tktt_assignee);
            }
        }

        return $ticket->refresh();
    }

    public function update(Ticket $ticket, string $actor, array $data, int $version): Ticket
    {
        $previousAssignee = $ticket->tktt_assignee;

        $updated = DB::connection('sqlsrv_kanban')->transaction(function () use ($ticket, $actor, $data, $version) {
            $current = Ticket::where('id', $ticket->id)->lockForUpdate()->first();

            if (!$current || (int) $current->tktt_version !== $version) {
                throw new TicketConflictException(
                    'STALE_TICKET',
                    $current ?? $ticket,
                    'Ticket has been updated. Please reload.'
                );
            }

            // Once linked to a Promasys card, Promasys owns the execution
            // fields (status/assignee/priority/due). Ignore attempts to change
            // them from ticketing; the UI disables them too.
            $isLinked = TicketCardLink::where('tktt_id', $current->id)->exists();
            if ($isLinked) {
                // Cancelling is allowed from ticketing (it cancels the card too);
                // all other execution-field changes are Promasys-owned.
                $allowCancel = (($data['tktt_status'] ?? null) === 'cancelled');

                foreach (['tktt_status', 'tktt_assignee', 'tktt_priority', 'tktt_resolution_due_at'] as $lockedField) {
                    if ($lockedField === 'tktt_status' && $allowCancel) {
                        continue;
                    }

                    unset($data[$lockedField]);
                }
            }

            $before = [];
            $after = [];
            $changes = [];

            $status = $data['tktt_status'] ?? $current->tktt_status;
            if ($status !== $current->tktt_status) {
                $allowed = config('ticketing.status_transitions', []);
                if (!in_array($status, $allowed[$current->tktt_status] ?? [], true)) {
                    throw new TicketConflictException(
                        'INVALID_TICKET_STATUS_TRANSITION',
                        $current,
                        'Invalid ticket status transition.'
                    );
                }

                $changes['tktt_status'] = $status;
                $before['status'] = $current->tktt_status;
                $after['status'] = $status;
            }

            if (array_key_exists('tktq_id', $data)) {
                $queue = $this->activeQueue($data['tktq_id']);
                $changes['tktq_id'] = $queue?->id;
                $before['queue_id'] = $current->tktq_id;
                $after['queue_id'] = $queue?->id;
            }

            if (array_key_exists('tktt_assignee', $data)) {
                $assignee = $this->normalizeAssignee($data['tktt_assignee']);
                $changes['tktt_assignee'] = $assignee;
                $before['assignee'] = $current->tktt_assignee;
                $after['assignee'] = $assignee;
            }

            $priority = null;
            $priorityChanged = false;
            if (array_key_exists('tktt_priority', $data)) {
                $priority = $this->resolvePriority($data['tktt_priority']);
                $priorityChanged = $priority->tktp_code !== $current->tktt_priority;
                $changes['tktt_priority'] = $priority->tktp_code;
                $before['tktt_priority'] = $current->tktt_priority;
                $after['tktt_priority'] = $priority->tktp_code;
            }

            if (array_key_exists('tktt_category', $data)) {
                $category = $this->resolveCategory($data['tktt_category']);
                $changes['tktt_category'] = $category?->tktc_code;
                $before['tktt_category'] = $current->tktt_category;
                $after['tktt_category'] = $category?->tktc_code;
            }

            if (array_key_exists('tktt_first_response_due_at', $data)) {
                $changes['tktt_first_response_due_at'] = $data['tktt_first_response_due_at'];
                $before['tktt_first_response_due_at'] = $current->tktt_first_response_due_at;
                $after['tktt_first_response_due_at'] = $data['tktt_first_response_due_at'];
            }

            if (array_key_exists('tktt_resolution_due_at', $data)) {
                $due = $data['tktt_resolution_due_at'];

                if ($due === null || $due === '') {
                    $priority = $priority ?: $this->resolvePriority($changes['tktt_priority'] ?? $current->tktt_priority);
                    $changes['tktt_resolution_due_at'] = $priority->tktp_resolution_hours !== null
                        ? now()->addHours((int) $priority->tktp_resolution_hours)
                        : null;
                    $changes['tktt_due_source'] = 'sla';
                } else {
                    $changes['tktt_resolution_due_at'] = $due;
                    $changes['tktt_due_source'] = 'manual';
                }

                $before['tktt_resolution_due_at'] = $current->tktt_resolution_due_at;
                $after['tktt_resolution_due_at'] = $changes['tktt_resolution_due_at'];
            } elseif ($priorityChanged && $current->tktt_due_source !== 'manual') {
                $changes['tktt_resolution_due_at'] = $priority->tktp_resolution_hours !== null
                    ? now()->addHours((int) $priority->tktp_resolution_hours)
                    : null;
                $changes['tktt_due_source'] = 'sla';
                $before['tktt_resolution_due_at'] = $current->tktt_resolution_due_at;
                $after['tktt_resolution_due_at'] = $changes['tktt_resolution_due_at'];
            }

            if (array_key_exists('tktt_status', $changes)) {
                if ($status === 'resolved') {
                    $changes['tktt_resolved_at'] = now();
                    $changes['tktt_closed_at'] = null;
                } elseif ($status === 'closed') {
                    $changes['tktt_closed_at'] = now();
                    $changes['tktt_resolved_at'] = $current->tktt_resolved_at ?? now();
                } elseif ($status === 'reopened') {
                    $changes['tktt_reopened_count'] = (int) $current->tktt_reopened_count + 1;
                    $changes['tktt_resolved_at'] = null;
                    $changes['tktt_closed_at'] = null;
                } elseif (in_array($status, ['new', 'open', 'pending'], true)) {
                    $changes['tktt_resolved_at'] = null;
                    $changes['tktt_closed_at'] = null;
                }
            }

            if ($changes === []) {
                return $current;
            }

            $changes['updated_by'] = $actor;
            $changes['updated_at'] = now();
            $changes['tktt_version'] = $current->tktt_version + 1;

            $updated = Ticket::where('id', $current->id)
                ->where('tktt_version', $version)
                ->update($changes);

            if ($updated !== 1) {
                throw new TicketConflictException('STALE_TICKET', $current, 'Ticket has been updated. Please reload.');
            }

            $fresh = Ticket::findOrFail($current->id);
            $this->events->record($fresh, $actor, 'updated', $before, $after);

            $categoryModel = null;
            if (array_key_exists('tktt_category', $changes)) {
                $categoryModel = $fresh->tktt_category
                    ? TicketCategory::whereRaw('LOWER(tktc_code) = ?', [strtolower($fresh->tktt_category)])->first()
                    : null;
            }

            $cardTouched = $categoryModel !== null || array_intersect_key($changes, array_flip([
                'tktt_priority',
                'tktt_resolution_due_at',
                'tktt_assignee',
            ])) !== [];

            if ($cardTouched) {
                $this->syncLinkedCard(
                    $fresh,
                    $actor,
                    $categoryModel,
                    array_key_exists('tktt_assignee', $changes)
                );
            }

            return $fresh;
        });

        if (array_key_exists('tktt_assignee', $data) && $updated->tktt_assignee !== $previousAssignee) {
            $this->notifications->notifyAssigned($updated, $actor, $updated->tktt_assignee);
        }

        if (in_array($data['tktt_status'] ?? null, ['cancelled', 'rejected'], true)) {
            $this->cancelAmsApproval($updated, $actor);
        }

        if (($data['tktt_status'] ?? null) === 'cancelled') {
            $this->cancelLinkedCard($updated, $actor);
        }

        return $updated;
    }

    public function updateFromCms(Ticket $ticket, string $actor, array $data): Ticket
    {
        $actor = trim($actor) !== '' ? $actor : 'CMS';

        return DB::connection('sqlsrv_kanban')->transaction(function () use ($ticket, $actor, $data) {
            $current = Ticket::where('id', $ticket->id)->lockForUpdate()->first();

            if (!$current) {
                throw new TicketConflictException('TICKET_NOT_FOUND', $ticket, 'Ticket not found.');
            }

            if (in_array($current->tktt_status, ['closed', 'rejected', 'cancelled'], true)) {
                return $current;
            }

            $changes = [];
            $before = [];
            $after = [];

            if (array_key_exists('tktt_subject', $data)) {
                $subject = trim((string) $data['tktt_subject']);

                if ($subject !== '' && $subject !== $current->tktt_subject) {
                    $changes['tktt_subject'] = $subject;
                    $before['subject'] = $current->tktt_subject;
                    $after['subject'] = $subject;
                }
            }

            if (array_key_exists('tktt_description', $data)) {
                $description = $data['tktt_description'];

                if ($description !== $current->tktt_description) {
                    $changes['tktt_description'] = $description;
                    $before['description'] = $current->tktt_description;
                    $after['description'] = $description;
                }
            }

            $priority = null;
            $priorityChanged = false;

            if (!empty($data['tktt_priority'])) {
                $priority = $this->resolvePriority($data['tktt_priority']);
                $priorityChanged = $priority->tktp_code !== $current->tktt_priority;

                if ($priorityChanged) {
                    $changes['tktt_priority'] = $priority->tktp_code;
                    $before['priority'] = $current->tktt_priority;
                    $after['priority'] = $priority->tktp_code;
                }
            }

            if (!empty($data['tktt_category'])) {
                $category = $this->resolveCategory($data['tktt_category']);
                $categoryCode = $category?->tktc_code;

                if ($categoryCode !== $current->tktt_category) {
                    $changes['tktt_category'] = $categoryCode;
                    $before['category'] = $current->tktt_category;
                    $after['category'] = $categoryCode;
                }
            }

            if (!empty($data['tktt_resolution_due_at'])) {
                $changes['tktt_resolution_due_at'] = $data['tktt_resolution_due_at'];
                $changes['tktt_due_source'] = 'manual';
                $before['resolution_due_at'] = $current->tktt_resolution_due_at;
                $after['resolution_due_at'] = $data['tktt_resolution_due_at'];
            } elseif ($priorityChanged && $current->tktt_due_source !== 'manual') {
                $priority = $priority ?: $this->resolvePriority($changes['tktt_priority'] ?? $current->tktt_priority);
                $changes['tktt_resolution_due_at'] = $priority->tktp_resolution_hours !== null
                    ? now()->addHours((int) $priority->tktp_resolution_hours)
                    : null;
                $changes['tktt_due_source'] = 'sla';
                $before['resolution_due_at'] = $current->tktt_resolution_due_at;
                $after['resolution_due_at'] = $changes['tktt_resolution_due_at'];
            }

            if ($changes === []) {
                return $current;
            }

            $changes['updated_by'] = $actor;
            $changes['updated_at'] = now();
            $changes['tktt_version'] = (int) $current->tktt_version + 1;

            $current->update($changes);
            $fresh = $current->refresh();

            TicketMessage::create([
                'tktt_id' => $fresh->id,
                'tktm_author' => $actor,
                'tktm_author_type' => 'system',
                'tktm_visibility' => 'public',
                'tktm_channel' => 'cms',
                'tktm_body' => 'CMS form submission updated.',
            ]);

            $this->events->record(
                $fresh,
                $actor,
                'source_updated',
                $before ?: null,
                $after ?: null,
                ['source' => 'cms']
            );

            $categoryModel = null;
            if (array_key_exists('tktt_category', $changes)) {
                $categoryModel = $fresh->tktt_category
                    ? TicketCategory::whereRaw('LOWER(tktc_code) = ?', [strtolower($fresh->tktt_category)])->first()
                    : null;
            }

            $cardTouched = $categoryModel !== null || array_intersect_key($changes, array_flip([
                'tktt_subject',
                'tktt_description',
                'tktt_priority',
                'tktt_resolution_due_at',
            ])) !== [];

            if ($cardTouched) {
                $this->syncLinkedCard($fresh, $actor, $categoryModel);
            }

            return $fresh;
        });
    }

    public function cancelFromCms(Ticket $ticket, string $actor, string $reason = 'CMS form submission deleted.'): Ticket
    {
        $actor = trim($actor) !== '' ? $actor : 'CMS';

        return DB::connection('sqlsrv_kanban')->transaction(function () use ($ticket, $actor, $reason) {
            $current = Ticket::where('id', $ticket->id)->lockForUpdate()->first();

            if (!$current) {
                throw new TicketConflictException('TICKET_NOT_FOUND', $ticket, 'Ticket not found.');
            }

            if (in_array($current->tktt_status, ['cancelled', 'closed'], true)) {
                return $current;
            }

            $previousStatus = $current->tktt_status;

            $current->update([
                'tktt_status' => 'cancelled',
                'tktt_closed_at' => now(),
                'updated_by' => $actor,
                'updated_at' => now(),
                'tktt_version' => (int) $current->tktt_version + 1,
            ]);

            $fresh = $current->refresh();

            TicketMessage::create([
                'tktt_id' => $fresh->id,
                'tktm_author' => $actor,
                'tktm_author_type' => 'system',
                'tktm_visibility' => 'public',
                'tktm_channel' => 'cms',
                'tktm_body' => $reason,
            ]);

            $this->events->record(
                $fresh,
                $actor,
                'source_cancelled',
                ['status' => $previousStatus],
                ['status' => 'cancelled'],
                ['source' => 'cms', 'reason' => $reason]
            );

            $this->cancelLinkedCard($fresh, $actor);

            $this->cancelAmsApproval($fresh, $actor);

            return $fresh;
        });
    }

    public function isAdmin(string $username): bool
    {
        return $this->admins->isAdmin($username);
    }

    protected function resolveCategory(?string $code): ?TicketCategory
    {
        $code = strtolower(trim((string) $code));

        if ($code === '') {
            return null;
        }

        $category = TicketCategory::with('queue')
            ->whereRaw('LOWER(tktc_code) = ?', [$code])
            ->where('tktc_is_active', true)
            ->first();

        if (!$category) {
            abort(422, 'Ticket category does not exist or is inactive.');
        }

        return $category;
    }

    protected function resolvePriority(?string $code): TicketPriority
    {
        $code = strtolower(trim((string) $code));

        if ($code !== '') {
            $priority = TicketPriority::whereRaw('LOWER(tktp_code) = ?', [$code])
                ->where('tktp_is_active', true)
                ->first();

            if (!$priority) {
                abort(422, 'Ticket priority does not exist or is inactive.');
            }

            return $priority;
        }

        $priority = TicketPriority::where('tktp_is_active', true)
            ->where('tktp_is_default', true)
            ->first()
            ?? TicketPriority::where('tktp_is_active', true)
                ->orderBy('tktp_order')
                ->orderBy('id')
                ->first();

        if (!$priority) {
            abort(422, 'No active ticket priority is configured.');
        }

        return $priority;
    }

    protected function resolveRequester(string $actor, string $channel, array $data): array
    {
        $requester = $actor;

        if (
            $channel === 'phone'
            && $this->isAdmin($actor)
            && trim((string) ($data['tktt_requester'] ?? '')) !== ''
        ) {
            $requester = trim((string) $data['tktt_requester']);
        }

        $user = User::where('username', $requester)->first();

        if ($requester !== $actor && !$user) {
            abort(422, 'Requester does not exist.');
        }

        return [$requester, $data['tktt_requester_email'] ?? $user?->email];
    }

    protected function dueDates(TicketPriority $priority, array $data): array
    {
        $now = now();

        $firstResponseDue = $data['tktt_first_response_due_at'] ?? null;
        if ($firstResponseDue === null && $priority->tktp_response_hours !== null) {
            $firstResponseDue = $now->copy()->addHours((int) $priority->tktp_response_hours);
        }

        $manualResolution = $data['tktt_resolution_due_at'] ?? null;
        if ($manualResolution !== null && $manualResolution !== '') {
            return [$firstResponseDue, $manualResolution, 'manual'];
        }

        $resolutionDue = $priority->tktp_resolution_hours !== null
            ? $now->copy()->addHours((int) $priority->tktp_resolution_hours)
            : null;

        return [$firstResponseDue, $resolutionDue, 'sla'];
    }

    protected function syncLinkedCard(
        Ticket $ticket,
        string $actor,
        ?TicketCategory $category = null,
        bool $syncAssignee = false
    ): void {
        $link = TicketCardLink::with('card')->where('tktt_id', $ticket->id)->first();

        if (!$link || !$link->card) {
            if ($category && $category->tktc_kbp_id && $category->tktc_kbs_id) {
                try {
                    $this->linkCard(
                        $ticket,
                        $actor,
                        (int) $category->tktc_kbp_id,
                        (int) $category->tktc_kbs_id,
                        false
                    );
                } catch (\Throwable $e) {
                    Log::warning('Ticketing Promasys card auto-create failed', [
                        'ticket_id' => (int) $ticket->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            return;
        }

        $card = $link->card;

        if ($card->kbc_status !== 'active') {
            return;
        }

        try {
            $card = $this->cards->updateCard(
                $card,
                $actor,
                [
                    'title' => $ticket->tktt_subject,
                    'description' => 'Linked from ticket ' . $ticket->tktt_number
                        . ($ticket->tktt_description ? "\n\n" . $ticket->tktt_description : ''),
                    'priority' => $ticket->tktt_priority,
                    'due_date' => $ticket->tktt_resolution_due_at?->toDateString(),
                ],
                (int) $card->kbc_version
            );

            $assignee = $syncAssignee ? $ticket->tktt_assignee : null;
            $isMember = $assignee && KbMember::where('kbp_id', $card->kbp_id)
                ->where('kbm_username', $assignee)
                ->exists();

            if ($isMember && $card->kbc_assignee !== $assignee) {
                $this->cards->assignCard($card, $actor, $assignee, (int) $card->kbc_version);
            }
        } catch (\Throwable $e) {
            Log::warning('Ticketing Promasys card sync failed', [
                'ticket_id' => (int) $ticket->id,
                'card_id' => (int) $link->kbc_id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Close the related AMS approval when a ticket is cancelled/deleted so the
     * approver's link expires and it drops out of their inbox.
     */
    protected function cancelAmsApproval(Ticket $ticket, string $actor): void
    {
        $token = trim((string) ($ticket->tktt_approval_token ?? ''));

        try {
            if ($token === '' && !empty($ticket->tktt_number)) {
                $hist = ApprovalHistDetail::query()
                    ->where('amshd_paramstore', 'like', '%' . $ticket->tktt_number . '%')
                    ->orderByDesc('id')
                    ->first();

                $token = trim((string) ($hist->amstd_token ?? ''));
            }

            if ($token === '') {
                return;
            }

            // Remove the pending steps from approvers' inboxes (soft delete
            // keeps the audit trail in the DB).
            ApprovalHistDetail::where('amstd_token', $token)
                ->whereIn('amshd_stat', ['sent', 'receive'])
                ->get()
                ->each(fn (ApprovalHistDetail $row) => $row->delete());

            // Expire the approval link (frontend treats a deleted token as
            // Complete, so the action page is no longer actionable).
            ApprovalTokenDetail::where('amstd_token', $token)
                ->get()
                ->each(fn (ApprovalTokenDetail $row) => $row->delete());

            Log::info('Ticket AMS approval cancelled', [
                'ticket_id' => (int) $ticket->id,
                'token' => $token,
                'actor' => $actor,
            ]);
        } catch (\Throwable $e) {
            Log::warning('Ticket AMS approval cancel failed', [
                'ticket_id' => (int) $ticket->id,
                'token' => $token ?: null,
                'error' => $e->getMessage(),
            ]);
        }
    }

    protected function cancelLinkedCard(Ticket $ticket, string $actor): void
    {
        $link = TicketCardLink::with('card')->where('tktt_id', $ticket->id)->first();

        if (!$link || !$link->card || $link->card->kbc_status !== 'active') {
            return;
        }

        try {
            $this->cards->cancelCard($link->card, $actor, (int) $link->card->kbc_version);
        } catch (\Throwable $e) {
            Log::warning('Ticketing Promasys card cancel failed', [
                'ticket_id' => (int) $ticket->id,
                'card_id' => (int) $link->kbc_id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    protected function routeImmediately(Ticket $ticket, string $actor, ?TicketCategory $category): void
    {
        if ($category && $category->tktc_kbp_id && $category->tktc_kbs_id) {
            try {
                $this->linkCard(
                    $ticket,
                    $actor,
                    (int) $category->tktc_kbp_id,
                    (int) $category->tktc_kbs_id,
                    false
                );
            } catch (\Throwable $e) {
                Log::warning('Ticketing Promasys card auto-link failed', [
                    'ticket_id' => (int) $ticket->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    public function handleApproval(Ticket $ticket, string $status, ?string $actor = null): Ticket
    {
        $actor = $actor ?: 'AMS';
        $changed = false;

        $result = DB::connection('sqlsrv_kanban')->transaction(function () use ($ticket, $status, $actor, &$changed) {
            $current = Ticket::where('id', $ticket->id)->lockForUpdate()->first();

            if (!$current || $current->tktt_status !== 'waiting_approval') {
                return $current ?? $ticket;
            }

            if (in_array($current->tktt_approval_status, ['approved', 'rejected'], true)) {
                return $current;
            }

            if ($status === 'approved') {
                $category = $current->tktt_category
                    ? TicketCategory::whereRaw('LOWER(tktc_code) = ?', [strtolower($current->tktt_category)])->first()
                    : null;

                $changes = [
                    'tktt_status' => 'open',
                    'tktt_approval_status' => 'approved',
                    'updated_by' => $actor,
                    'updated_at' => now(),
                    'tktt_version' => (int) $current->tktt_version + 1,
                ];

                if (!$current->tktt_assignee && $category?->tktc_default_assignee) {
                    $changes['tktt_assignee'] = $category->tktc_default_assignee;
                }

                $current->update($changes);
                $current = $current->refresh();
                $changed = true;

                $this->events->record($current, $actor, 'approval_approved', [
                    'status' => 'waiting_approval',
                ], [
                    'status' => 'open',
                    'assignee' => $current->tktt_assignee,
                ]);

                if ($category?->tktc_kbp_id && $category?->tktc_kbs_id) {
                    try {
                        $this->linkCard(
                            $current,
                            $actor,
                            (int) $category->tktc_kbp_id,
                            (int) $category->tktc_kbs_id,
                            false
                        );
                    } catch (\Throwable $e) {
                        Log::warning('Ticketing Promasys card auto-link failed after approval', [
                            'ticket_id' => (int) $current->id,
                            'error' => $e->getMessage(),
                        ]);
                    }
                }

                return $current->refresh();
            }

            $current->update([
                'tktt_status' => 'rejected',
                'tktt_approval_status' => 'rejected',
                'updated_by' => $actor,
                'updated_at' => now(),
                'tktt_version' => (int) $current->tktt_version + 1,
            ]);

            $current = $current->refresh();
            $changed = true;
            $this->events->record($current, $actor, 'approval_rejected', [
                'status' => 'waiting_approval',
            ], [
                'status' => 'rejected',
            ]);

            return $current;
        });

        if ($changed) {
            $this->notifications->notifyApprovalResult($result, $status, $actor);
        }

        return $result;
    }

    /**
     * Reconcile a ticket that is still waiting_approval against AMS (the source
     * of truth), in case the AMS onDone callback was lost.
     *
     * AMS terminal signals: token soft-deleted => approved; token active but
     * all history soft-deleted => rejected.
     */
    public function reconcileApproval(Ticket $ticket): Ticket
    {
        if (($ticket->tktt_status ?? null) !== 'waiting_approval') {
            return $ticket;
        }

        if (in_array($ticket->tktt_approval_status, ['approved', 'rejected'], true)) {
            return $ticket;
        }

        $token = trim((string) ($ticket->tktt_approval_token ?? ''));
        if ($token === '') {
            return $ticket;
        }

        $tokenRow = ApprovalTokenDetail::withTrashed()
            ->where('amstd_token', $token)
            ->first();

        if ($tokenRow === null) {
            return $ticket;
        }

        $status = null;

        if ($tokenRow->deleted_at !== null) {
            $status = 'approved';
        } else {
            $history = ApprovalHistDetail::withTrashed()
                ->where('amstd_token', $token)
                ->get(['id', 'deleted_at']);

            if ($history->isNotEmpty() && $history->every(fn ($row) => $row->deleted_at !== null)) {
                $status = 'rejected';
            }
        }

        if ($status === null) {
            return $ticket;
        }

        return $this->handleApproval($ticket, $status, 'AMS');
    }

    /**
     * Reconcile every waiting_approval ticket that has an AMS token.
     *
     * @return int number of tickets moved out of waiting_approval
     */
    public function reconcileWaitingApprovals(): int
    {
        $reconciled = 0;

        $tickets = Ticket::query()
            ->where('tktt_status', 'waiting_approval')
            ->whereNotNull('tktt_approval_token')
            ->get();

        foreach ($tickets as $ticket) {
            $result = $this->reconcileApproval($ticket);

            if (($result->tktt_status ?? null) !== 'waiting_approval') {
                $reconciled++;
            }
        }

        return $reconciled;
    }

    public function delete(Ticket $ticket, string $actor, int $version): void
    {
        DB::connection('sqlsrv_kanban')->transaction(function () use ($ticket, $actor, $version) {
            $current = Ticket::where('id', $ticket->id)->lockForUpdate()->first();

            if (!$current || (int) $current->tktt_version !== $version) {
                throw new TicketConflictException(
                    'STALE_TICKET',
                    $current ?? $ticket,
                    'Ticket has been updated. Please reload.'
                );
            }

            if ($actor !== $current->tktt_requester && $actor !== $current->tktt_assignee) {
                abort(403, 'Forbidden.');
            }

            $this->events->record($current, $actor, 'deleted', [
                'status' => $current->tktt_status,
                'version' => (int) $current->tktt_version,
            ], [
                'deleted_at' => now()->toDateTimeString(),
            ]);

            $this->cancelLinkedCard($current, $actor);

            $this->cancelAmsApproval($current, $actor);

            $current->delete();
        });
    }

    public function linkCard(
        Ticket $ticket,
        string $actor,
        int $projectId,
        int $stageId,
        bool $enforcePermission = true
    ): TicketCardLink {
        $existing = TicketCardLink::where('tktt_id', $ticket->id)->first();

        if ($existing) {
            return $existing;
        }

        $project = KbProject::where('id', $projectId)->where('kbp_is_active', true)->firstOrFail();
        $stage = KbStage::where('id', $stageId)
            ->where('kbp_id', $project->id)
            ->where('kbs_is_active', true)
            ->firstOrFail();

        if (
            $enforcePermission
            && !$this->promasysPermissions->can($project->id, $actor, KbPermissionService::ABILITY_CREATE_CARD)
        ) {
            abort(403, 'Forbidden.');
        }

        $assignee = $ticket->tktt_assignee;
        $isMember = $assignee && KbMember::where('kbp_id', $project->id)
            ->where('kbm_username', $assignee)
            ->exists();

        $description = 'Linked from ticket ' . $ticket->tktt_number
            . ($ticket->tktt_description ? "\n\n" . $ticket->tktt_description : '');

        $card = $this->cards->createCard($project, $actor, [
            'stage_id' => $stage->id,
            'title' => $ticket->tktt_subject,
            'description' => $description,
            'type' => 'task',
            'priority' => $ticket->tktt_priority,
            'assignee' => $isMember ? $assignee : null,
            'start_date' => null,
            'due_date' => $ticket->tktt_resolution_due_at?->toDateString(),
            'label_ids' => [],
        ]);

        $link = TicketCardLink::create([
            'tktt_id' => $ticket->id,
            'kbc_id' => $card->id,
            'kbp_id' => $project->id,
            'tktcl_link_type' => 'created_from_ticket',
            'created_by' => $actor,
        ]);

        $this->events->record($ticket, $actor, 'card_linked', null, [
            'card_id' => (int) $card->id,
            'project_id' => (int) $project->id,
            'card_code' => $card->kbc_code,
        ]);

        return $link;
    }

    public function options(string $actor): array
    {
        return [
            'is_admin' => $this->isAdmin($actor),
            'queues' => TicketQueue::where('tktq_is_active', true)->orderBy('tktq_name')->get(['id', 'tktq_code', 'tktq_name'])->map(fn ($queue) => [
                'id' => (int) $queue->id,
                'code' => $queue->tktq_code,
                'name' => $queue->tktq_name,
            ])->values(),
            'statuses' => config('ticketing.statuses', []),
            'priorities' => TicketPriority::where('tktp_is_active', true)
                ->orderBy('tktp_order')
                ->orderBy('tktp_name')
                ->get()
                ->map(fn (TicketPriority $priority) => [
                    'id' => (int) $priority->id,
                    'code' => $priority->tktp_code,
                    'name' => $priority->tktp_name,
                    'color' => $priority->tktp_color,
                    'is_default' => (bool) $priority->tktp_is_default,
                    'response_hours' => $priority->tktp_response_hours,
                    'resolution_hours' => $priority->tktp_resolution_hours,
                ])->values(),
            'categories' => TicketCategory::where('tktc_is_active', true)
                ->orderBy('tktc_name')
                ->get()
                ->map(fn (TicketCategory $category) => [
                    'id' => (int) $category->id,
                    'code' => $category->tktc_code,
                    'name' => $category->tktc_name,
                    'queue_id' => $category->tktq_id !== null ? (int) $category->tktq_id : null,
                    'default_assignee' => $category->tktc_default_assignee,
                ])->values(),
            'channels' => ['web', 'cms', 'phone'],
            'users' => User::whereNotNull('username')
                ->whereHas('det', function ($query) {
                    $query->where('pud_is_active', 1);
                })
                ->orderBy('username')
                ->limit(500)
                ->get(['username', 'email'])
                ->map(fn (User $user) => [
                    'username' => $user->username,
                    'email' => $user->email,
                ])->values(),
        ];
    }

    public function cardOptions(string $actor): array
    {
        $projects = KbProject::with(['stages' => function ($query) {
            $query->where('kbs_is_active', true)
                ->orderBy('kbs_order')
                ->orderBy('id');
        }])
            ->whereHas('members', function ($query) use ($actor) {
                $query->where('kbm_username', $actor);
            })
            ->where('kbp_is_active', true)
            ->orderBy('kbp_name')
            ->get();

        return $projects->map(fn (KbProject $project) => [
            'id' => (int) $project->id,
            'code' => $project->kbp_code,
            'name' => $project->kbp_name,
            'stages' => $project->stages->map(fn (KbStage $stage) => [
                'id' => (int) $stage->id,
                'code' => $stage->kbs_code,
                'name' => $stage->kbs_name,
            ])->values()->all(),
        ])->values()->all();
    }

    public function payload(Ticket $ticket, string $actor, bool $detailed): array
    {
        $data = [
            'id' => (int) $ticket->id,
            'number' => $ticket->tktt_number,
            'tenant_id' => $ticket->tenant_id !== null ? (int) $ticket->tenant_id : null,
            'queue_id' => $ticket->tktq_id !== null ? (int) $ticket->tktq_id : null,
            'queue' => $ticket->queue ? [
                'id' => (int) $ticket->queue->id,
                'code' => $ticket->queue->tktq_code,
                'name' => $ticket->queue->tktq_name,
            ] : null,
            'requester_type' => $ticket->tktt_requester_type,
            'requester' => $ticket->tktt_requester,
            'requester_email' => $ticket->tktt_requester_email,
            'assignee' => $ticket->tktt_assignee,
            'status' => $ticket->tktt_status,
            'priority' => $ticket->tktt_priority,
            'category' => $ticket->tktt_category,
            'category_info' => $ticket->category ? [
                'id' => (int) $ticket->category->id,
                'code' => $ticket->category->tktc_code,
                'name' => $ticket->category->tktc_name,
            ] : null,
            'subject' => $ticket->tktt_subject,
            'description' => $ticket->tktt_description,
            'channel' => $ticket->tktt_channel,
            'first_response_due_at' => $ticket->tktt_first_response_due_at,
            'resolution_due_at' => $ticket->tktt_resolution_due_at,
            'first_response_at' => $ticket->tktt_first_response_at,
            'resolved_at' => $ticket->tktt_resolved_at,
            'closed_at' => $ticket->tktt_closed_at,
            'reopened_count' => (int) $ticket->tktt_reopened_count,
            'version' => (int) $ticket->tktt_version,
            'due_source' => $ticket->tktt_due_source,
            'approval_amsm_id' => $ticket->tktt_approval_amsm_id,
            'approval_status' => $ticket->tktt_approval_status,
            'source' => $ticket->tktt_source,
            'source_ref' => $ticket->tktt_source_ref,
            'can_delete' => $actor === $ticket->tktt_requester || $actor === $ticket->tktt_assignee,
            'card_link' => $ticket->cardLink ? [
                'id' => (int) $ticket->cardLink->id,
                'card_id' => (int) $ticket->cardLink->kbc_id,
                'project_id' => (int) $ticket->cardLink->kbp_id,
                'card_code' => $ticket->cardLink->card?->kbc_code,
                'card_title' => $ticket->cardLink->card?->kbc_title,
                'card_status' => $ticket->cardLink->card?->kbc_status,
                'card_stage' => $ticket->cardLink->card?->stage?->kbs_name,
                'card_stage_type' => $ticket->cardLink->card?->stage?->kbs_type,
            ] : null,
            'locked_fields' => $ticket->cardLink
                ? array_values((array) config('ticketing.promasys_locked_fields', []))
                : [],
        ];

        if ($detailed) {
            $data['events'] = $ticket->events->map(fn ($event) => [
                'id' => (int) $event->id,
                'actor' => $event->tkte_actor,
                'action' => $event->tkte_action,
                'before' => $event->tkte_before,
                'after' => $event->tkte_after,
                'meta' => $event->tkte_meta,
                'created_at' => $event->created_at,
            ])->values()->all();
        }

        return $data;
    }

    protected function activeQueue($queueId): ?TicketQueue
    {
        if ($queueId === null || $queueId === '') {
            return null;
        }

        return TicketQueue::where('id', (int) $queueId)
            ->where('tktq_is_active', true)
            ->firstOrFail();
    }

    protected function normalizeAssignee(?string $assignee): ?string
    {
        $assignee = trim((string) $assignee);

        if ($assignee === '') {
            return null;
        }

        if (!User::where('username', $assignee)->whereHas('det', function ($query) {
            $query->where('pud_is_active', 1);
        })->exists()) {
            abort(422, 'Assignee is not an active user.');
        }

        return $assignee;
    }

    /**
     * Like normalizeAssignee(), but returns null instead of aborting when the
     * username is missing/inactive (used for configured defaults).
     */
    protected function safeNormalizeAssignee(?string $assignee): ?string
    {
        $assignee = trim((string) $assignee);

        if ($assignee === '') {
            return null;
        }

        $exists = User::where('username', $assignee)->whereHas('det', function ($query) {
            $query->where('pud_is_active', 1);
        })->exists();

        return $exists ? $assignee : null;
    }
}
