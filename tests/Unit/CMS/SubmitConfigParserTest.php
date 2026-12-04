<?php

namespace Tests\Unit\CMS;

use App\Support\CMS\SubmitConfigParser;
use PHPUnit\Framework\TestCase;

class SubmitConfigParserTest extends TestCase
{
    private SubmitConfigParser $parser;

    protected function setUp(): void
    {
        parent::setUp();
        $this->parser = new SubmitConfigParser();
    }

    private function validAction(array $overrides = []): array
    {
        return array_replace_recursive([
            'action_key' => 'api:test',
            'type' => 'api',
            'enabled' => true,
            'source_field' => '911001',
            'execution' => 'inherit',
            'iteration' => 'whole',
            'config' => [
                'apiUrl' => 'http://127.0.0.1:8099/ok',
                'method' => 'POST',
                'headers' => '{"Content-Type":"application/json"}',
                'isDownload' => false,
                'params' => [
                    ['param_name' => 'file_id', 'param_type' => 'text', 'form_id' => '911001', 'default_value' => null],
                ],
            ],
        ], $overrides);
    }

    public function test_ticketing_action_is_supported_without_api_config(): void
    {
        $result = $this->parser->parse([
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
                    ],
                ],
            ]],
        ]);

        $this->assertCount(1, $result['actions']);
        $this->assertSame('ticketing', $result['actions'][0]['type']);
        $this->assertSame([], $result['issues']);
    }

    public function test_defaults_are_sync_and_legacy(): void
    {
        $result = $this->parser->parse([]);

        $this->assertSame('sync', $result['submit_mode']);
        $this->assertTrue($result['legacy']);
        $this->assertFalse($result['legacy_conflict']);
        $this->assertSame([], $result['actions']);
        $this->assertFalse($result['has_queue_actions']);
        $this->assertSame([], $result['issues']);
    }

    public function test_queue_mode_without_actions_stays_legacy_and_does_not_queue(): void
    {
        $result = $this->parser->parse(['submitMode' => 'queue']);

        $this->assertSame('queue', $result['submit_mode']);
        $this->assertTrue($result['legacy']);
        $this->assertSame([], $result['actions']);
        $this->assertFalse($result['has_queue_actions']);
    }

    public function test_valid_action_inherits_sync_mode(): void
    {
        $result = $this->parser->parse([
            'submitMode' => 'sync',
            'submitActions' => [$this->validAction()],
        ]);

        $this->assertCount(1, $result['actions']);
        $this->assertSame('sync', $result['actions'][0]['effective_execution']);
        $this->assertFalse($result['has_queue_actions']);
    }

    public function test_valid_action_inherits_queue_mode(): void
    {
        $result = $this->parser->parse([
            'submitMode' => 'queue',
            'submitActions' => [$this->validAction()],
        ]);

        $this->assertCount(1, $result['actions']);
        $this->assertSame('queue', $result['actions'][0]['effective_execution']);
        $this->assertTrue($result['has_queue_actions']);
    }

    public function test_explicit_execution_overrides_form_mode(): void
    {
        $result = $this->parser->parse([
            'submitMode' => 'sync',
            'submitActions' => [$this->validAction(['execution' => 'queue'])],
        ]);

        $this->assertSame('queue', $result['actions'][0]['effective_execution']);
        $this->assertTrue($result['has_queue_actions']);
    }

    public function test_malformed_json_fails_closed(): void
    {
        $result = $this->parser->parse([
            'submitMode' => 'queue',
            'submitActions' => '{not valid json',
        ]);

        $this->assertSame([], $result['actions']);
        $this->assertTrue($result['legacy']);
        $this->assertFalse($result['has_queue_actions']);
        $this->assertContains('invalid_actions_json', array_column($result['issues'], 'code'));
    }

    public function test_non_list_actions_shape_fails_closed(): void
    {
        $result = $this->parser->parse([
            'submitMode' => 'queue',
            'submitActions' => ['action_key' => 'api:test'],
        ]);

        $this->assertSame([], $result['actions']);
        $this->assertFalse($result['has_queue_actions']);
        $this->assertContains('invalid_actions_shape', array_column($result['issues'], 'code'));
    }

    public function test_unsupported_action_type_is_skipped(): void
    {
        $result = $this->parser->parse([
            'submitMode' => 'queue',
            'submitActions' => [$this->validAction(['type' => 'rpa'])],
        ]);

        $this->assertSame([], $result['actions']);
        $this->assertContains('unsupported_action_type', array_column($result['issues'], 'code'));
    }

    public function test_invalid_execution_is_skipped(): void
    {
        $result = $this->parser->parse([
            'submitMode' => 'queue',
            'submitActions' => [$this->validAction(['execution' => 'later'])],
        ]);

        $this->assertSame([], $result['actions']);
        $this->assertContains('invalid_execution', array_column($result['issues'], 'code'));
    }

    public function test_invalid_iteration_is_skipped(): void
    {
        $result = $this->parser->parse([
            'submitMode' => 'queue',
            'submitActions' => [$this->validAction(['iteration' => 'many'])],
        ]);

        $this->assertSame([], $result['actions']);
        $this->assertContains('invalid_iteration', array_column($result['issues'], 'code'));
    }

    public function test_missing_action_key_is_skipped(): void
    {
        $action = $this->validAction();
        unset($action['action_key']);

        $result = $this->parser->parse([
            'submitMode' => 'queue',
            'submitActions' => [$action],
        ]);

        $this->assertSame([], $result['actions']);
        $this->assertContains('invalid_action_key', array_column($result['issues'], 'code'));
    }

    public function test_duplicate_action_key_keeps_first_only(): void
    {
        $result = $this->parser->parse([
            'submitMode' => 'queue',
            'submitActions' => [
                $this->validAction(['action_key' => 'api:one']),
                $this->validAction(['action_key' => 'api:one']),
            ],
        ]);

        $this->assertCount(1, $result['actions']);
        $this->assertContains('duplicate_action_key', array_column($result['issues'], 'code'));
    }

    public function test_legacy_conflict_fails_closed(): void
    {
        $result = $this->parser->parse([
            'submitMode' => 'queue',
            'isAPI' => true,
            'submitActions' => [$this->validAction()],
        ]);

        $this->assertTrue($result['legacy_conflict']);
        $this->assertSame([], $result['actions']);
        $this->assertFalse($result['has_queue_actions']);
        $this->assertContains('legacy_conflict', array_column($result['issues'], 'code'));
    }

    public function test_rpa_does_not_conflict_with_new_engine(): void
    {
        $result = $this->parser->parse([
            'submitMode' => 'queue',
            'isRPA' => true,
            'submitActions' => [$this->validAction()],
        ]);

        $this->assertFalse($result['legacy_conflict']);
        $this->assertCount(1, $result['actions']);
        $this->assertTrue($result['has_queue_actions']);
    }

    public function test_invalid_api_config_is_skipped(): void
    {
        $action = $this->validAction();
        $action['config']['apiUrl'] = '';

        $result = $this->parser->parse([
            'submitMode' => 'queue',
            'submitActions' => [$action],
        ]);

        $this->assertSame([], $result['actions']);
        $this->assertContains('invalid_api_url', array_column($result['issues'], 'code'));
    }

    public function test_source_field_array_is_rejected(): void
    {
        $result = $this->parser->parse([
            'submitMode' => 'queue',
            'submitActions' => [$this->validAction(['source_field' => ['a', 'b']])],
        ]);

        $this->assertSame([], $result['actions']);
        $this->assertContains('invalid_source_field', array_column($result['issues'], 'code'));
    }

    public function test_empty_source_field_becomes_null(): void
    {
        $result = $this->parser->parse([
            'submitMode' => 'queue',
            'submitActions' => [$this->validAction(['source_field' => ''])],
        ]);

        $this->assertCount(1, $result['actions']);
        $this->assertNull($result['actions'][0]['source_field']);
    }

    public function test_disabled_action_is_skipped(): void
    {
        $result = $this->parser->parse([
            'submitMode' => 'queue',
            'submitActions' => [$this->validAction(['enabled' => false])],
        ]);

        $this->assertSame([], $result['actions']);
        $this->assertFalse($result['has_queue_actions']);
    }

    public function test_config_booleans_are_normalized(): void
    {
        $action = $this->validAction();
        $action['config']['isDownload'] = '1';
        $action['config']['supports_idempotency'] = 1;

        $result = $this->parser->parse([
            'submitMode' => 'queue',
            'submitActions' => [$action],
        ]);

        $this->assertTrue($result['actions'][0]['config']['isDownload']);
        $this->assertTrue($result['actions'][0]['config']['supports_idempotency']);
    }

    public function test_json_string_actions_are_decoded(): void
    {
        $result = $this->parser->parse([
            'submitMode' => 'queue',
            'submitActions' => json_encode([$this->validAction()]),
        ]);

        $this->assertCount(1, $result['actions']);
        $this->assertTrue($result['has_queue_actions']);
    }

    public function test_headers_must_be_valid_json_object(): void
    {
        $action = $this->validAction();
        $action['config']['headers'] = '{not valid json';

        $result = $this->parser->parse([
            'submitMode' => 'queue',
            'submitActions' => [$action],
        ]);

        $this->assertSame([], $result['actions']);
        $this->assertFalse($result['has_queue_actions']);
        $this->assertContains('invalid_api_headers', array_column($result['issues'], 'code'));
    }

    public function test_headers_json_list_is_invalid(): void
    {
        $action = $this->validAction();
        $action['config']['headers'] = '["Content-Type"]';

        $result = $this->parser->parse([
            'submitMode' => 'queue',
            'submitActions' => [$action],
        ]);

        $this->assertSame([], $result['actions']);
        $this->assertContains('invalid_api_headers', array_column($result['issues'], 'code'));
    }

    public function test_headers_json_scalar_is_invalid(): void
    {
        $action = $this->validAction();
        $action['config']['headers'] = '"text"';

        $result = $this->parser->parse([
            'submitMode' => 'queue',
            'submitActions' => [$action],
        ]);

        $this->assertSame([], $result['actions']);
        $this->assertContains('invalid_api_headers', array_column($result['issues'], 'code'));
    }

    public function test_headers_null_or_empty_is_allowed(): void
    {
        $nullAction = $this->validAction();
        $nullAction['config']['headers'] = null;

        $emptyAction = $this->validAction(['action_key' => 'api:empty']);
        $emptyAction['config']['headers'] = '';

        $result = $this->parser->parse([
            'submitMode' => 'queue',
            'submitActions' => [$nullAction, $emptyAction],
        ]);

        $this->assertCount(2, $result['actions']);
        $this->assertTrue($result['has_queue_actions']);
    }

    public function test_headers_valid_object_is_allowed(): void
    {
        $emptyObject = $this->validAction(['action_key' => 'api:empty-object']);
        $emptyObject['config']['headers'] = '{}';

        $withHeaders = $this->validAction(['action_key' => 'api:with-headers']);
        $withHeaders['config']['headers'] = '{"Authorization":"Bearer x"}';

        $result = $this->parser->parse([
            'submitMode' => 'queue',
            'submitActions' => [$emptyObject, $withHeaders],
        ]);

        $this->assertCount(2, $result['actions']);
        $this->assertTrue($result['has_queue_actions']);
    }

    public function test_combine_requires_download(): void
    {
        $action = $this->validAction([
            'iteration' => 'each',
            'config' => [
                'isDownload' => false,
                'combine' => true,
            ],
        ]);

        $result = $this->parser->parse([
            'submitMode' => 'queue',
            'submitActions' => [$action],
        ]);

        $this->assertSame([], $result['actions']);
        $this->assertContains('invalid_combine', array_column($result['issues'], 'code'));
    }

    public function test_combine_requires_each_iteration(): void
    {
        $action = $this->validAction([
            'iteration' => 'whole',
            'config' => [
                'isDownload' => true,
                'combine' => true,
            ],
        ]);

        $result = $this->parser->parse([
            'submitMode' => 'queue',
            'submitActions' => [$action],
        ]);

        $this->assertSame([], $result['actions']);
        $this->assertContains('invalid_combine', array_column($result['issues'], 'code'));
    }

    public function test_combine_is_preserved_for_download_each(): void
    {
        $action = $this->validAction([
            'iteration' => 'each',
            'config' => [
                'isDownload' => true,
                'combine' => true,
            ],
        ]);

        $result = $this->parser->parse([
            'submitMode' => 'queue',
            'submitActions' => [$action],
        ]);

        $this->assertCount(1, $result['actions']);
        $this->assertTrue($result['actions'][0]['config']['combine']);
    }
}
