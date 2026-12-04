<?php

namespace App\Services\PROMASYS;

use App\Exceptions\PROMASYS\KbCardConflictException;
use App\Exceptions\PROMASYS\KbValidationException;
use App\Exceptions\PROMASYS\KbWipLimitException;
use App\Models\PROMASYS\KbCard;
use App\Models\PROMASYS\KbLabel;
use App\Models\PROMASYS\KbMember;
use App\Models\PROMASYS\KbProject;
use App\Models\PROMASYS\KbStage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class KbCardService
{
    public function __construct(
        protected KbCardCodeService $codes,
        protected KbRankService $ranks,
        protected KbActivityService $activity,
        protected KbUserDirectory $users,
        protected KbWipService $wip,
        protected KbNotificationService $notifications
    ) {
    }

    public function createCard(KbProject $project, string $actor, array $data): KbCard
    {
        return DB::connection('sqlsrv_kanban')->transaction(function () use ($project, $actor, $data) {
            $stage = KbStage::where('id', (int) $data['stage_id'])
                ->where('kbp_id', $project->id)
                ->where('kbs_is_active', true)
                ->first();

            if (!$stage) {
                throw new KbValidationException([
                    'stage_id' => ['Stage does not belong to this project or is inactive.'],
                ]);
            }

            $parent = $this->parentCard($project, $data['parent_id'] ?? null);

            $assignee = $this->normalizeUsername($data['assignee'] ?? null);
            $this->assertAssignee($project->id, $assignee);

            $start = $data['start_date'] ?? null;
            $due = $data['due_date'] ?? null;
            $this->assertDates($start, $due);

            $labelIds = $this->normalizeIds($data['label_ids'] ?? []);
            $labels = $this->labelsForProject($project->id, $labelIds);

            $code = $this->codes->nextCode($project->kbp_code, $project->id);
            $lastRank = KbCard::where('kbp_id', $project->id)
                ->where('kbs_id', $stage->id)
                ->where('kbc_status', 'active')
                ->orderByDesc('kbc_rank')
                ->orderByDesc('id')
                ->value('kbc_rank');
            $rank = $this->ranks->rankForAppend($lastRank !== null ? (string) $lastRank : null);
            $completedAt = $stage->kbs_type === 'done' ? now() : null;

            $card = KbCard::create([
                'kbp_id' => $project->id,
                'kbs_id' => $stage->id,
                'kbspr_id' => null,
                'kbc_parent_id' => $parent?->id,
                'kbc_code' => $code,
                'kbc_title' => $data['title'],
                'kbc_desc' => $data['description'] ?? null,
                'kbc_type' => KbCardOptions::normalizeType($data['type'] ?? null),
                'kbc_priority' => KbCardOptions::normalizePriority($data['priority'] ?? null),
                'kbc_assignee' => $assignee,
                'kbc_reporter' => $actor,
                'kbc_start_date' => $start,
                'kbc_due_date' => $due,
                'kbc_completed_at' => $completedAt,
                'kbc_progress' => $data['progress'] ?? null,
                'kbc_points' => null,
                'kbc_rank' => $rank,
                'kbc_status' => 'active',
                'kbc_version' => 1,
                'created_by' => $actor,
                'updated_by' => $actor,
            ]);

            if ($labelIds !== []) {
                $card->labels()->attach($labelIds, ['created_by' => $actor]);
            }

            $this->activity->record([
                'kbp_id' => $project->id,
                'kbc_id' => $card->id,
                'actor_username' => $actor,
                'actor_type' => KbActorResolver::TYPE_USER,
                'action' => KbActivityService::ACTION_CARD_CREATED,
                'after' => [
                    'code' => $card->kbc_code,
                    'stage_id' => (int) $card->kbs_id,
                    'stage_code' => $stage->kbs_code,
                    'stage_name' => $stage->kbs_name,
                ],
                'meta' => [
                    'labels' => $labels->map(fn (KbLabel $label) => [
                        'id' => (int) $label->id,
                        'name' => $label->kbl_name,
                    ])->values()->all(),
                ],
            ]);

            if ($completedAt !== null) {
                $this->activity->record([
                    'kbp_id' => $project->id,
                    'kbc_id' => $card->id,
                    'actor_username' => $actor,
                    'actor_type' => KbActorResolver::TYPE_USER,
                    'action' => KbActivityService::ACTION_COMPLETED,
                    'before' => null,
                    'after' => $completedAt,
                ]);
            }

            return $card->refresh()->load(['stage', 'labels']);
        });
    }

    public function updateCard(KbCard $card, string $actor, array $data, int $version): KbCard
    {
        return DB::connection('sqlsrv_kanban')->transaction(function () use ($card, $actor, $data, $version) {
            $current = $this->lockedCard($card, $version);

            $newTitle = array_key_exists('title', $data) ? $data['title'] : $current->kbc_title;
            $newDescription = array_key_exists('description', $data) ? $data['description'] : $current->kbc_desc;
            $newType = array_key_exists('type', $data) ? KbCardOptions::normalizeType($data['type']) : $current->kbc_type;
            $newPriority = array_key_exists('priority', $data) ? KbCardOptions::normalizePriority($data['priority']) : $current->kbc_priority;
            $newStart = array_key_exists('start_date', $data) ? $data['start_date'] : $current->kbc_start_date?->toDateTimeString();
            $newDue = array_key_exists('due_date', $data) ? $data['due_date'] : $current->kbc_due_date?->toDateTimeString();
            $newProgress = array_key_exists('progress', $data)
                ? ($data['progress'] === null ? null : (int) $data['progress'])
                : $current->kbc_progress;

            $this->assertDates($newStart, $newDue);

            $labelIds = array_key_exists('label_ids', $data) ? $this->normalizeIds($data['label_ids'] ?? []) : null;
            $newLabels = $labelIds !== null ? $this->labelsForProject($current->kbp_id, $labelIds) : null;

            $cardChanges = [];
            $before = [];
            $after = [];

            if ($newTitle !== $current->kbc_title) {
                $cardChanges['kbc_title'] = $newTitle;
                $before['title'] = $current->kbc_title;
                $after['title'] = $newTitle;
            }

            if ($newDescription !== $current->kbc_desc) {
                $cardChanges['kbc_desc'] = $newDescription;
                $before['description'] = $current->kbc_desc;
                $after['description'] = $newDescription;
            }

            if ($newType !== $current->kbc_type) {
                $cardChanges['kbc_type'] = $newType;
                $before['type'] = $current->kbc_type;
                $after['type'] = $newType;
            }

            if ($newPriority !== $current->kbc_priority) {
                $cardChanges['kbc_priority'] = $newPriority;
                $before['priority'] = $current->kbc_priority;
                $after['priority'] = $newPriority;
            }

            if ($newProgress !== $current->kbc_progress) {
                $cardChanges['kbc_progress'] = $newProgress;
                $before['progress'] = $current->kbc_progress;
                $after['progress'] = $newProgress;
            }

            $oldStart = $current->kbc_start_date?->toDateTimeString();
            $oldDue = $current->kbc_due_date?->toDateTimeString();
            $normalizedStart = $this->normalizeDate($newStart);
            $normalizedDue = $this->normalizeDate($newDue);
            $startChanged = $normalizedStart !== $oldStart;
            $dueChanged = $normalizedDue !== $oldDue;

            if ($startChanged) {
                $cardChanges['kbc_start_date'] = $newStart;
            }

            if ($dueChanged) {
                $cardChanges['kbc_due_date'] = $newDue;
            }

            $oldLabels = $current->labels()->get();
            $oldLabelIds = $oldLabels->pluck('id')->map(fn ($id) => (int) $id)->all();
            $toAttach = [];
            $toDetach = [];

            if ($labelIds !== null) {
                $toAttach = array_values(array_diff($labelIds, $oldLabelIds));
                $toDetach = array_values(array_diff($oldLabelIds, $labelIds));
            }

            $hasLabelChanges = $toAttach !== [] || $toDetach !== [];
            $hasAnyChange = $cardChanges !== [] || $hasLabelChanges;

            if (!$hasAnyChange) {
                return $current->load(['stage', 'labels']);
            }

            $update = $cardChanges;
            $update['updated_by'] = $actor;
            $update['updated_at'] = now();
            $update['kbc_version'] = DB::raw('kbc_version + 1');

            $affected = KbCard::where('id', $current->id)
                ->where('kbc_version', $version)
                ->update($update);

            if ($affected !== 1) {
                throw $this->stale($current);
            }

            if ($labelIds !== null) {
                if ($toDetach !== []) {
                    $current->labels()->detach($toDetach);
                }

                if ($toAttach !== []) {
                    $current->labels()->attach($toAttach, ['created_by' => $actor]);
                }
            }

            if ($before !== []) {
                $this->activity->record([
                    'kbp_id' => $current->kbp_id,
                    'kbc_id' => $current->id,
                    'actor_username' => $actor,
                    'actor_type' => KbActorResolver::TYPE_USER,
                    'action' => KbActivityService::ACTION_CARD_UPDATED,
                    'before' => $before,
                    'after' => $after,
                ]);
            }

            if ($startChanged) {
                $this->activity->record([
                    'kbp_id' => $current->kbp_id,
                    'kbc_id' => $current->id,
                    'actor_username' => $actor,
                    'actor_type' => KbActorResolver::TYPE_USER,
                    'action' => KbActivityService::ACTION_START_DATE_CHANGED,
                    'before' => $oldStart,
                    'after' => $normalizedStart,
                ]);
            }

            if ($dueChanged) {
                $this->activity->record([
                    'kbp_id' => $current->kbp_id,
                    'kbc_id' => $current->id,
                    'actor_username' => $actor,
                    'actor_type' => KbActorResolver::TYPE_USER,
                    'action' => KbActivityService::ACTION_DUE_DATE_CHANGED,
                    'before' => $oldDue,
                    'after' => $normalizedDue,
                ]);
            }

            if ($newLabels !== null) {
                $oldById = $oldLabels->keyBy('id');
                $newById = $newLabels->keyBy('id');

                foreach ($toAttach as $labelId) {
                    $label = $newById->get($labelId);
                    $this->activity->record([
                        'kbp_id' => $current->kbp_id,
                        'kbc_id' => $current->id,
                        'actor_username' => $actor,
                        'actor_type' => KbActorResolver::TYPE_USER,
                        'action' => KbActivityService::ACTION_LABEL_ADDED,
                        'meta' => ['label_id' => (int) $labelId, 'label_name' => $label?->kbl_name],
                    ]);
                }

                foreach ($toDetach as $labelId) {
                    $label = $oldById->get($labelId);
                    $this->activity->record([
                        'kbp_id' => $current->kbp_id,
                        'kbc_id' => $current->id,
                        'actor_username' => $actor,
                        'actor_type' => KbActorResolver::TYPE_USER,
                        'action' => KbActivityService::ACTION_LABEL_REMOVED,
                        'meta' => ['label_id' => (int) $labelId, 'label_name' => $label?->kbl_name],
                    ]);
                }
            }

            return KbCard::findOrFail($current->id)->load(['stage', 'labels']);
        });
    }

    public function assignCard(KbCard $card, string $actor, ?string $assignee, int $version): KbCard
    {
        $result = DB::connection('sqlsrv_kanban')->transaction(function () use ($card, $actor, $assignee, $version) {
            $current = $this->lockedCard($card, $version);
            $assignee = $this->normalizeUsername($assignee);
            $this->assertAssignee($current->kbp_id, $assignee);

            if ($current->kbc_assignee === $assignee) {
                return [
                    'card' => $current->load(['stage', 'labels']),
                    'changed' => false,
                    'assignee' => $assignee,
                ];
            }

            $affected = KbCard::where('id', $current->id)
                ->where('kbc_version', $version)
                ->update([
                    'kbc_assignee' => $assignee,
                    'updated_by' => $actor,
                    'updated_at' => now(),
                    'kbc_version' => DB::raw('kbc_version + 1'),
                ]);

            if ($affected !== 1) {
                throw $this->stale($current);
            }

            $action = $current->kbc_assignee === null && $assignee !== null
                ? KbActivityService::ACTION_ASSIGNED
                : KbActivityService::ACTION_REASSIGNED;

            $this->activity->record([
                'kbp_id' => $current->kbp_id,
                'kbc_id' => $current->id,
                'actor_username' => $actor,
                'actor_type' => KbActorResolver::TYPE_USER,
                'action' => $action,
                'before' => $current->kbc_assignee,
                'after' => $assignee,
            ]);

            return [
                'card' => KbCard::findOrFail($current->id)->load(['stage', 'labels']),
                'changed' => true,
                'assignee' => $assignee,
            ];
        });

        if ($result['changed'] && $result['assignee'] !== null && $result['assignee'] !== $actor) {
            try {
                $this->notifications->notifyAssigned($result['card'], $actor, $result['assignee']);
            } catch (\Throwable $e) {
                Log::error('Promasys assignment notification failed', [
                    'card_id' => (int) $result['card']->id,
                    'card_code' => $result['card']->kbc_code,
                    'recipient' => $result['assignee'],
                    'event' => 'assigned',
                    'error' => $e->getMessage(),
                ]);
            }
        }

        // Promasys is the source of truth for a linked ticket's execution
        // fields; push the card changes back onto the ticket.
        app(\App\Services\TICKETING\TicketCardSyncService::class)
            ->syncTicketFromCard($result['card'], $actor);

        return $result['card'];
    }

    public function archiveCard(KbCard $card, string $actor, int $version): KbCard
    {
        return $this->transitionStatus(
            $card,
            $actor,
            $version,
            'archived',
            KbActivityService::ACTION_ARCHIVED
        );
    }

    public function cancelCard(KbCard $card, string $actor, int $version): KbCard
    {
        return $this->transitionStatus(
            $card,
            $actor,
            $version,
            'cancelled',
            KbActivityService::ACTION_CANCELLED
        );
    }

    public function moveCard(
        KbCard $card,
        string $actor,
        int $targetStageId,
        ?int $beforeCardId,
        ?int $afterCardId,
        int $version
    ): KbCard {
        $moved = DB::connection('sqlsrv_kanban')->transaction(function () use ($card, $actor, $targetStageId, $beforeCardId, $afterCardId, $version) {
            $current = $this->lockedCard($card, $version);
            $current->loadMissing('stage');

            if ($current->kbc_status !== 'active') {
                throw new KbCardConflictException('CARD_NOT_ACTIVE', $current, 'Card is not active.');
            }

            $targetStage = KbStage::where('id', $targetStageId)
                ->where('kbp_id', $current->kbp_id)
                ->where('kbs_is_active', true)
                ->first();

            if (!$targetStage) {
                throw $this->invalidMove([
                    'target_stage_id' => ['Target stage does not belong to this project or is inactive.'],
                ]);
            }

            $isSameStage = (int) $current->kbs_id === (int) $targetStage->id;

            if (!$isSameStage && $targetStage->kbs_wip_limit !== null) {
                $currentWip = $this->wip->lockAndCount($targetStage);

                if ($currentWip + 1 > (int) $targetStage->kbs_wip_limit) {
                    throw new KbWipLimitException([
                        'stage' => [
                            'id' => (int) $targetStage->id,
                            'name' => $targetStage->kbs_name,
                        ],
                        'current' => $currentWip,
                        'limit' => (int) $targetStage->kbs_wip_limit,
                    ]);
                }
            }

            $targetCards = $this->targetStageCards($targetStage, (int) $current->id);
            $targetIds = $targetCards->pluck('id')->map(fn ($id) => (int) $id)->all();

            if ($beforeCardId !== null && !in_array($beforeCardId, $targetIds, true)) {
                throw $this->invalidMove([
                    'before_card_id' => ['Before card is not an active card in the target stage.'],
                ]);
            }

            if ($afterCardId !== null && !in_array($afterCardId, $targetIds, true)) {
                throw $this->invalidMove([
                    'after_card_id' => ['After card is not an active card in the target stage.'],
                ]);
            }

            if ($beforeCardId !== null && $afterCardId !== null && $beforeCardId === $afterCardId) {
                throw $this->invalidMove([
                    'before_card_id' => ['Before and after cards must be different.'],
                ]);
            }

            $count = count($targetIds);
            $beforeIndex = $beforeCardId !== null ? array_search($beforeCardId, $targetIds, true) : null;
            $afterIndex = $afterCardId !== null ? array_search($afterCardId, $targetIds, true) : null;

            if ($beforeCardId === null && $afterCardId === null) {
                if ($count !== 0) {
                    throw $this->invalidMove([
                        'after_card_id' => ['Both position hints may be null only for an empty target stage.'],
                    ]);
                }
            } elseif ($beforeCardId === null) {
                if ($afterIndex !== 0) {
                    throw $this->invalidMove([
                        'after_card_id' => ['After card must be the first card in the target stage.'],
                    ]);
                }
            } elseif ($afterCardId === null) {
                if ($beforeIndex !== $count - 1) {
                    throw $this->invalidMove([
                        'before_card_id' => ['Before card must be the last card in the target stage.'],
                    ]);
                }
            } elseif ($afterIndex !== $beforeIndex + 1) {
                throw $this->invalidMove([
                    'before_card_id' => ['Before and after cards must be adjacent in the target stage.'],
                ]);
            }

            if ($isSameStage) {
                $fullStageCards = KbCard::where('kbp_id', $current->kbp_id)
                    ->where('kbs_id', $targetStage->id)
                    ->where('kbc_status', 'active')
                    ->orderBy('kbc_rank')
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                $currentIndex = $fullStageCards->search(
                    fn (KbCard $item) => (int) $item->id === (int) $current->id
                );

                if ($currentIndex !== false) {
                    $currentBefore = $currentIndex > 0
                        ? (int) $fullStageCards[$currentIndex - 1]->id
                        : null;
                    $currentAfter = $currentIndex < $fullStageCards->count() - 1
                        ? (int) $fullStageCards[$currentIndex + 1]->id
                        : null;

                    if ($currentBefore === $beforeCardId && $currentAfter === $afterCardId) {
                        return $current->load(['stage', 'labels']);
                    }
                }
            }

            try {
                $rank = $this->rankForPosition($targetCards, $beforeCardId, $afterCardId);
            } catch (\RuntimeException $e) {
                if ($e->getMessage() !== 'RANK_SPACE_EXHAUSTED') {
                    throw $e;
                }

                $this->rebalanceStage($targetStage, (int) $current->id);
                $targetCards = $this->targetStageCards($targetStage, (int) $current->id);

                try {
                    $rank = $this->rankForPosition($targetCards, $beforeCardId, $afterCardId);
                } catch (\RuntimeException $inner) {
                    throw $this->invalidMove([
                        'rank' => ['Unable to allocate a rank for the requested position.'],
                    ]);
                }
            }

            $sourceStage = $current->stage;
            $sourceType = $sourceStage?->kbs_type;
            $targetType = $targetStage->kbs_type;
            $completedAt = $current->kbc_completed_at;
            $completionAction = null;

            $update = [
                'kbs_id' => $targetStage->id,
                'kbc_rank' => $rank,
                'updated_by' => $actor,
                'updated_at' => now(),
                'kbc_version' => DB::raw('kbc_version + 1'),
            ];

            if (!$isSameStage) {
                if ($sourceType !== 'done' && $targetType === 'done') {
                    $completedAt = now();
                    $update['kbc_completed_at'] = $completedAt;
                    $completionAction = KbActivityService::ACTION_COMPLETED;
                } elseif ($sourceType === 'done' && $targetType !== 'done') {
                    $completedAt = null;
                    $update['kbc_completed_at'] = null;
                    $completionAction = KbActivityService::ACTION_REOPENED;
                }
            }

            $affected = KbCard::where('id', $current->id)
                ->where('kbc_version', $version)
                ->update($update);

            if ($affected !== 1) {
                throw $this->stale($current);
            }

            $stageSnapshot = fn (KbStage $stage) => [
                'id' => (int) $stage->id,
                'code' => $stage->kbs_code,
                'name' => $stage->kbs_name,
                'type' => $stage->kbs_type,
            ];

            if ($isSameStage) {
                $this->activity->record([
                    'kbp_id' => $current->kbp_id,
                    'kbc_id' => $current->id,
                    'actor_username' => $actor,
                    'actor_type' => KbActorResolver::TYPE_USER,
                    'action' => KbActivityService::ACTION_CARD_REORDERED,
                    'before' => ['stage' => $stageSnapshot($targetStage), 'rank' => $current->kbc_rank],
                    'after' => ['stage' => $stageSnapshot($targetStage), 'rank' => $rank],
                ]);
            } else {
                $this->activity->record([
                    'kbp_id' => $current->kbp_id,
                    'kbc_id' => $current->id,
                    'actor_username' => $actor,
                    'actor_type' => KbActorResolver::TYPE_USER,
                    'action' => KbActivityService::ACTION_CARD_MOVED,
                    'before' => [
                        'stage' => $sourceStage ? $stageSnapshot($sourceStage) : null,
                        'rank' => $current->kbc_rank,
                    ],
                    'after' => [
                        'stage' => $stageSnapshot($targetStage),
                        'rank' => $rank,
                    ],
                ]);

                if ($completionAction !== null) {
                    $this->activity->record([
                        'kbp_id' => $current->kbp_id,
                        'kbc_id' => $current->id,
                        'actor_username' => $actor,
                        'actor_type' => KbActorResolver::TYPE_USER,
                        'action' => $completionAction,
                        'before' => $completionAction === KbActivityService::ACTION_REOPENED
                            ? $current->kbc_completed_at
                            : null,
                        'after' => $completionAction === KbActivityService::ACTION_COMPLETED
                            ? $completedAt
                            : null,
                    ]);
                }
            }

            return KbCard::findOrFail($current->id)->load(['stage', 'labels']);
        });

        app(\App\Services\TICKETING\TicketCardSyncService::class)
            ->syncTicketFromCard($moved, $actor);

        return $moved;
    }

    protected function targetStageCards(KbStage $stage, int $excludeCardId): Collection
    {
        return KbCard::where('kbp_id', $stage->kbp_id)
            ->where('kbs_id', $stage->id)
            ->where('kbc_status', 'active')
            ->where('id', '<>', $excludeCardId)
            ->orderBy('kbc_rank')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }

    protected function rebalanceStage(KbStage $stage, int $excludeCardId): void
    {
        $cards = $this->targetStageCards($stage, $excludeCardId);
        $ranks = $this->ranks->rebalance($cards->count());

        foreach ($cards as $index => $card) {
            KbCard::where('id', $card->id)->update(['kbc_rank' => $ranks[$index]]);
        }
    }

    protected function rankForPosition(Collection $targetCards, ?int $beforeCardId, ?int $afterCardId): string
    {
        if ($targetCards->isEmpty()) {
            return $this->ranks->rankForAppend(null);
        }

        $before = $beforeCardId !== null
            ? $targetCards->first(fn (KbCard $item) => (int) $item->id === $beforeCardId)
            : null;
        $after = $afterCardId !== null
            ? $targetCards->first(fn (KbCard $item) => (int) $item->id === $afterCardId)
            : null;

        if ($before === null && $after === null) {
            return $this->ranks->rankForAppend(null);
        }

        if ($before === null) {
            return $this->ranks->rankBetween(null, (string) $after->kbc_rank);
        }

        if ($after === null) {
            return $this->ranks->rankBetween((string) $before->kbc_rank, null);
        }

        return $this->ranks->rankBetween((string) $before->kbc_rank, (string) $after->kbc_rank);
    }

    protected function invalidMove(array $errors): KbValidationException
    {
        return new KbValidationException(array_merge(['code' => 'INVALID_CARD_MOVE'], $errors));
    }

    protected function transitionStatus(KbCard $card, string $actor, int $version, string $status, string $action): KbCard
    {
        $result = DB::connection('sqlsrv_kanban')->transaction(function () use ($card, $actor, $version, $status, $action) {
            $current = $this->lockedCard($card, $version);

            if ($current->kbc_status !== 'active') {
                throw new KbCardConflictException(
                    'INVALID_CARD_STATUS_TRANSITION',
                    $current,
                    'Invalid card status transition.'
                );
            }

            $affected = KbCard::where('id', $current->id)
                ->where('kbc_version', $version)
                ->update([
                    'kbc_status' => $status,
                    'updated_by' => $actor,
                    'updated_at' => now(),
                    'kbc_version' => DB::raw('kbc_version + 1'),
                ]);

            if ($affected !== 1) {
                throw $this->stale($current);
            }

            $this->activity->record([
                'kbp_id' => $current->kbp_id,
                'kbc_id' => $current->id,
                'actor_username' => $actor,
                'actor_type' => KbActorResolver::TYPE_USER,
                'action' => $action,
                'before' => $current->kbc_status,
                'after' => $status,
            ]);

            return KbCard::findOrFail($current->id)->load(['stage', 'labels']);
        });

        app(\App\Services\TICKETING\TicketCardSyncService::class)
            ->syncTicketFromCard($result, $actor);

        return $result;
    }

    protected function lockedCard(KbCard $card, int $version): KbCard
    {
        $current = KbCard::where('id', $card->id)->lockForUpdate()->first();

        if (!$current || (int) $current->kbc_version !== $version) {
            throw $this->stale($current ?? $card);
        }

        return $current;
    }

    protected function stale(KbCard $card): KbCardConflictException
    {
        $current = KbCard::find($card->id) ?? $card;

        return new KbCardConflictException(
            'STALE_CARD',
            $current,
            'Card has been updated. Please reload.'
        );
    }

    protected function parentCard(KbProject $project, $parentId): ?KbCard
    {
        if ($parentId === null || $parentId === '') {
            return null;
        }

        $parent = KbCard::where('id', (int) $parentId)
            ->where('kbp_id', $project->id)
            ->where('kbc_status', 'active')
            ->first();

        if (!$parent) {
            throw new KbValidationException([
                'parent_id' => ['Parent card does not belong to this project or is inactive.'],
            ]);
        }

        if ($parent->kbc_parent_id !== null) {
            throw new KbValidationException([
                'parent_id' => ['Child cards cannot contain other child cards.'],
            ]);
        }

        return $parent;
    }

    protected function assertAssignee(int $projectId, ?string $assignee): void
    {
        if ($assignee === null) {
            return;
        }

        if (!$this->users->existsActive($assignee)) {
            throw new KbValidationException([
                'assignee' => ['User not found or inactive.'],
            ]);
        }

        $isMember = KbMember::where('kbp_id', $projectId)
            ->where('kbm_username', $assignee)
            ->exists();

        if (!$isMember) {
            throw new KbValidationException([
                'assignee' => ['User is not a member of this project.'],
            ]);
        }
    }

    protected function assertDates($start, $due): void
    {
        if ($start === null || $start === '' || $due === null || $due === '') {
            return;
        }

        if (strtotime((string) $start) > strtotime((string) $due)) {
            throw new KbValidationException([
                'start_date' => ['Start date must be on or before due date.'],
            ]);
        }
    }

    protected function labelsForProject(int $projectId, array $labelIds): Collection
    {
        if ($labelIds === []) {
            return collect();
        }

        $labels = KbLabel::where('kbp_id', $projectId)
            ->whereIn('id', $labelIds)
            ->get();

        if ($labels->count() !== count($labelIds)) {
            throw new KbValidationException([
                'label_ids' => ['One or more labels do not belong to this project.'],
            ]);
        }

        return $labels;
    }

    protected function normalizeIds($ids): array
    {
        return array_values(array_unique(array_map('intval', (array) $ids)));
    }

    protected function normalizeUsername($username): ?string
    {
        $username = trim((string) $username);

        return $username === '' ? null : $username;
    }

    protected function normalizeDate($value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            return Carbon::parse($value)->toDateTimeString();
        } catch (\Throwable $e) {
            return null;
        }
    }
}
