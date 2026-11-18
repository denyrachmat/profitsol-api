<?php

namespace App\Services\PROMASYS;

use App\Exceptions\PROMASYS\PromasysConfigurationException;

final class PromasysPortalAppCode
{
    public const CONFIG_KEY = 'promasys.portal_app_code';

    public static function resolve(): string
    {
        $value = config(self::CONFIG_KEY);
        $code = is_string($value) ? trim($value) : '';

        if ($code === '') {
            throw new PromasysConfigurationException(
                'Promasys configuration error: PROMASYS_PORTAL_APP_CODE is not configured.'
            );
        }

        return $code;
    }
}
