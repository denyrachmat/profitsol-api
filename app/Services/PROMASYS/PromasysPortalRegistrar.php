<?php

namespace App\Services\PROMASYS;

class PromasysPortalRegistrar
{
    public const APP_NAME = 'Promasys';
    public const APP_URL = 'Promasys/indexPromasys';
    public const APP_ICON = 'view_kanban';
    public const APP_DESC = 'Project Management System';
    public const SYSTEM_USER = 'SYSTEM';

    public function __construct(protected PromasysPortalStore $store)
    {
    }

    public function appDefinition(): array
    {
        return [
            'u_username' => self::SYSTEM_USER,
            'am_app_code' => $this->appCode(),
            'am_app_name' => self::APP_NAME,
            'am_app_desc' => self::APP_DESC,
            'am_app_url' => self::APP_URL,
            'am_app_icon' => self::APP_ICON,
            'am_app_parent' => null,
            'am_is_drawer' => false,
            'am_is_files' => false,
        ];
    }

    public function roleMapDefinition(int $roleId, ?string $appCode = null): array
    {
        return [
            'u_username' => self::SYSTEM_USER,
            'rm_role_id' => $roleId,
            'am_app_id' => $appCode ?? $this->appCode(),
            'am_app_parent' => null,
        ];
    }

    public function registerApp(): array
    {
        return $this->store->upsertApp($this->appDefinition());
    }

    public function registerRoles(array $roleIds): array
    {
        $results = [];
        $appCode = $this->appCode();

        foreach (array_values(array_unique(array_map('intval', $roleIds))) as $roleId) {
            if ($roleId <= 0) {
                continue;
            }

            $results[] = $this->store->firstOrCreateRoleMap(
                $roleId,
                $appCode,
                $this->roleMapDefinition($roleId, $appCode)
            );
        }

        return $results;
    }

    protected function appCode(): string
    {
        return PromasysPortalAppCode::resolve();
    }
}
