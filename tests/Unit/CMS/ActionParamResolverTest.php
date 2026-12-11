<?php

namespace Tests\Unit\CMS;

use App\Support\CMS\ActionParamResolver;
use PHPUnit\Framework\TestCase;

class ActionParamResolverTest extends TestCase
{
    private ActionParamResolver $resolver;

    protected function setUp(): void
    {
        parent::setUp();
        $this->resolver = new ActionParamResolver();
    }

    public function test_iteration_each_resolves_source_field_to_current_item_only(): void
    {
        $params = [
            ['param_name' => 'file_id', 'param_type' => 'text', 'form_id' => '911001'],
        ];

        $result = $this->resolver->resolve($params, [
            'source_field' => '911001',
            'iteration' => 'each',
            'item_value' => 'FILE-002',
            'whole_value' => ['FILE-001', 'FILE-002', 'FILE-003'],
            'answers' => ['911001' => ['FILE-001', 'FILE-002', 'FILE-003']],
        ]);

        $this->assertSame('FILE-002', $result['file_id']);
    }

    public function test_iteration_whole_resolves_source_field_to_whole_value(): void
    {
        $params = [
            ['param_name' => 'file_ids', 'param_type' => 'json', 'form_id' => '911001'],
        ];

        $result = $this->resolver->resolve($params, [
            'source_field' => '911001',
            'iteration' => 'whole',
            'item_value' => 'FILE-002',
            'whole_value' => ['FILE-001', 'FILE-002', 'FILE-003'],
            'answers' => ['911001' => ['FILE-001', 'FILE-002', 'FILE-003']],
        ]);

        $this->assertSame(['FILE-001', 'FILE-002', 'FILE-003'], $result['file_ids']);
    }

    public function test_other_field_resolves_from_stored_answers(): void
    {
        $params = [
            ['param_name' => 'employee', 'param_type' => 'text', 'form_id' => '911002'],
        ];

        $result = $this->resolver->resolve($params, [
            'source_field' => '911001',
            'iteration' => 'each',
            'item_value' => 'FILE-002',
            'whole_value' => ['FILE-001'],
            'answers' => ['911001' => ['FILE-001'], '911002' => 'EMP-001'],
        ]);

        $this->assertSame('EMP-001', $result['employee']);
    }

    public function test_other_field_resolves_from_callable_provider(): void
    {
        $params = [
            ['param_name' => 'employee', 'param_type' => 'text', 'form_id' => 911002],
        ];

        $result = $this->resolver->resolve($params, [
            'source_field' => '911001',
            'iteration' => 'whole',
            'item_value' => null,
            'whole_value' => ['FILE-001'],
            'answers' => fn (string $formId) => $formId === '911002' ? 'EMP-002' : null,
        ]);

        $this->assertSame('EMP-002', $result['employee']);
    }

    public function test_null_form_id_uses_default_value(): void
    {
        $params = [
            ['param_name' => 'plant', 'param_type' => 'text', 'form_id' => null, 'default_value' => 'SME'],
        ];

        $result = $this->resolver->resolve($params, [
            'source_field' => '911001',
            'iteration' => 'each',
            'item_value' => 'FILE-002',
            'whole_value' => ['FILE-001'],
            'answers' => [],
        ]);

        $this->assertSame('SME', $result['plant']);
    }

    public function test_bound_field_left_blank_falls_back_to_default_value(): void
    {
        $params = [
            ['param_name' => 'inc', 'param_type' => 'float', 'form_id' => '14330', 'default_value' => '20'],
        ];

        $result = $this->resolver->resolve($params, [
            'source_field' => '14338',
            'iteration' => 'each',
            'item_value' => 'folder-a',
            'whole_value' => ['folder-a'],
            'answers' => ['14338' => ['folder-a'], '14330' => ''],
        ]);

        $this->assertSame(20.0, $result['inc']);
    }

