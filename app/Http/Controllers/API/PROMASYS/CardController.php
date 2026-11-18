<?php

namespace App\Http\Controllers\API\PROMASYS;

use App\Exceptions\PROMASYS\KbCardConflictException;
use App\Http\Controllers\API\PORTAL\BaseController;
use App\Http\Requests\PROMASYS\AssignCardRequest;
use App\Http\Requests\PROMASYS\CardLifecycleRequest;
use App\Http\Requests\PROMASYS\MoveCardRequest;
use App\Http\Requests\PROMASYS\StoreCardRequest;
use App\Http\Requests\PROMASYS\UpdateCardRequest;
use App\Models\PROMASYS\KbCard;
use App\Models\PROMASYS\KbProject;
use App\Services\PROMASYS\KbActorResolver;
use App\Services\PROMASYS\KbCardProgress;
use App\Services\PROMASYS\KbCardService;
use App\Services\PROMASYS\KbPermissionService;
use Illuminate\Http\Request;

class CardController extends BaseController
{
    public function __construct(
        protected KbPermissionService $permissions,
        protected KbCardService $cards,
        protected KbActorResolver $actors
    ) {
    }

    public function store(StoreCardRequest $request, KbProject $project)
    {
        $actor = $this->actor($request);

        if (!$this->permissions->can($project->id, $actor, KbPermissionService::ABILITY_CREATE_CARD)) {
            return $this->handleError('Forbidden.', [], 403);
        }

        $card = $this->cards->createCard($project, $actor, $request->validated());

        return $this->handleResponse($this->cardPayload($card, $actor), 'Card created.');
    }

    public function show(Request $request, KbCard $card)
    {
        $actor = $this->actor($request);

        if (!$this->permissions->can($card->kbp_id, $actor, KbPermissionService::ABILITY_VIEW)) {
            return $this->handleError('Forbidden.', [], 403);
        }

        return $this->handleResponse($this->cardPayload($card, $actor), 'Data Found !');
    }

    public function update(UpdateCardRequest $request, KbCard $card)
    {
        $actor = $this->actor($request);

        if (!$this->permissions->can($card->kbp_id, $actor, KbPermissionService::ABILITY_EDIT_CARD)) {
            return $this->handleError('Forbidden.', [], 403);
        }

        try {
            $card = $this->cards->updateCard(
                $card,
                $actor,
                $request->validated(),
                (int) $request->input('kbc_version')
            );
        } catch (KbCardConflictException $e) {
            return $this->conflict($e, $actor);
        }

        return $this->handleResponse($this->cardPayload($card, $actor), 'Card updated.');
    }

    public function move(MoveCardRequest $request, KbCard $card)
    {
        $actor = $this->actor($request);

        if (!$this->permissions->can($card->kbp_id, $actor, KbPermissionService::ABILITY_MOVE_CARD)) {
            return $this->handleError('Forbidden.', [], 403);
        }

        try {
            $card = $this->cards->moveCard(
                $card,
                $actor,
                (int) $request->input('target_stage_id'),
                $request->input('before_card_id') !== null ? (int) $request->input('before_card_id') : null,
                $request->input('after_card_id') !== null ? (int) $request->input('after_card_id') : null,
                (int) $request->input('kbc_version')
            );
        } catch (KbCardConflictException $e) {
            return $this->conflict($e, $actor);
        }

        return $this->handleResponse($this->cardPayload($card, $actor), 'Card moved.');
    }

    public function assign(AssignCardRequest $request, KbCard $card)
    {
        $actor = $this->actor($request);

        if (!$this->permissions->can($card->kbp_id, $actor, KbPermissionService::ABILITY_EDIT_CARD)) {
            return $this->handleError('Forbidden.', [], 403);
        }

        try {
            $card = $this->cards->assignCard(
                $card,
                $actor,
                $request->input('assignee'),
                (int) $request->input('kbc_version')
            );
        } catch (KbCardConflictException $e) {
            return $this->conflict($e, $actor);
        }

        return $this->handleResponse($this->cardPayload($card, $actor), 'Card assigned.');
    }

