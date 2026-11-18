<?php

namespace App\Services\PROMASYS;

use App\Models\PORTAL\PortalApp;
use App\Models\PORTAL\PortalRoleAppMap;

class EloquentPromasysPortalStore implements PromasysPortalStore
{
    public function upsertApp(array $values): array
    {
        $code = $values['am_app_code'];
        $drawer = (bool) ($values['am_is_drawer'] ?? false);
        $payload = $values;
        unset($payload['am_app_code'], $payload['am_is_drawer']);

        $app = PortalApp::updateOrCreate(['am_app_code' => $code], $payload);
        $app->forceFill(['am_is_drawer' => $drawer])->save();

        return $app->refresh()->toArray();
    }

    public function firstOrCreateRoleMap(int $roleId, string $appCode, array $values): array
    {
        $map = PortalRoleAppMap::firstOrCreate(
            ['rm_role_id' => $roleId, 'am_app_id' => $appCode],
            $values
        );

        return $map->toArray();
    }
}
