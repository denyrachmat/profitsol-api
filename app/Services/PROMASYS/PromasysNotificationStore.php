<?php

namespace App\Services\PROMASYS;

interface PromasysNotificationStore
{
    public function create(array $payload): array;
}
