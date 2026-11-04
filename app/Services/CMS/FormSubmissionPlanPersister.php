<?php

namespace App\Services\CMS;

use App\Services\CMS\Contracts\FormSubmissionPlanStore;
use Illuminate\Support\Str;

final class FormSubmissionPlanPersister
{
    private FormSubmissionPlanStore $store;

    private $submissionKeyGenerator;

    public function __construct(FormSubmissionPlanStore $store, ?callable $submissionKeyGenerator = null)
    {
        $this->store = $store;
        $this->submissionKeyGenerator = $submissionKeyGenerator;
    }

    public function persist(array $plan): array
    {
        if (($plan['engine'] ?? null) !== 'cms' || !is_array($plan['parent'] ?? null)) {
            return $this->notPersisted('not_cms_plan');
        }

        $parentPlan = $plan['parent'];
        $items = isset($plan['items']) && is_array($plan['items']) ? $plan['items'] : [];
        $items = array_values(array_filter($items, function ($item) {
            return is_array($item) && (string) ($item['idempotency_key'] ?? '') !== '';
        }));

        $identity = (string) ($parentPlan['submission_identity_key'] ?? '');
        if ($identity === '') {
            return $this->notPersisted('missing_submission_identity_key');
        }

        $existing = $this->store->findParentByIdentityKey($identity);
        $createdParent = false;

        if ($existing === null) {
            $parent = $this->store->createParent([
                'submission_key' => $this->generateSubmissionKey(),
                'submission_identity_key' => $identity,
                'cfm_id' => (int) ($parentPlan['cfm_id'] ?? 0),
                'cfaud_batch' => (int) ($parentPlan['cfaud_batch'] ?? 0),
                'username' => $parentPlan['username'] ?? null,
                'user_id' => $parentPlan['user_id'] ?? null,
                'status' => 'pending',
                'submit_mode' => (string) ($parentPlan['submit_mode'] ?? 'queue'),
                'total_items' => 0,
                'completed_items' => 0,
                'failed_items' => 0,
            ]);
            $createdParent = true;
        } else {
            $parent = $existing;
        }

        $createdItems = 0;
        $reusedItems = 0;

        foreach ($items as $item) {
            $idempotencyKey = (string) $item['idempotency_key'];

            if ($this->store->findItemByIdempotencyKey($idempotencyKey) !== null) {
                $reusedItems++;
                continue;
            }

            $this->store->createItem([
                'submission_id' => (int) $parent['id'],
                'action_key' => (string) ($item['action_key'] ?? ''),
                'action_type' => (string) ($item['action_type'] ?? ''),
                'source_field' => $item['source_field'] ?? null,
                'iteration_mode' => (string) ($item['iteration_mode'] ?? 'whole'),
                'item_index' => (int) ($item['item_index'] ?? 0),
                'item_count' => (int) ($item['item_count'] ?? 1),
                'item_reference' => $item['item_reference'] ?? null,
                'value_snapshot' => $item['value_snapshot'] ?? null,
                'value_hash' => (string) ($item['value_hash'] ?? ''),
                'idempotency_key' => $idempotencyKey,
                'status' => (string) ($item['status'] ?? 'pending'),
                'attempts' => (int) ($item['attempts'] ?? 0),
                'available_at' => $item['available_at'] ?? null,
                'locked_at' => $item['locked_at'] ?? null,
                'locked_by' => $item['locked_by'] ?? null,
                'dispatched_at' => $item['dispatched_at'] ?? null,
                'started_at' => $item['started_at'] ?? null,
                'completed_at' => $item['completed_at'] ?? null,
                'result' => $item['result'] ?? null,
                'last_error' => $item['last_error'] ?? null,
            ]);

            $createdItems++;
        }

        $children = $this->store->listItemsBySubmissionId((int) $parent['id']);
        $counters = $this->aggregateCounters(
            $children,
            $createdParent,
            $createdItems,
            (string) ($parent['status'] ?? '')
        );

        $this->store->updateParent((int) $parent['id'], $counters);
        $parent = array_merge($parent, $counters);

        return [
            'persisted' => true,
            'created_parent' => $createdParent,
            'parent' => $parent,
            'created_items' => $createdItems,
            'reused_items' => $reusedItems,
        ];
    }

    private function aggregateCounters(array $children, bool $createdParent, int $createdItems, string $existingStatus): array
    {
        $total = count($children);
        $pending = $this->countStatus($children, 'pending');
        $processing = $this->countStatus($children, 'processing');
        $retrying = $this->countStatus($children, 'retrying');
        $success = $this->countStatus($children, 'success');
        $failed = $this->countStatus($children, 'failed');
        $active = $pending + $processing + $retrying;

        if ($total === 0) {
            $status = 'success';
        } elseif ($success === $total) {
            $status = 'success';
        } elseif ($failed === $total) {
            $status = 'failed';
        } elseif ($active === 0 && $success > 0 && $failed > 0) {
            $status = 'partial';
        } elseif ($active > 0) {
            $allPending = $pending === $total;

            if ($createdParent && $allPending) {
                $status = 'pending';
            } elseif (!$createdParent && $createdItems === 0 && $existingStatus === 'pending' && $allPending) {
                $status = 'pending';
            } else {
                $status = 'processing';
            }
        } else {
            $status = 'pending';
        }

        if ($existingStatus === 'failed') {
            $status = 'failed';
        }

        return [
            'status' => $status,
            'total_items' => $total,
            'completed_items' => $success,
            'failed_items' => $failed,
        ];
    }

    private function countStatus(array $items, string $status): int
    {
        $count = 0;

        foreach ($items as $item) {
            if (is_array($item) && ($item['status'] ?? null) === $status) {
                $count++;
            }
        }

        return $count;
    }

    private function generateSubmissionKey(): string
    {
        if ($this->submissionKeyGenerator !== null) {
            return (string) call_user_func($this->submissionKeyGenerator);
        }

        return (string) Str::ulid();
    }

    private function notPersisted(string $reason): array
    {
        return [
            'persisted' => false,
            'reason' => $reason,
            'created_parent' => false,
            'parent' => null,
            'created_items' => 0,
            'reused_items' => 0,
        ];
    }
}
