<?php

namespace App\Support;

use App\Models\PORTAL\PortalGencode;
use App\Models\PORTAL\PortalRoleUserMap;

/**
 * Category visibility from FP_CATEGORY_MAPPING.
 *
 * A category is *restricted* when it appears in at least one mapping row; the
 * people allowed to view it are the mapped users plus members of the mapped
 * roles. Categories that are never mapped stay public.
 */
class CategoryAccess
{
    /**
     * Category names this user must NOT see.
     */
    public static function hiddenCategories(?string $username): array
    {
        // Off by default: the front page (pages + posts) stays public and the
        // mapping is informational. Enable with CATEGORY_MAPPING_ENFORCE=true.
        if (!config('portal.category_mapping_enforce', false)) {
            return [];
        }

        // Anonymous visitors are never restricted by the mapping (only pages
        // with an explicit role allowlist are gated).
        if (trim((string) $username) === '') {
            return [];
        }

        $rows = PortalGencode::where('pgm_code', 'FP_CATEGORY_MAPPING')
            ->get(['pgm_value2', 'pgm_value3']);

        if ($rows->isEmpty()) {
            return [];
        }

        $restricted = [];

        foreach ($rows as $row) {
            $category = trim((string) $row->pgm_value2);

            if ($category === '') {
                continue;
            }

            if (!isset($restricted[$category])) {
                $restricted[$category] = ['users' => [], 'roles' => []];
            }

            $target = trim((string) $row->pgm_value3);

            if (str_starts_with($target, 'role:')) {
                $restricted[$category]['roles'][] = (string) substr($target, 5);
            } elseif ($target !== '') {
                $restricted[$category]['users'][] = strtolower($target);
            }
        }

        $user = strtolower(trim((string) $username));
        $roles = [];

        if ($user !== '') {
            $roles = PortalRoleUserMap::whereRaw('LOWER(u_username) = ?', [$user])
                ->pluck('rm_role_id')
                ->map(fn ($roleId) => (string) $roleId)
                ->unique()
                ->values()
                ->all();
        }

        $hidden = [];

        foreach ($restricted as $category => $grant) {
            $allowed = $user !== '' && in_array($user, $grant['users'], true);

            if (!$allowed && !empty($roles) && !empty($grant['roles'])) {
                $allowed = count(array_intersect($grant['roles'], $roles)) > 0;
            }

            if (!$allowed) {
                $hidden[] = $category;
            }
        }

        return array_values(array_unique($hidden));
    }

    /**
     * Category names this user may see (from a candidate list).
     */
    public static function visibleCategories(?string $username, array $categories): array
    {
        $hidden = self::hiddenCategories($username);

        if (empty($hidden)) {
            return array_values($categories);
        }

        return array_values(array_filter($categories, function ($category) use ($hidden) {
            return !in_array($category, $hidden, true);
        }));
    }
}
