<?php

namespace Tests\Unit\CMS;

use App\Services\CMS\FormSubmissionDispatcher;
use PHPUnit\Framework\TestCase;

class FormSubmissionDispatcherTest extends TestCase
{
    private FormSubmissionDispatcher $dispatcher;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dispatcher = new FormSubmissionDispatcher();
    }

    private function action(array $overrides = []): array
    {
        return array_replace_recursive([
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
        ], $overrides);
    }

    private function context(array $answers, array $overrides = []): array
    {
        return array_replace([
            'cfm_id' => 900001,
            'cfaud_batch' => 1,
            'username' => 'queue_test_user',
            'user_id' => 'queue_test_user',
            'answers' => $answers,
        ], $overrides);
    }

    public function test_empty_actions_fall_back_to_legacy(): void
    {
        $context = $this->context(['911001' => ['A']]);

        $this->assertSame('legacy', $this->dispatcher->plan([], $context)['engine']);
        $this->assertSame('legacy', $this->dispatcher->plan(['submitMode' => 'queue'], $context)['engine']);

        $malformed = $this->dispatcher->plan([
            'submitMode' => 'queue',
            'submitActions' => '{not valid json',
        ], $context);

        $this->assertSame('legacy', $malformed['engine']);
        $this->assertNull($malformed['parent']);
        $this->assertSame([], $malformed['items']);
        $this->assertSame([], $malformed['actions']);
    }

    public function test_rpa_is_not_converted_into_a_cms_action(): void
    {
        $context = $this->context(['911001' => ['A']]);

        $rpaOnly = $this->dispatcher->plan(['isRPA' => true], $context);
        $this->assertSame('legacy', $rpaOnly['engine']);
        $this->assertSame([], $rpaOnly['actions']);

        $both = $this->dispatcher->plan([
            'isRPA' => true,
            'submitMode' => 'queue',
            'submitActions' => [$this->action()],
        ], $context);

        $this->assertSame('cms', $both['engine']);
        $this->assertCount(1, $both['actions']);
        $this->assertSame('api:test', $both['actions'][0]['action_key']);
        $this->assertSame('api', $both['actions'][0]['type']);
    }

    public function test_iteration_each_produces_one_item_per_element(): void
    {
        $plan = $this->dispatcher->plan([
            'submitMode' => 'queue',
            'submitActions' => [$this->action(['iteration' => 'each'])],
        ], $this->context(['911001' => ['FILE-A', 'FILE-B', 'FILE-C']]));

        $this->assertSame('cms', $plan['engine']);
        $this->assertCount(3, $plan['items']);
        $this->assertSame(3, $plan['parent']['total_items']);
        $this->assertSame('pending', $plan['parent']['status']);
        $this->assertSame([0, 1, 2], array_column($plan['items'], 'item_index'));
        $this->assertSame([3, 3, 3], array_column($plan['items'], 'item_count'));
        $this->assertSame(['FILE-A', 'FILE-B', 'FILE-C'], array_column($plan['items'], 'value_snapshot'));
    }

    public function test_iteration_whole_produces_one_item(): void
    {
        $plan = $this->dispatcher->plan([
            'submitMode' => 'queue',
            'submitActions' => [$this->action(['iteration' => 'whole'])],
        ], $this->context(['911001' => ['FILE-A', 'FILE-B', 'FILE-C']]));

        $this->assertCount(1, $plan['items']);
        $this->assertSame(1, $plan['parent']['total_items']);
        $this->assertSame(0, $plan['items'][0]['item_index']);
        $this->assertSame(1, $plan['items'][0]['item_count']);
        $this->assertSame('["FILE-A","FILE-B","FILE-C"]', $plan['items'][0]['value_snapshot']);
    }

    public function test_value_hashes_and_idempotency_are_deterministic(): void
    {
        $setup = [
            'submitMode' => 'queue',
            'submitActions' => [$this->action()],
        ];
        $context = $this->context(['911001' => ['FILE-A', 'FILE-B', 'FILE-C']]);

        $first = $this->dispatcher->plan($setup, $context);
        $second = $this->dispatcher->plan($setup, $context);

        $this->assertSame($first['parent']['submission_identity_key'], $second['parent']['submission_identity_key']);

        foreach ([0, 1, 2] as $index) {
            $this->assertSame($first['items'][$index]['value_hash'], $second['items'][$index]['value_hash']);
            $this->assertSame($first['items'][$index]['idempotency_input'], $second['items'][$index]['idempotency_input']);
            $this->assertSame($first['items'][$index]['idempotency_key'], $second['items'][$index]['idempotency_key']);
            $this->assertSame(64, strlen($first['items'][$index]['value_hash']));
            $this->assertSame(64, strlen($first['items'][$index]['idempotency_key']));
        }

        $this->assertNotSame($first['items'][0]['idempotency_key'], $first['items'][1]['idempotency_key']);
    }

    public function test_unsafe_snapshot_is_null_but_hash_remains(): void
    {
        $unsafe = str_repeat('QUJDREVGRw==', 40);

        $plan = $this->dispatcher->plan([
            'submitMode' => 'queue',
            'submitActions' => [$this->action()],
        ], $this->context(['911001' => $unsafe]));

        $this->assertCount(1, $plan['items']);
        $this->assertNull($plan['items'][0]['value_snapshot']);
        $this->assertSame(64, strlen($plan['items'][0]['value_hash']));
    }

    public function test_data_uri_snapshot_is_null(): void
    {
        $plan = $this->dispatcher->plan([
            'submitMode' => 'queue',
            'submitActions' => [$this->action()],
        ], $this->context(['911001' => 'data:application/pdf;base64,JVBERi0xLjQK']));

        $this->assertNull($plan['items'][0]['value_snapshot']);
    }

    public function test_empty_source_for_each_produces_no_items(): void
    {
        $plan = $this->dispatcher->plan([
            'submitMode' => 'queue',
            'submitActions' => [$this->action()],
        ], $this->context(['911001' => []]));

        $this->assertSame('cms', $plan['engine']);
        $this->assertSame([], $plan['items']);
        $this->assertSame(0, $plan['parent']['total_items']);
        $this->assertSame('success', $plan['parent']['status']);
    }

    public function test_multiple_actions_produce_items_per_action(): void
    {
        $plan = $this->dispatcher->plan([
            'submitMode' => 'queue',
            'submitActions' => [
                $this->action(['action_key' => 'api:files', 'source_field' => '911001', 'iteration' => 'each']),
                $this->action(['action_key' => 'api:user', 'source_field' => '911002', 'iteration' => 'whole']),
            ],
        ], $this->context([
            '911001' => ['FILE-A', 'FILE-B'],
            '911002' => 'EMP-001',
        ]));

        $this->assertCount(3, $plan['items']);
        $this->assertSame(['api:files', 'api:files', 'api:user'], array_column($plan['items'], 'action_key'));
    }

    public function test_parent_identity_uses_form_user_and_batch(): void
    {
        $setup = [
            'submitMode' => 'queue',
            'submitActions' => [$this->action()],
        ];

        $first = $this->dispatcher->plan($setup, $this->context(['911001' => ['A']], ['cfaud_batch' => 1]));
        $second = $this->dispatcher->plan($setup, $this->context(['911001' => ['A']], ['cfaud_batch' => 2]));

        $this->assertNotSame(
            $first['parent']['submission_identity_key'],
            $second['parent']['submission_identity_key']
        );
    }

    public function test_whole_null_source_produces_zero_items(): void
    {
        $plan = $this->dispatcher->plan([
            'submitMode' => 'queue',
            'submitActions' => [$this->action(['iteration' => 'whole'])],
        ], $this->context(['911001' => null]));

        $this->assertSame([], $plan['items']);
        $this->assertSame(0, $plan['parent']['total_items']);
        $this->assertSame('success', $plan['parent']['status']);
    }

    public function test_whole_empty_string_source_produces_zero_items(): void
    {
        $plan = $this->dispatcher->plan([
            'submitMode' => 'queue',
            'submitActions' => [$this->action(['iteration' => 'whole'])],
        ], $this->context(['911001' => '']));

        $this->assertSame([], $plan['items']);
        $this->assertSame(0, $plan['parent']['total_items']);
        $this->assertSame('success', $plan['parent']['status']);
    }

    public function test_whole_empty_array_source_produces_zero_items(): void
    {
        $plan = $this->dispatcher->plan([
            'submitMode' => 'queue',
            'submitActions' => [$this->action(['iteration' => 'whole'])],
        ], $this->context(['911001' => []]));

        $this->assertSame([], $plan['items']);
        $this->assertSame(0, $plan['parent']['total_items']);
        $this->assertSame('success', $plan['parent']['status']);
    }

    public function test_idempotency_formula_is_stable_and_uses_submission_identity(): void
    {
        $setup = [
            'submitMode' => 'queue',
            'submitActions' => [$this->action()],
        ];
        $answers = ['911001' => ['FILE-A', 'FILE-B', 'FILE-C']];

        $plan = $this->dispatcher->plan($setup, $this->context($answers));
        $item = $plan['items'][1];

        $expectedInput = implode(':', [
            FormSubmissionDispatcher::IDEMPOTENCY_PREFIX,
            $plan['parent']['submission_identity_key'],
            $item['action_key'],
            $item['source_field'],
            (string) $item['item_index'],
            $item['value_hash'],
        ]);

        $this->assertSame($expectedInput, $item['idempotency_input']);
        $this->assertSame(hash('sha256', $expectedInput), $item['idempotency_key']);

        $again = $this->dispatcher->plan($setup, $this->context($answers));

        $this->assertSame($item['idempotency_input'], $again['items'][1]['idempotency_input']);
        $this->assertSame($item['idempotency_key'], $again['items'][1]['idempotency_key']);
    }

    public function test_idempotency_key_does_not_depend_on_public_submission_key(): void
    {
        $setup = [
            'submitMode' => 'queue',
            'submitActions' => [$this->action()],
        ];
        $answers = ['911001' => ['FILE-A']];

        $first = $this->dispatcher->plan($setup, $this->context($answers, ['submission_key' => '01JAAA']));
        $second = $this->dispatcher->plan($setup, $this->context($answers, ['submission_key' => '01JBBB']));

        $this->assertSame($first['items'][0]['idempotency_input'], $second['items'][0]['idempotency_input']);
        $this->assertSame($first['items'][0]['idempotency_key'], $second['items'][0]['idempotency_key']);
        $this->assertSame($first['parent']['submission_identity_key'], $second['parent']['submission_identity_key']);
    }
}
