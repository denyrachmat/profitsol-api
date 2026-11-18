<?php

namespace App\Http\Controllers\API\PROMASYS;

use App\Http\Controllers\API\PORTAL\BaseController;
use App\Http\Requests\PROMASYS\StoreProjectRequest;
use App\Http\Requests\PROMASYS\UpdateProjectRequest;
use App\Models\AMS\ApprovalMaster;
use App\Models\PROMASYS\KbProject;
use App\Services\PROMASYS\KbActorResolver;
use App\Services\PROMASYS\KbPermissionService;
use App\Services\PROMASYS\KbProjectService;
use Illuminate\Http\Request;

class ProjectController extends BaseController
{
    public function __construct(
        protected KbPermissionService $permissions,
        protected KbProjectService $projects,
        protected KbActorResolver $actors
    ) {
    }

    public function index(Request $request)
    {
        $actor = $this->actor($request);

        $projects = KbProject::with(['members' => function ($query) use ($actor) {
            $query->where('kbm_username', $actor);
        }])
            ->whereHas('members', function ($query) use ($actor) {
                $query->where('kbm_username', $actor);
            })
            ->where('kbp_is_active', true)
            ->orderBy('kbp_name')
            ->get();

        $data = $projects->map(function (KbProject $project) {
            $role = $project->members->first()->kbm_role ?? null;

            return $this->projectPayload($project, $role);
        })->values();

        return $this->handleResponse($data, 'Data Found !');
    }

    public function approvalOptions()
    {
        $approvals = ApprovalMaster::orderBy('ams_title')
            ->orderBy('ams_idapv')
            ->get(['id', 'ams_idapv', 'ams_title'])
            ->map(fn (ApprovalMaster $approval) => [
                'id' => (int) $approval->id,
                'code' => $approval->ams_idapv,
                'title' => $approval->ams_title,
            ])
            ->values();

        return $this->handleResponse($approvals, 'Data Found !');
    }

    public function store(StoreProjectRequest $request)
    {
        $actor = $this->actor($request);
        $project = $this->projects->createProject($actor, $request->validated());

        return $this->handleResponse(
            $this->projectPayload($project, KbPermissionService::ROLE_OWNER),
            'Project created.'
        );
    }

    public function show(Request $request, KbProject $project)
    {
        $actor = $this->actor($request);

        if (!$this->permissions->can($project->id, $actor, KbPermissionService::ABILITY_VIEW)) {
            return $this->handleError('Forbidden.', [], 403);
        }

        $role = $this->permissions->projectRole($project->id, $actor);

        return $this->handleResponse($this->projectPayload($project, $role), 'Data Found !');
    }

    public function update(UpdateProjectRequest $request, KbProject $project)
    {
        $actor = $this->actor($request);

        if (!$this->permissions->can($project->id, $actor, KbPermissionService::ABILITY_MANAGE_PROJECT)) {
            return $this->handleError('Forbidden.', [], 403);
        }

        if ($request->has('code')) {
            $code = $request->input('code');

            if (!is_string($code) || strtoupper(trim($code)) !== $project->kbp_code) {
                return $this->handleError('Project code is immutable.', [], 422);
            }
        }

        $project = $this->projects->updateProject($project, $actor, $request->validated());
        $role = $this->permissions->projectRole($project->id, $actor);

        return $this->handleResponse($this->projectPayload($project, $role), 'Project updated.');
    }

    protected function actor(Request $request): string
    {
        return $this->actors->fromRequest($request)['username'];
    }

    protected function projectPayload(KbProject $project, ?string $role): array
    {
        return [
            'id' => $project->id,
            'code' => $project->kbp_code,
            'name' => $project->kbp_name,
            'description' => $project->kbp_desc,
            'mode' => $project->kbp_mode,
            'visibility' => $project->kbp_visibility,
            'owner' => $project->kbp_owner,
            'is_active' => (bool) $project->kbp_is_active,
            'settings' => $project->kbp_settings,
            'role' => $role,
            'permissions' => $this->permissions->permissionsForRole($role),
            'created_at' => $project->created_at,
            'updated_at' => $project->updated_at,
        ];
    }
}
