<?php

namespace App\Http\Controllers\API\PROMASYS;

use App\Http\Controllers\API\PORTAL\BaseController;
use App\Http\Requests\PROMASYS\ReorderStagesRequest;
use App\Http\Requests\PROMASYS\StoreStageRequest;
use App\Http\Requests\PROMASYS\UpdateStageRequest;
use App\Models\PROMASYS\KbProject;
use App\Models\PROMASYS\KbStage;
use App\Services\PROMASYS\KbActorResolver;
use App\Services\PROMASYS\KbPermissionService;
use App\Services\PROMASYS\KbStageService;
use DomainException;
use Illuminate\Http\Request;

class StageController extends BaseController
{
    public function __construct(
        protected KbPermissionService $permissions,
        protected KbStageService $stages,
        protected KbActorResolver $actors
    ) {
    }

    public function index(Request $request, KbProject $project)
    {
        $actor = $this->actor($request);

        if (!$this->permissions->can($project->id, $actor, KbPermissionService::ABILITY_VIEW)) {
            return $this->handleError('Forbidden.', [], 403);
        }

        $stages = KbStage::where('kbp_id', $project->id)
            ->where('kbs_is_active', true)
            ->orderBy('kbs_order')
            ->orderBy('id')
            ->get();

        return $this->handleResponse(
            $stages->map(fn (KbStage $stage) => $this->stagePayload($stage))->values(),
            'Data Found !'
        );
    }

    public function store(StoreStageRequest $request, KbProject $project)
    {
        $actor = $this->actor($request);

        if (!$this->permissions->can($project->id, $actor, KbPermissionService::ABILITY_MANAGE_STAGES)) {
            return $this->handleError('Forbidden.', [], 403);
        }

        $stage = $this->stages->createStage($project, $actor, $request->validated());

        return $this->handleResponse($this->stagePayload($stage), 'Stage created.');
    }

    public function update(UpdateStageRequest $request, KbStage $stage)
    {
        $actor = $this->actor($request);

        if (!$this->permissions->can($stage->kbp_id, $actor, KbPermissionService::ABILITY_MANAGE_STAGES)) {
            return $this->handleError('Forbidden.', [], 403);
        }

        if ($request->has('code')) {
            $code = $request->input('code');

            if (!is_string($code) || strtoupper(trim($code)) !== $stage->kbs_code) {
                return $this->handleError('Stage code is immutable.', [], 422);
            }
        }

        $stage = $this->stages->updateStage($stage, $actor, $request->validated());

        return $this->handleResponse($this->stagePayload($stage), 'Stage updated.');
    }

    public function destroy(Request $request, KbStage $stage)
    {
        $actor = $this->actor($request);

        if (!$this->permissions->can($stage->kbp_id, $actor, KbPermissionService::ABILITY_MANAGE_STAGES)) {
            return $this->handleError('Forbidden.', [], 403);
        }

        if ($this->stages->stageHasCards($stage)) {
            return $this->handleError('Stage has cards.', [
                'code' => 'STAGE_HAS_CARDS',
            ], 409);
        }

        $stage = $this->stages->deactivateStage($stage, $actor);

        return $this->handleResponse($this->stagePayload($stage), 'Stage deactivated.');
    }

    public function reorder(ReorderStagesRequest $request, KbProject $project)
    {
        $actor = $this->actor($request);

        if (!$this->permissions->can($project->id, $actor, KbPermissionService::ABILITY_MANAGE_STAGES)) {
            return $this->handleError('Forbidden.', [], 403);
        }

        $requested = array_map('intval', (array) $request->input('stage_ids', []));
        $activeStages = KbStage::where('kbp_id', $project->id)
            ->where('kbs_is_active', true)
            ->orderBy('kbs_order')
            ->orderBy('id')
            ->get();
        $activeIds = $activeStages->pluck('id')->map(fn ($id) => (int) $id)->all();

        if (count($requested) !== count(array_unique($requested))) {
            return $this->handleError('Validation failed.', [
                'stage_ids' => ['Stage IDs must be unique.'],
            ], 422);
        }

        if (count($requested) !== count($activeIds)) {
            return $this->handleError('Validation failed.', [
                'stage_ids' => ['Reorder must include every active stage exactly once.'],
            ], 422);
        }

        $foreign = array_values(array_diff($requested, $activeIds));

        if ($foreign !== []) {
            return $this->handleError('Validation failed.', [
                'stage_ids' => ['One or more stages do not belong to this project.'],
            ], 422);
        }

        $missing = array_values(array_diff($activeIds, $requested));

        if ($missing !== []) {
            return $this->handleError('Validation failed.', [
                'stage_ids' => ['Reorder must include every active stage exactly once.'],
            ], 422);
        }

        try {
            $stages = $this->stages->reorderStages($project, $actor, $requested);
        } catch (DomainException $e) {
            return $this->handleError('Validation failed.', [
                'stage_ids' => ['Stage ordering is no longer valid.'],
            ], 422);
        }

        return $this->handleResponse(
            $stages->map(fn (KbStage $stage) => $this->stagePayload($stage))->values(),
            'Stages reordered.'
        );
    }

    protected function actor(Request $request): string
    {
        return $this->actors->fromRequest($request)['username'];
    }

    protected function stagePayload(KbStage $stage): array
    {
        return [
            'id' => $stage->id,
            'project_id' => $stage->kbp_id,
            'code' => $stage->kbs_code,
            'name' => $stage->kbs_name,
            'color' => $stage->kbs_color,
            'order' => (int) $stage->kbs_order,
            'type' => $stage->kbs_type,
            'wip_limit' => $stage->kbs_wip_limit !== null ? (int) $stage->kbs_wip_limit : null,
            'is_active' => (bool) $stage->kbs_is_active,
            'created_by' => $stage->created_by,
            'updated_by' => $stage->updated_by,
            'created_at' => $stage->created_at,
            'updated_at' => $stage->updated_at,
        ];
    }
}
