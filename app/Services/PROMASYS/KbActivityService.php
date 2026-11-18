<?php

namespace App\Services\PROMASYS;

use App\Models\PROMASYS\KbActivity;
use Illuminate\Support\Str;
use InvalidArgumentException;

class KbActivityService
{
    public const ACTION_CARD_CREATED = 'card_created';
    public const ACTION_CARD_UPDATED = 'card_updated';
    public const ACTION_CARD_MOVED = 'card_moved';
    public const ACTION_CARD_REORDERED = 'card_reordered';
    public const ACTION_ASSIGNED = 'assigned';
    public const ACTION_REASSIGNED = 'reassigned';
    public const ACTION_START_DATE_CHANGED = 'start_date_changed';
    public const ACTION_DUE_DATE_CHANGED = 'due_date_changed';
    public const ACTION_COMPLETED = 'completed';
    public const ACTION_REOPENED = 'reopened';
    public const ACTION_LABEL_ADDED = 'label_added';
    public const ACTION_LABEL_REMOVED = 'label_removed';
    public const ACTION_COMMENTED = 'commented';
    public const ACTION_ARCHIVED = 'archived';
    public const ACTION_CANCELLED = 'cancelled';
    public const ACTION_EXTERNAL_LINK_ADDED = 'external_link_added';
    public const ACTION_SPRINT_CHANGED = 'sprint_changed';
    public const ACTION_APPROVAL_REQUESTED = 'approval_requested';
    public const ACTION_APPROVAL_COMPLETED = 'approval_completed';
    public const ACTION_DMS_LINKED = 'dms_linked';
    public const ACTION_RPA_TRIGGERED = 'rpa_triggered';

    public const ACTIONS = [
        self::ACTION_CARD_CREATED,
        self::ACTION_CARD_UPDATED,
        self::ACTION_CARD_MOVED,
        self::ACTION_CARD_REORDERED,
        self::ACTION_ASSIGNED,
        self::ACTION_REASSIGNED,
        self::ACTION_START_DATE_CHANGED,
        self::ACTION_DUE_DATE_CHANGED,
        self::ACTION_COMPLETED,
        self::ACTION_REOPENED,
        self::ACTION_LABEL_ADDED,
        self::ACTION_LABEL_REMOVED,
        self::ACTION_COMMENTED,
        self::ACTION_ARCHIVED,
        self::ACTION_CANCELLED,
        self::ACTION_EXTERNAL_LINK_ADDED,
        self::ACTION_SPRINT_CHANGED,
        self::ACTION_APPROVAL_REQUESTED,
        self::ACTION_APPROVAL_COMPLETED,
        self::ACTION_DMS_LINKED,
        self::ACTION_RPA_TRIGGERED,
    ];

    public const ACTOR_TYPES = [
        KbActorResolver::TYPE_USER,
        KbActorResolver::TYPE_SYSTEM,
        KbActorResolver::TYPE_AMS,
        KbActorResolver::TYPE_MRS_JOB,
        KbActorResolver::TYPE_RPA_WORKER,
    ];

    public function record(array $event): KbActivity
    {
        return KbActivity::create($this->buildPayload($event));
    }

    public function buildPayload(array $event): array
    {
        $action = (string) ($event['action'] ?? '');

        if (!in_array($action, self::ACTIONS, true)) {
            throw new InvalidArgumentException('Unknown activity action: ' . $action);
        }

        $actorType = (string) ($event['actor_type'] ?? KbActorResolver::TYPE_USER);

        if (!in_array($actorType, self::ACTOR_TYPES, true)) {
            throw new InvalidArgumentException('Unknown actor type: ' . $actorType);
        }

        $actorUsername = trim((string) ($event['actor_username'] ?? ''));

        if ($actorUsername === '') {
            throw new InvalidArgumentException('Actor username is required.');
        }

        $kbpId = (int) ($event['kbp_id'] ?? 0);

        if ($kbpId <= 0) {
            throw new InvalidArgumentException('Project id is required.');
        }

        return [
            'kbp_id' => $kbpId,
            'kbc_id' => isset($event['kbc_id']) && $event['kbc_id'] !== null ? (int) $event['kbc_id'] : null,
            'kba_actor_username' => $actorUsername,
            'kba_actor_type' => $actorType,
            'kba_action' => $action,
            'kba_field' => $event['field'] ?? null,
            'kba_before' => $event['before'] ?? null,
            'kba_after' => $event['after'] ?? null,
            'kba_meta' => $event['meta'] ?? null,
            'kba_correlation_id' => $event['correlation_id'] ?? (string) Str::uuid(),
        ];
    }

}
