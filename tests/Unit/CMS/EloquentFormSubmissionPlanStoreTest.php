<?php

namespace Tests\Unit\CMS;

use App\Services\CMS\Contracts\FormSubmissionPlanStore;
use App\Services\CMS\EloquentFormSubmissionPlanStore;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class FakeEloquentQuery
{
    public array $wheres = [];
    public array $created = [];
    public array $updated = [];
    public mixed $firstResult = null;
    public array $getResult = [];
    public mixed $createResult = null;
    public ?\Throwable $createException = null;

    public function where(string $column, mixed $value = null): self
    {
        $this->wheres[] = [$column, $value];

        return $this;
    }

    public function first(): mixed
    {
        return $this->firstResult;
    }

    public function get(): array
    {
        return $this->getResult;
    }

    public function create(array $attributes): mixed
    {
        if ($this->createException !== null) {
            throw $this->createException;
        }

        $this->created[] = $attributes;

        return $this->createResult ?? ($attributes + ['id' => 1]);
    }

    public function update(array $attributes): int
    {
        $this->updated[] = $attributes;

        return 1;
    }
}

class EloquentFormSubmissionPlanStoreTest extends TestCase
{
    private FakeEloquentQuery $parentQuery;
    private FakeEloquentQuery $itemQuery;
    private EloquentFormSubmissionPlanStore $store;

    protected function setUp(): void
    {
        parent::setUp();
        $this->parentQuery = new FakeEloquentQuery();
        $this->itemQuery = new FakeEloquentQuery();
        $this->store = new EloquentFormSubmissionPlanStore(
            fn () => $this->parentQuery,
            fn () => $this->itemQuery
        );
    }

    public function test_adapter_implements_contract(): void
    {
        $this->assertInstanceOf(FormSubmissionPlanStore::class, $this->store);

        foreach ([
            'findParentByIdentityKey',
            'createParent',
            'updateParent',
            'findItemByIdempotencyKey',
            'listItemsBySubmissionId',
            'createItem',
        ] as $method) {
            $this->assertTrue(method_exists($this->store, $method));
        }
    }

    public function test_find_parent_by_identity_key_uses_expected_column_and_returns_array(): void
    {
        $this->parentQuery->firstResult = ['id' => 7, 'submission_identity_key' => 'identity-1'];

        $result = $this->store->findParentByIdentityKey('identity-1');

        $this->assertSame(['id' => 7, 'submission_identity_key' => 'identity-1'], $result);
        $this->assertSame([['submission_identity_key', 'identity-1']], $this->parentQuery->wheres);
    }

    public function test_create_parent_creates_and_returns_array(): void
    {
        $this->parentQuery->createResult = ['id' => 9, 'submission_identity_key' => 'identity-1'];

        $result = $this->store->createParent([
            'submission_identity_key' => 'identity-1',
            'status' => 'pending',
        ]);

        $this->assertSame(['id' => 9, 'submission_identity_key' => 'identity-1'], $result);
        $this->assertSame([[
            'submission_identity_key' => 'identity-1',
            'status' => 'pending',
        ]], $this->parentQuery->created);
    }

    public function test_update_parent_updates_by_id(): void
    {
        $this->parentQuery->firstResult = ['id' => 3, 'status' => 'pending'];

        $this->store->updateParent(3, ['status' => 'processing', 'total_items' => 4]);

        $this->assertNotEmpty($this->parentQuery->wheres);
        $this->assertSame(['id', 3], $this->parentQuery->wheres[count($this->parentQuery->wheres) - 1]);
        $this->assertSame([['status' => 'processing', 'total_items' => 4]], $this->parentQuery->updated);
    }

    public function test_update_parent_never_overwrites_failed_status(): void
    {
        $this->parentQuery->firstResult = ['id' => 3, 'status' => 'failed'];

        $this->store->updateParent(3, ['status' => 'processing', 'total_items' => 4]);

        $this->assertSame([['total_items' => 4]], $this->parentQuery->updated);
    }

    public function test_update_parent_allows_non_failed_status(): void
    {
        $this->parentQuery->firstResult = ['id' => 3, 'status' => 'success'];

        $this->store->updateParent(3, ['status' => 'processing', 'total_items' => 4]);

        $this->assertSame([['status' => 'processing', 'total_items' => 4]], $this->parentQuery->updated);
    }

    public function test_find_item_by_idempotency_key_uses_expected_column(): void
    {
        $this->itemQuery->firstResult = ['id' => 11, 'idempotency_key' => 'key-1'];

        $result = $this->store->findItemByIdempotencyKey('key-1');

        $this->assertSame(['id' => 11, 'idempotency_key' => 'key-1'], $result);
        $this->assertSame([['idempotency_key', 'key-1']], $this->itemQuery->wheres);
    }

    public function test_list_items_by_submission_id_returns_plain_arrays(): void
    {
        $this->itemQuery->getResult = [
            ['id' => 1, 'submission_id' => 5],
            ['id' => 2, 'submission_id' => 5],
        ];

        $result = $this->store->listItemsBySubmissionId(5);

        $this->assertSame($this->itemQuery->getResult, $result);
        $this->assertSame([['submission_id', 5]], $this->itemQuery->wheres);
    }

    public function test_create_item_creates_with_attributes(): void
    {
        $this->store->createItem([
            'submission_id' => 5,
            'idempotency_key' => 'key-1',
            'status' => 'pending',
        ]);

        $this->assertSame([[
            'submission_id' => 5,
            'idempotency_key' => 'key-1',
            'status' => 'pending',
        ]], $this->itemQuery->created);
    }

    public function test_duplicate_key_exception_is_not_swallowed(): void
    {
        $this->parentQuery->createException = new RuntimeException('duplicate key');

        $this->expectException(RuntimeException::class);

        $this->store->createParent(['submission_identity_key' => 'identity-1']);
    }

    public function test_adapter_source_has_no_answer_data_list_or_side_effect_paths(): void
    {
        $source = file_get_contents(
            dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'Services' . DIRECTORY_SEPARATOR . 'CMS' . DIRECTORY_SEPARATOR . 'EloquentFormSubmissionPlanStore.php'
        );

        $this->assertIsString($source);

        foreach ([
            'cms_form_ans_user_det',
            'FormAnswerUserDet',
            'Guzzle',
            'Http::',
            'Redis',
            'dispatch(',
            'DB::transaction',
            'beginTransaction',
            'commit(',
            'rollBack',
            'Str::ulid',
            'Ulid',
            'setConnection',
        ] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $source, 'Unexpected reference: ' . $forbidden);
        }
    }
}