    public function test_bound_field_missing_from_answers_falls_back_to_default_value(): void
    {
        $params = [
            ['param_name' => 'dec', 'param_type' => 'float', 'form_id' => '14331', 'default_value' => '15'],
        ];

        $result = $this->resolver->resolve($params, [
            'source_field' => '14338',
            'iteration' => 'each',
            'item_value' => 'folder-a',
            'whole_value' => ['folder-a'],
            'answers' => ['14338' => ['folder-a']],
        ]);

        $this->assertSame(15.0, $result['dec']);
    }

    public function test_bound_field_value_wins_over_default_value(): void
    {
        $params = [
            ['param_name' => 'inc', 'param_type' => 'float', 'form_id' => '14330', 'default_value' => '20'],
        ];

        $result = $this->resolver->resolve($params, [
            'source_field' => '14338',
            'iteration' => 'each',
            'item_value' => 'folder-a',
            'whole_value' => ['folder-a'],
            'answers' => ['14338' => ['folder-a'], '14330' => '35'],
        ]);

        $this->assertSame(35.0, $result['inc']);
    }

    public function test_param_default_is_used_when_default_value_missing(): void
    {
        $params = [
            ['param_name' => 'plant', 'param_type' => 'text', 'param_default' => 'TYO'],
        ];

        $result = $this->resolver->resolve($params, [
            'source_field' => '911001',
            'iteration' => 'whole',
            'item_value' => null,
            'whole_value' => 'x',
            'answers' => [],
        ]);

        $this->assertSame('TYO', $result['plant']);
    }

    public function test_casting_semantics_are_preserved(): void
    {
        $params = [
            ['param_name' => 'int_value', 'param_type' => 'int', 'form_id' => '911001'],
            ['param_name' => 'float_value', 'param_type' => 'float', 'form_id' => '911002'],
            ['param_name' => 'bool_value', 'param_type' => 'bool', 'form_id' => '911003'],
            ['param_name' => 'json_value', 'param_type' => 'json', 'form_id' => '911004'],
            ['param_name' => 'text_json', 'param_type' => 'text', 'form_id' => '911005'],
            ['param_name' => 'text_plain', 'param_type' => 'text', 'form_id' => '911006'],
        ];

        $result = $this->resolver->resolve($params, [
            'source_field' => null,
            'iteration' => 'whole',
            'item_value' => null,
            'whole_value' => null,
            'answers' => [
                '911001' => '42',
                '911002' => '3.5',
                '911003' => 'true',
                '911004' => '{"a":1}',
                '911005' => '[1,2]',
                '911006' => 'plain',
            ],
        ]);

        $this->assertSame(42, $result['int_value']);
        $this->assertSame(3.5, $result['float_value']);
        $this->assertTrue($result['bool_value']);
        $this->assertSame(['a' => 1], $result['json_value']);
        $this->assertSame([1, 2], $result['text_json']);
        $this->assertSame('plain', $result['text_plain']);
    }

    public function test_missing_param_name_is_skipped(): void
    {
        $params = [
            ['param_type' => 'text', 'form_id' => '911001'],
            ['param_name' => 'ok', 'param_type' => 'text', 'default_value' => 'yes'],
        ];

        $result = $this->resolver->resolve($params, [
            'source_field' => null,
            'iteration' => 'whole',
            'item_value' => null,
            'whole_value' => null,
            'answers' => [],
        ]);

        $this->assertSame(['ok' => 'yes'], $result);
    }

    public function test_source_field_comparison_handles_int_and_string_ids(): void
    {
        $params = [
            ['param_name' => 'file_id', 'param_type' => 'text', 'form_id' => 911001],
        ];

        $result = $this->resolver->resolve($params, [
            'source_field' => '911001',
            'iteration' => 'each',
            'item_value' => 'FILE-003',
            'whole_value' => ['FILE-001'],
            'answers' => ['911001' => ['FILE-001']],
        ]);

        $this->assertSame('FILE-003', $result['file_id']);
    }
}
