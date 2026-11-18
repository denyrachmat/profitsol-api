<?php

namespace App\Services\PROMASYS;

use App\Models\PROMASYS\KbCard;
use Illuminate\Support\Collection;

class KbCardProgress
{
    public static function effective(KbCard $card): int
    {
        $children = self::activeChildren($card);

        if ($children->isNotEmpty()) {
            $total = $children->sum(fn (KbCard $child) => self::effective($child));

            return (int) round($total / $children->count());
        }

        return self::leaf($card);
    }

    public static function summary(KbCard $card): array
    {
        $children = self::activeChildren($card);

        return [
            'progress' => self::effective($card),
            'manual_progress' => $card->kbc_progress !== null ? (int) $card->kbc_progress : null,
            'child_count' => $children->count(),
            'completed_child_count' => $children
                ->filter(fn (KbCard $child) => self::effective($child) >= 100)
                ->count(),
        ];
    }

    public static function childSummary(KbCard $child): array
    {
        return array_merge([
            'id' => (int) $child->id,
            'code' => $child->kbc_code,
            'project_id' => (int) $child->kbp_id,
            'stage_id' => (int) $child->kbs_id,
            'title' => $child->kbc_title,
            'type' => $child->kbc_type,
            'priority' => $child->kbc_priority,
            'assignee' => $child->kbc_assignee,
            'status' => $child->kbc_status,
            'completed_at' => $child->kbc_completed_at?->toDateTimeString(),
            'kbc_version' => (int) $child->kbc_version,
        ], self::summary($child));
    }

    protected static function activeChildren(KbCard $card): Collection
    {
        if (!$card->relationLoaded('children')) {
            return collect();
        }

        return $card->children
            ->filter(fn (KbCard $child) => $child->kbc_status === 'active')
            ->values();
    }

    protected static function leaf(KbCard $card): int
    {
        if ($card->kbc_completed_at !== null) {
            return 100;
        }

        if ($card->kbc_progress === null) {
            return 0;
        }

        return max(0, min(100, (int) $card->kbc_progress));
    }
}
