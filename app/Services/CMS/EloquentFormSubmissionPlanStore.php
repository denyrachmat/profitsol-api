<?php

namespace App\Services\CMS;

use App\Models\CMS\FormSubmission;
use App\Models\CMS\FormSubmissionItem;
use App\Services\CMS\Contracts\FormSubmissionPlanStore;

/**
 * Thin Eloquent adapter for the dormant form-submission plan contract.
 *
 * Unique database indexes are the source of truth for duplicate prevention
 * (cms_form_submissions.submission_identity_key and
 * cms_form_submission_items.idempotency_key). This adapter intentionally does
 * not swallow duplicate-key QueryExceptions: the caller must catch them,
 * re-read with findParentByIdentityKey()/findItemByIdempotencyKey(), and
 * continue. Transactions are owned by the caller; this adapter performs no
 * transaction control, key generation, or queue/network work.
 */
final class EloquentFormSubmissionPlanStore implements FormSubmissionPlanStore
{
    private $parentQueryFactory;

    private $itemQueryFactory;

    public function __construct(?callable $parentQueryFactory = null, ?callable $itemQueryFactory = null)
    {
        $this->parentQueryFactory = $parentQueryFactory ?? function () {
            return FormSubmission::query();
        };
        $this->itemQueryFactory = $itemQueryFactory ?? function () {
            return FormSubmissionItem::query();
        };
    }

    public function findParentByIdentityKey(string $identityKey): ?array
    {
        $row = $this->parentQuery()->where('submission_identity_key', $identityKey)->first();

        return $row === null ? null : $this->toArray($row);
    }

    public function createParent(array $attributes): array
    {
        return $this->toArray($this->parentQuery()->create($attributes));
    }

    public function updateParent(int $parentId, array $attributes): void
    {
        if (isset($attributes['status']) && $attributes['status'] !== 'failed') {
            $current = $this->parentQuery()->where('id', $parentId)->first();

            if ($current !== null && ($this->toArray($current)['status'] ?? null) === 'failed') {
                unset($attributes['status']);
            }
        }

        $this->parentQuery()->where('id', $parentId)->update($attributes);
    }

    public function findItemByIdempotencyKey(string $idempotencyKey): ?array
    {
        $row = $this->itemQuery()->where('idempotency_key', $idempotencyKey)->first();

        return $row === null ? null : $this->toArray($row);
    }

    public function listItemsBySubmissionId(int $parentId): array
    {
        $rows = $this->itemQuery()->where('submission_id', $parentId)->get();
        $result = [];

        foreach ($rows as $row) {
            $result[] = $this->toArray($row);
        }

        return $result;
    }

    public function createItem(array $attributes): void
    {
        $this->itemQuery()->create($attributes);
    }

    private function parentQuery()
    {
        return call_user_func($this->parentQueryFactory);
    }

    private function itemQuery()
    {
        return call_user_func($this->itemQueryFactory);
    }

    private function toArray(mixed $row): array
    {
        if (is_array($row)) {
            return $row;
        }

        if (is_object($row) && method_exists($row, 'toArray')) {
            return $row->toArray();
        }

        return [];
    }
}