    public function archive(CardLifecycleRequest $request, KbCard $card)
    {
        $actor = $this->actor($request);

        if (!$this->permissions->can($card->kbp_id, $actor, KbPermissionService::ABILITY_EDIT_CARD)) {
            return $this->handleError('Forbidden.', [], 403);
        }

        try {
            $card = $this->cards->archiveCard($card, $actor, (int) $request->input('kbc_version'));
        } catch (KbCardConflictException $e) {
            return $this->conflict($e, $actor);
        }

        return $this->handleResponse($this->cardPayload($card, $actor), 'Card archived.');
    }

    public function cancel(CardLifecycleRequest $request, KbCard $card)
    {
        $actor = $this->actor($request);

        if (!$this->permissions->can($card->kbp_id, $actor, KbPermissionService::ABILITY_EDIT_CARD)) {
            return $this->handleError('Forbidden.', [], 403);
        }

        try {
            $card = $this->cards->cancelCard($card, $actor, (int) $request->input('kbc_version'));
        } catch (KbCardConflictException $e) {
            return $this->conflict($e, $actor);
        }

        return $this->handleResponse($this->cardPayload($card, $actor), 'Card cancelled.');
    }

    protected function actor(Request $request): string
    {
        return $this->actors->fromRequest($request)['username'];
    }

    protected function conflict(KbCardConflictException $e, string $actor)
    {
        return $this->handleError($e->getMessage(), [
            'code' => $e->conflictCode,
            'card' => $this->cardPayload($e->card, $actor),
        ], 409);
    }

    protected function cardPayload(KbCard $card, string $actor): array
    {
        $card->loadMissing(['stage', 'labels', 'children', 'parent']);

        return array_merge([
            'id' => (int) $card->id,
            'code' => $card->kbc_code,
            'project_id' => (int) $card->kbp_id,
            'parent_id' => $card->kbc_parent_id !== null ? (int) $card->kbc_parent_id : null,
            'parent' => $card->parent ? [
                'id' => (int) $card->parent->id,
                'code' => $card->parent->kbc_code,
                'project_id' => (int) $card->parent->kbp_id,
                'stage_id' => (int) $card->parent->kbs_id,
                'title' => $card->parent->kbc_title,
            ] : null,
            'stage' => $card->stage ? [
                'id' => (int) $card->stage->id,
                'code' => $card->stage->kbs_code,
                'name' => $card->stage->kbs_name,
                'type' => $card->stage->kbs_type,
                'color' => $card->stage->kbs_color,
            ] : null,
            'title' => $card->kbc_title,
            'description' => $card->kbc_desc,
            'type' => $card->kbc_type,
            'priority' => $card->kbc_priority,
            'assignee' => $card->kbc_assignee,
            'reporter' => $card->kbc_reporter,
            'start_date' => $card->kbc_start_date?->toDateTimeString(),
            'due_date' => $card->kbc_due_date?->toDateTimeString(),
            'completed_at' => $card->kbc_completed_at?->toDateTimeString(),
            'status' => $card->kbc_status,
            'rank' => $card->kbc_rank,
            'kbc_version' => (int) $card->kbc_version,
            'labels' => $card->labels->map(fn ($label) => [
                'id' => (int) $label->id,
                'name' => $label->kbl_name,
                'color' => $label->kbl_color,
            ])->values()->all(),
            'comment_count' => $card->comments()->count(),
            'permissions' => $this->permissions->permissionsFor($card->kbp_id, $actor),
        ], KbCardProgress::summary($card), [
            'children' => $card->children
                ->where('kbc_status', 'active')
                ->map(fn (KbCard $child) => KbCardProgress::childSummary($child))
                ->values()
                ->all(),
        ]);
    }
}
