<?php

namespace Tests\Unit\CMS;

use App\Services\CMS\Contracts\FormSubmissionPlanStore;
use App\Services\CMS\FormSubmissionDispatcher;
use App\Services\CMS\FormSubmissionPlanPersister;
use PHPUnit\Framework\TestCase;

class InMemoryFormSubmissionPlanStore implements FormSubmissionPlanStore
{
    public array $parents = [];
    public array $items = [];

    private int $nextParentId = 1;
    private int $nextItemId = 1;

    public function findParentByIdentityKey(string $identityKey): ?array
    {
        foreach ($this->parents as $parent) {
            if (($parent['submission_identity_key'] ?? null) === $identityKey) {
                return $parent;
            }
        }

        return null;
    }

    public function createParent(array $attributes): array
    {
        $parent = $attributes + ['id' => $this->nextParentId++];
        $this->parents[] = $parent;

        return $parent;
    }

    public function updateParent(int $parentId, array $attributes): void
    {
        foreach ($this->parents as $index => $parent) {
            if ((int) $parent['id'] === $parentId) {
                $this->parents[$index] = array_merge($parent, $attributes);

                return;
            }
        }
    }

    public function findItemByIdempotencyKey(string $idempotencyKey): ?array
    {
        foreach ($this->items as $item) {
            if (($item['idempotency_key'] ?? null) === $idempotencyKey) {
                return $item;
            }
        }

        return null;
    }

    public function listItemsBySubmissionId(int $parentId): array
    {
        return array_values(array_filter($this->items, function ($item) use ($parentId) {
            return (int) ($item['submission_id'] ?? 0) === $parentId;
        }));
    }

    public function createItem(array $attributes): void
    {
        $this->items[] = $attributes + ['id' => $this->nextItemId++];
    }
}

