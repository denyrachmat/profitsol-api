<?php

namespace App\Services\PROMASYS;

use App\Models\PORTAL\PortalNotif;

class EloquentPromasysNotificationStore implements PromasysNotificationStore
{
    public function create(array $payload): array
    {
        return PortalNotif::create($payload)->toArray();
    }
}
