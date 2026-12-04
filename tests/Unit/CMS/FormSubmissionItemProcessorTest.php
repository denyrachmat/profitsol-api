<?php

namespace Tests\Unit\CMS;

use App\Services\CMS\FormSubmissionDispatcher;
use App\Services\CMS\FormSubmissionItemProcessor;
use PHPUnit\Framework\TestCase;

class FormSubmissionItemProcessorTest extends TestCase
{
    private FormSubmissionDispatcher $dispatcher;
    private FormSubmissionItemProcessor $processor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dispatcher = new FormSubmissionDispatcher();
        $this->processor = new FormSubmissionItemProcessor();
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
                'headers' => '{"Content-Type":"application/json"}',
                'isDownload' => false,
                'supports_idempotency' => true,
                'params' => [
                    ['param_name' => 'file_id', 'param_type' => 'text', 'form_id' => '911001'],
                    ['param_name' => 'employee', 'param_type' => 'text', 'form_id' => '911002'],
                    ['param_name' => 'plant', 'param_type' => 'text', 'form_id' => null, 'default_value' => 'SME'],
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

    public function test_each_item_resolves_source_field_to_current_item_only(): void
    {
        $answers = ['911001' => ['FILE-A', 'FILE-B', 'FILE-C'], '911002' => 'EMP-001'];

        $plan = $this->dispatcher->plan([
            'submitMode' => 'queue',
            'submitActions' => [$this->action()],
        ], $this->context($answers));

        $item = $plan['items'][1];
        $result = $this->processor->process($plan['actions'][0], $item, ['answers' => $answers]);

        $this->assertSame('planned', $result['status']);
        $this->assertSame('FILE-B', $result['request']['params']['file_id']);
        $this->assertSame('EMP-001', $result['request']['params']['employee']);
        $this->assertSame('SME', $result['request']['params']['plant']);
        $this->assertSame('http://127.0.0.1:8099/ok', $result['request']['apiUrl']);
        $this->assertSame('POST', $result['request']['method']);
        $this->assertSame(['Content-Type' => 'application/json'], $result['request']['headers']);
        $this->assertTrue($result['request']['isDownload'] === false);
        $this->assertTrue($result['request']['supports_idempotency']);
        $this->assertSame($item['idempotency_key'], $result['request']['idempotency_key']);
    }

    public function test_ticketing_action_builds_ticket_payload(): void
    {
        $answers = [
            '911001' => 'Laptop cannot connect to VPN',
            '911002' => 'high',
        ];

        $plan = $this->dispatcher->plan([
            'submitMode' => 'queue',
            'submitActions' => [[
                'action_key' => 'ticketing:create',
                'type' => 'ticketing',
                'enabled' => true,
                'source_field' => '911001',
                'execution' => 'queue',
                'iteration' => 'whole',
                'config' => [
                    'params' => [
                        ['param_name' => 'tktt_subject', 'param_type' => 'text', 'form_id' => '911001'],
                        ['param_name' => 'tktt_description', 'param_type' => 'text', 'form_id' => null, 'default_value' => 'Please help'],
                        ['param_name' => 'tktt_priority', 'param_type' => 'text', 'form_id' => '911002'],
                        ['param_name' => 'tktt_category', 'param_type' => 'text', 'form_id' => null, 'default_value' => 'access'],
                    ],
                ],
            ]],
        ], $this->context($answers));

        $item = $plan['items'][0];
        $result = $this->processor->process($plan['actions'][0], $item, ['answers' => $answers]);

        $this->assertSame('planned', $result['status']);
        $this->assertSame('ticketing', $result['request']['type']);
        $this->assertSame('Laptop cannot connect to VPN', $result['request']['payload']['tktt_subject']);
        $this->assertSame('Please help', $result['request']['payload']['tktt_description']);
        $this->assertSame('high', $result['request']['payload']['tktt_priority']);
        $this->assertSame('access', $result['request']['payload']['tktt_category']);
        $this->assertSame('cms', $result['request']['payload']['tktt_channel']);
        $this->assertSame($item['idempotency_key'], $result['request']['payload']['tktt_source_ref']);
    }

    public function test_ticketing_action_maps_category_and_priority_values(): void
    {
        $answers = [
            '911001' => 'VPN issue',
            '911002' => 'Hardware',
            '911003' => 'Urgent',
        ];

        $plan = $this->dispatcher->plan([
            'submitMode' => 'queue',
            'submitActions' => [[
                'action_key' => 'ticketing:create',
                'type' => 'ticketing',
                'enabled' => true,
                'source_field' => '911001',
                'execution' => 'queue',
                'iteration' => 'whole',
                'config' => [
                    'params' => [
                        ['param_name' => 'tktt_subject', 'param_type' => 'text', 'form_id' => '911001'],
                        ['param_name' => 'tktt_category', 'param_type' => 'text', 'form_id' => '911002'],
                        ['param_name' => 'tktt_priority', 'param_type' => 'text', 'form_id' => '911003'],
                    ],
                    'value_maps' => [
                        'tktt_category' => ['Hardware' => 'hardware'],
                        'tktt_priority' => ['urgent' => 'critical'],
                    ],
                ],
            ]],
        ], $this->context($answers));

        $item = $plan['items'][0];
        $result = $this->processor->process($plan['actions'][0], $item, ['answers' => $answers]);

        $this->assertSame('planned', $result['status']);
        $this->assertSame('hardware', $result['request']['payload']['tktt_category']);
        $this->assertSame('critical', $result['request']['payload']['tktt_priority']);
    }

    public function test_download_flag_is_propagated_to_request(): void
    {
        $answers = ['911001' => ['FILE-A'], '911002' => 'EMP-001'];
        $action = $this->action([
            'config' => [
                'isDownload' => true,
            ],
        ]);

        $plan = $this->dispatcher->plan([
            'submitMode' => 'queue',
            'submitActions' => [$action],
        ], $this->context($answers));

        $result = $this->processor->process($plan['actions'][0], $plan['items'][0], ['answers' => $answers]);

        $this->assertSame('planned', $result['status']);
        $this->assertTrue($result['request']['isDownload']);
    }

    public function test_whole_item_resolves_whole_value(): void
    {
        $answers = ['911001' => ['FILE-A', 'FILE-B', 'FILE-C'], '911002' => 'EMP-001'];

        $action = $this->action([
            'iteration' => 'whole',
            'config' => [
                'params' => [
                    ['param_name' => 'file_ids', 'param_type' => 'json', 'form_id' => '911001'],
                ],
            ],
        ]);

        $plan = $this->dispatcher->plan([
            'submitMode' => 'queue',
            'submitActions' => [$action],
        ], $this->context($answers));

        $this->assertCount(1, $plan['items']);

        $result = $this->processor->process($plan['actions'][0], $plan['items'][0], ['answers' => $answers]);

        $this->assertSame('planned', $result['status']);
        $this->assertSame(['FILE-A', 'FILE-B', 'FILE-C'], $result['request']['params']['file_ids']);
    }

    public function test_hash_mismatch_returns_conflict_without_request(): void
    {
        $plan = $this->dispatcher->plan([
            'submitMode' => 'queue',
            'submitActions' => [$this->action()],
        ], $this->context(['911001' => ['FILE-A', 'FILE-B'], '911002' => 'EMP-001']));

        $item = $plan['items'][0];

        $result = $this->processor->process($plan['actions'][0], $item, [
            'answers' => ['911001' => ['FILE-X', 'FILE-Y'], '911002' => 'EMP-001'],
        ]);

        $this->assertSame('conflict', $result['status']);
        $this->assertSame('value_hash_mismatch', $result['error']);
        $this->assertArrayNotHasKey('request', $result);
    }

    public function test_unsupported_action_type_is_skipped(): void
    {
        $result = $this->processor->process(
            ['type' => 'rpa', 'config' => []],
            [
                'action_key' => 'rpa:test',
                'action_type' => 'rpa',
                'source_field' => null,
                'iteration_mode' => 'whole',
                'item_index' => 0,
                'value_hash' => hash('sha256', 'null'),
            ],
            ['answers' => []]
        );

        $this->assertSame('skipped', $result['status']);
        $this->assertSame('unsupported_action_type', $result['error']);
        $this->assertArrayNotHasKey('request', $result);
    }

    public function test_request_plan_contains_no_network_client(): void
    {
        $answers = ['911001' => ['FILE-A'], '911002' => 'EMP-001'];

        $plan = $this->dispatcher->plan([
            'submitMode' => 'queue',
            'submitActions' => [$this->action()],
        ], $this->context($answers));

        $result = $this->processor->process($plan['actions'][0], $plan['items'][0], ['answers' => $answers]);

        $this->assertIsArray($result['request']);
        $this->assertSame('planned', $result['status']);
    }
}