class FormSubmissionPlanPersisterTest extends TestCase
{
    private FormSubmissionDispatcher $dispatcher;
    private InMemoryFormSubmissionPlanStore $store;
    private FormSubmissionPlanPersister $persister;
    private int $keyCalls = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dispatcher = new FormSubmissionDispatcher();
        $this->store = new InMemoryFormSubmissionPlanStore();
        $this->keyCalls = 0;
        $this->persister = new FormSubmissionPlanPersister($this->store, function () {
            $this->keyCalls++;

            return '01J' . str_pad((string) $this->keyCalls, 23, '0', STR_PAD_LEFT);
        });
    }

    private function action(): array
    {
        return [
            'action_key' => 'api:test',
            'type' => 'api',
            'enabled' => true,
            'source_field' => '911001',
            'execution' => 'queue',
            'iteration' => 'each',
            'config' => [
                'apiUrl' => 'http://127.0.0.1:8099/ok',
                'method' => 'POST',
                'params' => [
                    ['param_name' => 'file_id', 'param_type' => 'text', 'form_id' => '911001'],
                ],
            ],
        ];
    }

    private function plan(array $answers, array $contextOverrides = []): array
    {
        return $this->dispatcher->plan(
            ['submitMode' => 'queue', 'submitActions' => [$this->action()]],
            array_merge([
                'cfm_id' => 900001,
                'cfaud_batch' => 1,
                'username' => 'queue_test_user',
                'user_id' => 'queue_test_user',
                'answers' => $answers,
            ], $contextOverrides)
        );
    }

    public function test_creates_one_parent_and_three_children(): void
    {
        $result = $this->persister->persist($this->plan(['911001' => ['FILE-A', 'FILE-B', 'FILE-C']]));

        $this->assertTrue($result['persisted']);
        $this->assertTrue($result['created_parent']);
        $this->assertSame(3, $result['created_items']);
        $this->assertSame(0, $result['reused_items']);
        $this->assertCount(1, $this->store->parents);
        $this->assertCount(3, $this->store->items);
        $this->assertSame('01J' . str_pad('1', 23, '0', STR_PAD_LEFT), $this->store->parents[0]['submission_key']);
        $this->assertSame(1, $this->store->parents[0]['id']);
        $this->assertSame(1, $this->store->items[0]['submission_id']);
        $this->assertSame(900001, $this->store->parents[0]['cfm_id']);
        $this->assertSame(1, $this->store->parents[0]['cfaud_batch']);
        $this->assertSame('queue_test_user', $this->store->parents[0]['username']);
        $this->assertSame(3, $this->store->parents[0]['total_items']);
        $this->assertSame(1, $this->keyCalls);
    }

    public function test_repeated_persist_reuses_parent_and_children(): void
    {
        $plan = $this->plan(['911001' => ['FILE-A', 'FILE-B', 'FILE-C']]);

        $first = $this->persister->persist($plan);
        $second = $this->persister->persist($plan);

        $this->assertTrue($first['created_parent']);
        $this->assertFalse($second['created_parent']);
        $this->assertSame(0, $second['created_items']);
        $this->assertSame(3, $second['reused_items']);
        $this->assertCount(1, $this->store->parents);
        $this->assertCount(3, $this->store->items);
        $this->assertSame($first['parent']['submission_key'], $second['parent']['submission_key']);
        $this->assertSame(1, $this->keyCalls);
    }

    public function test_new_item_adds_only_the_new_idempotency_key(): void
    {
        $this->persister->persist($this->plan(['911001' => ['FILE-A', 'FILE-B']]));
        $result = $this->persister->persist($this->plan(['911001' => ['FILE-A', 'FILE-B', 'FILE-C']]));

        $this->assertFalse($result['created_parent']);
        $this->assertSame(1, $result['created_items']);
        $this->assertSame(2, $result['reused_items']);
        $this->assertCount(1, $this->store->parents);
        $this->assertCount(3, $this->store->items);
        $this->assertSame(3, $this->store->parents[0]['total_items']);
        $this->assertSame(3, $result['parent']['total_items']);
        $this->assertSame(1, $this->keyCalls);
    }

    public function test_zero_items_creates_success_parent(): void
    {
        $result = $this->persister->persist($this->plan(['911001' => []]));

        $this->assertTrue($result['created_parent']);
        $this->assertSame(0, $result['created_items']);
        $this->assertCount(1, $this->store->parents);
        $this->assertCount(0, $this->store->items);
        $this->assertSame('success', $this->store->parents[0]['status']);
        $this->assertSame(0, $this->store->parents[0]['total_items']);
        $this->assertSame(0, $this->store->parents[0]['completed_items']);
        $this->assertSame(0, $this->store->parents[0]['failed_items']);
    }

    public function test_parent_counters_match_item_plan_statuses(): void
    {
        $plan = [
            'engine' => 'cms',
            'parent' => [
                'submission_identity_key' => hash('sha256', '900001|queue_test_user|1'),
                'cfm_id' => 900001,
                'cfaud_batch' => 1,
                'username' => 'queue_test_user',
                'user_id' => 'queue_test_user',
                'status' => 'pending',
                'submit_mode' => 'queue',
            ],
            'items' => [
                ['idempotency_key' => 'k1', 'action_key' => 'a', 'action_type' => 'api', 'status' => 'success'],
                ['idempotency_key' => 'k2', 'action_key' => 'a', 'action_type' => 'api', 'status' => 'success'],
                ['idempotency_key' => 'k3', 'action_key' => 'a', 'action_type' => 'api', 'status' => 'failed'],
            ],
        ];

        $this->persister->persist($plan);

        $parent = $this->store->parents[0];

        $this->assertSame(3, $parent['total_items']);
        $this->assertSame(2, $parent['completed_items']);
        $this->assertSame(1, $parent['failed_items']);
        $this->assertSame('partial', $parent['status']);
        $this->assertCount(3, $this->store->items);
    }

    public function test_unsafe_snapshot_stays_null(): void
    {
        $this->persister->persist($this->plan(['911001' => str_repeat('QUJDREVGRw==', 40)]));

        $this->assertCount(1, $this->store->items);
        $this->assertNull($this->store->items[0]['value_snapshot']);
    }

    public function test_failed_parent_and_child_statuses_remain_terminal(): void
    {
        $this->persister->persist($this->plan(['911001' => ['FILE-A']]));

        $parentId = (int) $this->store->parents[0]['id'];
        $this->store->updateParent($parentId, ['status' => 'failed']);
        $this->store->items[0]['status'] = 'failed';

        $this->persister->persist($this->plan(['911001' => ['FILE-A', 'FILE-B']]));

        $this->assertSame('failed', $this->store->parents[0]['status']);
        $this->assertSame('failed', $this->store->items[0]['status']);
        $this->assertCount(2, $this->store->items);
        $this->assertSame(2, $this->store->parents[0]['total_items']);
        $this->assertSame(0, $this->store->parents[0]['completed_items']);
        $this->assertSame(1, $this->store->parents[0]['failed_items']);
    }

    public function test_non_cms_plan_is_ignored(): void
    {
        $result = $this->persister->persist(['engine' => 'legacy']);

        $this->assertFalse($result['persisted']);
        $this->assertSame('not_cms_plan', $result['reason']);
        $this->assertCount(0, $this->store->parents);
        $this->assertCount(0, $this->store->items);
    }

    public function test_store_contract_has_no_answer_or_data_list_mutation_path(): void
    {
        $methods = get_class_methods(FormSubmissionPlanStore::class);
        sort($methods);

        $this->assertSame([
            'createItem',
            'createParent',
            'findItemByIdempotencyKey',
            'findParentByIdentityKey',
            'listItemsBySubmissionId',
            'updateParent',
        ], $methods);
    }

    public function test_later_plan_adds_new_child_and_total_becomes_four(): void
    {
        $this->persister->persist($this->plan(['911001' => ['A', 'B', 'C']]));
        $result = $this->persister->persist($this->plan(['911001' => ['A', 'B', 'C', 'D']]));

        $this->assertSame(1, $result['created_items']);
        $this->assertSame(3, $result['reused_items']);
        $this->assertSame(4, $result['parent']['total_items']);
        $this->assertCount(4, $this->store->items);
        $this->assertCount(1, $this->store->parents);
    }

    public function test_subset_later_plan_does_not_delete_children_and_total_stays_four(): void
    {
        $this->persister->persist($this->plan(['911001' => ['A', 'B', 'C']]));
        $this->persister->persist($this->plan(['911001' => ['A', 'B', 'C', 'D']]));
        $result = $this->persister->persist($this->plan(['911001' => ['A', 'B']]));

        $this->assertSame(0, $result['created_items']);
        $this->assertSame(2, $result['reused_items']);
        $this->assertSame(4, $result['parent']['total_items']);
        $this->assertCount(4, $this->store->items);
    }

    public function test_successes_aggregate_correctly(): void
    {
        $this->persister->persist($this->manualPlan([
            $this->manualItem('k1', 'success'),
            $this->manualItem('k2', 'success'),
            $this->manualItem('k3', 'success'),
        ]));

        $parent = $this->store->parents[0];

        $this->assertSame(3, $parent['total_items']);
        $this->assertSame(3, $parent['completed_items']);
        $this->assertSame(0, $parent['failed_items']);
        $this->assertSame('success', $parent['status']);
    }

    public function test_success_plus_failed_is_partial(): void
    {
        $this->persister->persist($this->manualPlan([
            $this->manualItem('k1', 'success'),
            $this->manualItem('k2', 'success'),
            $this->manualItem('k3', 'failed'),
        ]));

        $parent = $this->store->parents[0];

        $this->assertSame(3, $parent['total_items']);
        $this->assertSame(2, $parent['completed_items']);
        $this->assertSame(1, $parent['failed_items']);
        $this->assertSame('partial', $parent['status']);
    }

    public function test_all_failed_is_failed(): void
    {
        $this->persister->persist($this->manualPlan([
            $this->manualItem('k1', 'failed'),
            $this->manualItem('k2', 'failed'),
        ]));

        $parent = $this->store->parents[0];

        $this->assertSame('failed', $parent['status']);
        $this->assertSame(2, $parent['failed_items']);
    }

    public function test_new_child_after_success_reopens_parent(): void
    {
        $this->persister->persist($this->manualPlan([
            $this->manualItem('k1', 'success'),
            $this->manualItem('k2', 'success'),
        ]));

        $this->assertSame('success', $this->store->parents[0]['status']);

        $this->persister->persist($this->manualPlan([
            $this->manualItem('k1', 'success'),
            $this->manualItem('k2', 'success'),
            $this->manualItem('k3', 'pending'),
        ]));

        $this->assertSame('processing', $this->store->parents[0]['status']);
        $this->assertSame(3, $this->store->parents[0]['total_items']);
    }

    public function test_repeated_identical_plan_does_not_change_counters(): void
    {
        $plan = $this->plan(['911001' => ['A', 'B', 'C']]);

        $this->persister->persist($plan);
        $before = $this->store->parents[0];

        $this->persister->persist($plan);
        $after = $this->store->parents[0];

        $this->assertSame($before['total_items'], $after['total_items']);
        $this->assertSame($before['completed_items'], $after['completed_items']);
        $this->assertSame($before['failed_items'], $after['failed_items']);
        $this->assertSame($before['status'], $after['status']);
    }

    public function test_failed_parent_does_not_reopen_automatically(): void
    {
        $this->persister->persist($this->plan(['911001' => ['A']]));
        $this->store->updateParent((int) $this->store->parents[0]['id'], ['status' => 'failed']);

        $this->persister->persist($this->plan(['911001' => ['A', 'B']]));

        $this->assertSame('failed', $this->store->parents[0]['status']);
        $this->assertSame(2, $this->store->parents[0]['total_items']);
    }

    private function manualPlan(array $items): array
    {
        return [
            'engine' => 'cms',
            'parent' => [
                'submission_identity_key' => hash('sha256', '900001|queue_test_user|1'),
                'cfm_id' => 900001,
                'cfaud_batch' => 1,
                'username' => 'queue_test_user',
                'user_id' => 'queue_test_user',
                'status' => 'pending',
                'submit_mode' => 'queue',
            ],
            'items' => $items,
        ];
    }

    private function manualItem(string $key, string $status): array
    {
        return [
            'idempotency_key' => $key,
            'action_key' => 'a',
            'action_type' => 'api',
            'source_field' => 'f',
            'iteration_mode' => 'whole',
            'item_index' => 0,
            'item_count' => 1,
            'value_hash' => hash('sha256', $key),
            'value_snapshot' => null,
            'status' => $status,
        ];
    }
}
