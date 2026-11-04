<?php

namespace App\Services\CMS;

use App\Models\CMS\FormSubmissionItem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class FormSubmissionItemClaimer
{
    public function __construct(private ?FormSubmissionItemState $state = null)
    {
    }

    public function claim(int $itemId, ?string $lockedBy = null): ?FormSubmissionItem
    {
        $item = FormSubmissionItem::query()->find($itemId);
        if ($item === null) {
            return null;
        }

        $state = $this->state ?? new FormSubmissionItemState();
        if (!$state->isClaimable($item->toArray())) {
            return null;
        }

        $now = now();
        $stale = $now->copy()->subSeconds(FormSubmissionItemState::STALE_SECONDS);
        $lockedBy = $lockedBy ?? substr(gethostname() . ':' . getmypid() . ':' . Str::uuid(), 0, 100);

        $affected = DB::connection('sqlsrv_cms')
            ->table('cms_form_submission_items')
            ->where('id', $itemId)
            ->where(function ($query) use ($stale) {
                $query->whereIn('status', ['pending', 'retrying'])
                    ->orWhere(function ($query) use ($stale) {
                        $query->where('status', 'processing')
                            ->where(function ($query) use ($stale) {
                                $query->whereNull('locked_at')->orWhere('locked_at', '<', $stale);
                            });
                    });
            })
            ->update([
                'status' => 'processing',
                'locked_at' => $now,
                'locked_by' => $lockedBy,
                'attempts' => DB::raw('attempts + 1'),
                'available_at' => null,
                'started_at' => DB::raw("COALESCE(started_at, '" . $now->format('Y-m-d H:i:s.v') . "')"),
            ]);

        if ($affected !== 1) {
            return null;
        }

        return FormSubmissionItem::query()->find($itemId);
    }
}
