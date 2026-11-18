<?php

namespace App\Services\PROMASYS;

use App\Models\User;

class KbUserDirectory
{
    public function existsActive(string $username): bool
    {
        $username = trim($username);

        if ($username === '') {
            return false;
        }

        return User::where('username', $username)
            ->whereHas('det', function ($query) {
                $query->where('pud_is_active', 1);
            })
            ->exists();
    }

    public function displayNames(array $usernames): array
    {
        $usernames = array_values(array_unique(array_filter(array_map(
            fn ($username) => trim((string) $username),
            $usernames
        ))));

        if ($usernames === []) {
            return [];
        }

        return User::whereIn('username', $usernames)
            ->with('det')
            ->get()
            ->mapWithKeys(function (User $user) {
                $first = trim((string) ($user->det->pud_first_name ?? ''));
                $last = trim((string) ($user->det->pud_last_name ?? ''));
                $name = trim($first . ' ' . $last);

                return [$user->username => $name !== '' ? $name : $user->username];
            })
            ->all();
    }
}
