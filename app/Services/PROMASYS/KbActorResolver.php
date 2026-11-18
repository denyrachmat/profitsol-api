<?php

namespace App\Services\PROMASYS;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use InvalidArgumentException;

class KbActorResolver
{
    public const TYPE_USER = 'user';
    public const TYPE_SYSTEM = 'system';
    public const TYPE_AMS = 'ams';
    public const TYPE_MRS_JOB = 'mrs_job';
    public const TYPE_RPA_WORKER = 'rpa_worker';

    public const SYSTEM_TYPES = [
        self::TYPE_SYSTEM,
        self::TYPE_AMS,
        self::TYPE_MRS_JOB,
        self::TYPE_RPA_WORKER,
    ];

    public function fromRequest(Request $request): array
    {
        $user = $request->user();

        if ($user === null) {
            throw new AuthenticationException('Unauthenticated.');
        }

        return $this->fromUser($user);
    }

    public function fromUser(object $user): array
    {
        $username = trim((string) ($user->username ?? ''));

        if ($username === '') {
            throw new AuthenticationException('Authenticated user has no username.');
        }

        return ['username' => $username, 'type' => self::TYPE_USER];
    }

    public function system(string $username, string $type = self::TYPE_SYSTEM): array
    {
        $username = trim($username);

        if ($username === '') {
            throw new InvalidArgumentException('System actor username is required.');
        }

        if (!in_array($type, self::SYSTEM_TYPES, true)) {
            throw new InvalidArgumentException('Invalid system actor type.');
        }

        return ['username' => $username, 'type' => $type];
    }
}
