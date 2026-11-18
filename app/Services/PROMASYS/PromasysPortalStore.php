<?php

namespace App\Services\PROMASYS;

interface PromasysPortalStore
{
    public function upsertApp(array $values): array;

    public function firstOrCreateRoleMap(int $roleId, string $appCode, array $values): array;
}
