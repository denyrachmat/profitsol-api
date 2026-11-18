<?php

namespace App\Services\PROMASYS;

use App\Exceptions\PROMASYS\KbForbiddenException;
use App\Models\PORTAL\PortalRoleAppMap;
use App\Models\PORTAL\PortalRoleUserMap;
use App\Models\PROMASYS\KbMember;

class KbPermissionService
{
    public const ROLE_OWNER = 'owner';
    public const ROLE_ADMIN = 'admin';
    public const ROLE_MEMBER = 'member';
    public const ROLE_VIEWER = 'viewer';

    public const ABILITY_VIEW = 'view';
    public const ABILITY_CREATE_CARD = 'create_card';
    public const ABILITY_EDIT_CARD = 'edit_card';
    public const ABILITY_MOVE_CARD = 'move_card';
    public const ABILITY_COMMENT = 'comment';
    public const ABILITY_MANAGE_STAGES = 'manage_stages';
    public const ABILITY_MANAGE_LABELS = 'manage_labels';
    public const ABILITY_MANAGE_MEMBERS = 'manage_members';
    public const ABILITY_MANAGE_PROJECT = 'manage_project';

    public const ABILITIES = [
        self::ABILITY_VIEW,
        self::ABILITY_CREATE_CARD,
        self::ABILITY_EDIT_CARD,
        self::ABILITY_MOVE_CARD,
        self::ABILITY_COMMENT,
        self::ABILITY_MANAGE_STAGES,
        self::ABILITY_MANAGE_LABELS,
        self::ABILITY_MANAGE_MEMBERS,
        self::ABILITY_MANAGE_PROJECT,
    ];

    protected const ABILITY_ROLES = [
        self::ABILITY_VIEW => [
            self::ROLE_OWNER,
            self::ROLE_ADMIN,
            self::ROLE_MEMBER,
            self::ROLE_VIEWER,
        ],
        self::ABILITY_CREATE_CARD => [
            self::ROLE_OWNER,
            self::ROLE_ADMIN,
            self::ROLE_MEMBER,
        ],
        self::ABILITY_EDIT_CARD => [
            self::ROLE_OWNER,
            self::ROLE_ADMIN,
            self::ROLE_MEMBER,
        ],
        self::ABILITY_MOVE_CARD => [
            self::ROLE_OWNER,
            self::ROLE_ADMIN,
            self::ROLE_MEMBER,
        ],
        self::ABILITY_COMMENT => [
            self::ROLE_OWNER,
            self::ROLE_ADMIN,
            self::ROLE_MEMBER,
        ],
        self::ABILITY_MANAGE_STAGES => [
            self::ROLE_OWNER,
            self::ROLE_ADMIN,
        ],
        self::ABILITY_MANAGE_LABELS => [
            self::ROLE_OWNER,
            self::ROLE_ADMIN,
        ],
        self::ABILITY_MANAGE_MEMBERS => [
            self::ROLE_OWNER,
            self::ROLE_ADMIN,
        ],
        self::ABILITY_MANAGE_PROJECT => [
            self::ROLE_OWNER,
        ],
    ];

    public function portalHasAppAccess(string $username): bool
    {
        $username = trim($username);

        if ($username === '') {
            return false;
        }

        $roleIds = PortalRoleUserMap::where('u_username', $username)->pluck('rm_role_id');

        if ($roleIds->isEmpty()) {
            return false;
        }

        return PortalRoleAppMap::where('am_app_id', PromasysPortalAppCode::resolve())
            ->whereIn('rm_role_id', $roleIds)
            ->exists();
    }

    public function projectRole(int $projectId, string $username): ?string
    {
        $role = KbMember::where('kbp_id', $projectId)
            ->where('kbm_username', trim($username))
            ->value('kbm_role');

        return $role !== null ? (string) $role : null;
    }

    public function roleAllows(?string $role, string $ability): bool
    {
        if ($role === null || !isset(self::ABILITY_ROLES[$ability])) {
            return false;
        }

        return in_array($role, self::ABILITY_ROLES[$ability], true);
    }

    public function permissionsForRole(?string $role): array
    {
        $permissions = ['role' => $role];

        foreach (self::ABILITIES as $ability) {
            $permissions['can_' . $ability] = $this->roleAllows($role, $ability);
        }

        return $permissions;
    }

    public function permissionsFor(int $projectId, string $username): array
    {
        if (!$this->portalHasAppAccess($username)) {
            return $this->permissionsForRole(null);
        }

        return $this->permissionsForRole($this->projectRole($projectId, $username));
    }

    public function can(int $projectId, string $username, string $ability): bool
    {
        if (!$this->portalHasAppAccess($username)) {
            return false;
        }

        return $this->roleAllows($this->projectRole($projectId, $username), $ability);
    }

    public function assert(int $projectId, string $username, string $ability): void
    {
        if (!$this->can($projectId, $username, $ability)) {
            throw new KbForbiddenException('You are not allowed to perform this action.');
        }
    }
}
