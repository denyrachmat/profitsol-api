<?php

namespace App\Services\CMS;

use App\Models\CMS\FormSubmission;
use App\Models\CMS\FormSubmissionItem;

final class FormSubmissionProgressService
{
    public function recalculate(int $parentId, ?FormSubmissionItemState $state = null): array
    {
        $parent = FormSubmission::query()->find($parentId);
        if ($parent === null) {
            return [];
        }

        $statuses = FormSubmissionItem::query()
            ->where('submission_id', $parentId)
            ->pluck('status')
            ->all();

        $calculated = ($state ?? new FormSubmissionItemState())->parentStatus($statuses, (string) $parent->status);

        $attributes = [
            'status' => $calculated['status'],
            'total_items' => $calculated['total_items'],
            'completed_items' => $calculated['completed_items'],
            'failed_items' => $calculated['failed_items'],
        ];

        if (in_array($calculated['status'], ['pending', 'processing'], true)) {
            if ($parent->started_at === null) {
                $attributes['started_at'] = now();
            }
            $attributes['completed_at'] = null;
        } elseif ($parent->completed_at === null) {
            $attributes['completed_at'] = now();
        }

        $parent->update($attributes);

        return $parent->fresh()->toArray();
    }
}
