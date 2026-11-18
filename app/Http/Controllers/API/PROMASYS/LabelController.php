<?php

namespace App\Http\Controllers\API\PROMASYS;

use App\Http\Controllers\API\PORTAL\BaseController;
use App\Http\Requests\PROMASYS\ImportLabelsRequest;
use App\Http\Requests\PROMASYS\StoreLabelRequest;
use App\Http\Requests\PROMASYS\UpdateLabelRequest;
use App\Models\PROMASYS\KbLabel;
use App\Models\PROMASYS\KbProject;
use App\Services\PROMASYS\KbActorResolver;
use App\Services\PROMASYS\KbLabelService;
use App\Services\PROMASYS\KbPermissionService;
use Illuminate\Http\Request;

class LabelController extends BaseController
{
    public function __construct(
        protected KbPermissionService $permissions,
        protected KbLabelService $labels,
        protected KbActorResolver $actors
    ) {
    }

    public function index(Request $request, KbProject $project)
    {
        $actor = $this->actor($request);

        if (!$this->permissions->can($project->id, $actor, KbPermissionService::ABILITY_VIEW)) {
            return $this->handleError('Forbidden.', [], 403);
        }

        $labels = KbLabel::where('kbp_id', $project->id)
            ->orderBy('kbl_name')
            ->get();

        return $this->handleResponse(
            $labels->map(fn (KbLabel $label) => $this->labelPayload($label))->values(),
            'Data Found !'
        );
    }

    public function store(StoreLabelRequest $request, KbProject $project)
    {
        $actor = $this->actor($request);

        if (!$this->permissions->can($project->id, $actor, KbPermissionService::ABILITY_MANAGE_LABELS)) {
            return $this->handleError('Forbidden.', [], 403);
        }

        $label = $this->labels->createLabel($project, $actor, $request->validated());

        return $this->handleResponse($this->labelPayload($label), 'Label created.');
    }

    public function import(ImportLabelsRequest $request, KbProject $project)
    {
        $actor = $this->actor($request);

        if (!$this->permissions->can($project->id, $actor, KbPermissionService::ABILITY_MANAGE_LABELS)) {
            return $this->handleError('Forbidden.', [], 403);
        }

        $result = $this->labels->importLabels(
            $project,
            $actor,
            array_map('intval', (array) $request->input('label_ids', []))
        );

        return $this->handleResponse([
            'created' => collect($result['created'])
                ->map(fn (KbLabel $label) => $this->labelPayload($label))
                ->values()
                ->all(),
            'skipped' => $result['skipped'],
        ], 'Labels reused.');
    }

    public function update(UpdateLabelRequest $request, KbLabel $label)
    {
        $actor = $this->actor($request);

        if (!$this->permissions->can($label->kbp_id, $actor, KbPermissionService::ABILITY_MANAGE_LABELS)) {
            return $this->handleError('Forbidden.', [], 403);
        }

        $label = $this->labels->updateLabel($label, $actor, $request->validated());

        return $this->handleResponse($this->labelPayload($label), 'Label updated.');
    }

    public function destroy(Request $request, KbLabel $label)
    {
        $actor = $this->actor($request);

        if (!$this->permissions->can($label->kbp_id, $actor, KbPermissionService::ABILITY_MANAGE_LABELS)) {
            return $this->handleError('Forbidden.', [], 403);
        }

        if ($this->labels->isAttached($label)) {
            return $this->handleError('Label is in use.', [
                'code' => 'LABEL_IN_USE',
            ], 409);
        }

        $this->labels->deleteLabel($label);

        return $this->handleResponse([], 'Label deleted.');
    }

    protected function actor(Request $request): string
    {
        return $this->actors->fromRequest($request)['username'];
    }

    protected function labelPayload(KbLabel $label): array
    {
        return [
            'id' => (int) $label->id,
            'project_id' => (int) $label->kbp_id,
            'name' => $label->kbl_name,
            'color' => $label->kbl_color,
            'created_by' => $label->created_by,
            'created_at' => $label->created_at,
            'updated_at' => $label->updated_at,
        ];
    }
}
