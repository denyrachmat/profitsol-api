<?php

namespace App\Http\Controllers\API\PROMASYS;

use App\Http\Controllers\API\PORTAL\BaseController;
use App\Http\Requests\PROMASYS\StoreMemberRequest;
use App\Models\PROMASYS\KbMember;
use App\Models\PROMASYS\KbProject;
use App\Services\PROMASYS\KbActorResolver;
use App\Services\PROMASYS\KbPermissionService;
use App\Services\PROMASYS\KbProjectService;
use App\Services\PROMASYS\KbUserDirectory;
use Illuminate\Http\Request;

class MemberController extends BaseController
{
    public function __construct(
        protected KbPermissionService $permissions,
        protected KbProjectService $projects,
        protected KbUserDirectory $users,
        protected KbActorResolver $actors
    ) {
    }

    public function index(Request $request, KbProject $project)
    {
        $actor = $this->actor($request);

        if (!$this->permissions->can($project->id, $actor, KbPermissionService::ABILITY_VIEW)) {
            return $this->handleError('Forbidden.', [], 403);
        }

        $members = KbMember::where('kbp_id', $project->id)
            ->orderBy('kbm_role')
            ->orderBy('kbm_username')
            ->get();

        $names = $this->users->displayNames($members->pluck('kbm_username')->all());
        $data = $members->map(fn (KbMember $member) => $this->memberPayload($member, $names))->values();

        return $this->handleResponse($data, 'Data Found !');
    }

    public function store(StoreMemberRequest $request, KbProject $project)
    {
        $actor = $this->actor($request);

        if (!$this->permissions->can($project->id, $actor, KbPermissionService::ABILITY_MANAGE_MEMBERS)) {
            return $this->handleError('Forbidden.', [], 403);
        }

        $username = trim((string) $request->input('username'));

        if (!$this->users->existsActive($username)) {
            return $this->handleError('Validation failed.', [
                'username' => ['User not found or inactive.'],
            ], 422);
        }

        $member = $this->projects->addMember($project, $actor, $username, (string) $request->input('role'));
        $names = $this->users->displayNames([$username]);

        return $this->handleResponse($this->memberPayload($member, $names), 'Member added.');
    }

    public function destroy(Request $request, KbProject $project, string $username)
    {
        $actor = $this->actor($request);

        if (!$this->permissions->can($project->id, $actor, KbPermissionService::ABILITY_MANAGE_MEMBERS)) {
            return $this->handleError('Forbidden.', [], 403);
        }

        $username = trim($username);

        if (strcasecmp($username, $project->kbp_owner) === 0) {
            return $this->handleError('Project owner cannot be removed.', [], 422);
        }

        $member = KbMember::where('kbp_id', $project->id)
            ->where('kbm_username', $username)
            ->first();

        if (!$member) {
            return $this->handleError('Member not found.', [], 404);
        }

        if (!$this->projects->removeMember($project, $username)) {
            return $this->handleError('Member not found.', [], 404);
        }

        return $this->handleResponse([], 'Member removed.');
    }

    protected function actor(Request $request): string
    {
        return $this->actors->fromRequest($request)['username'];
    }

    protected function memberPayload(KbMember $member, array $names): array
    {
        return [
            'username' => $member->kbm_username,
            'role' => $member->kbm_role,
            'display_name' => $names[$member->kbm_username] ?? $member->kbm_username,
            'is_owner' => $member->kbm_role === KbPermissionService::ROLE_OWNER,
            'created_at' => $member->created_at,
        ];
    }
}
