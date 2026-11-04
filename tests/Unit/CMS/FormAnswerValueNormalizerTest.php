<?php

namespace Tests\Unit\CMS;

use App\Support\CMS\FormAnswerValueNormalizer;
use ArrayIterator;
use PHPUnit\Framework\TestCase;

class FormAnswerValueNormalizerTest extends TestCase
{
    private FormAnswerValueNormalizer $normalizer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->normalizer = new FormAnswerValueNormalizer();
    }

    public function test_null_empty_and_empty_string_produce_no_items(): void
    {
        $this->assertSame([], $this->normalizer->items(null));
        $this->assertSame([], $this->normalizer->items(''));
        $this->assertSame([], $this->normalizer->items([]));
        $this->assertSame([], $this->normalizer->items('null'));
    }

    public function test_scalar_becomes_single_item(): void
    {
        $this->assertSame(['FILE-001'], $this->normalizer->items('FILE-001'));
        $this->assertSame([5], $this->normalizer->items(5));
        $this->assertSame([true], $this->normalizer->items(true));
    }

    public function test_json_list_is_expanded(): void
    {
        $this->assertSame(
            ['FILE-001', 'FILE-002', 'FILE-003'],
            $this->normalizer->items('["FILE-001","FILE-002","FILE-003"]')
        );
    }

    public function test_php_list_is_expanded(): void
    {
        $this->assertSame(['A', 'B'], $this->normalizer->items(['A', 'B']));
    }

    public function test_traversable_list_is_expanded(): void
    {
        $this->assertSame(['A', 'B'], $this->normalizer->items(new ArrayIterator(['A', 'B'])));
    }

    public function test_associative_array_is_one_item(): void
    {
        $this->assertSame([['k' => 'v']], $this->normalizer->items(['k' => 'v']));
    }

    public function test_json_object_is_one_item(): void
    {
        $this->assertSame([['k' => 'v']], $this->normalizer->items('{"k":"v"}'));
    }

    public function test_whole_returns_one_value(): void
    {
        $this->assertNull($this->normalizer->whole(null));
        $this->assertNull($this->normalizer->whole(''));
        $this->assertSame('x', $this->normalizer->whole('x'));
        $this->assertSame(['A', 'B'], $this->normalizer->whole('["A","B"]'));
        $this->assertSame(['k' => 'v'], $this->normalizer->whole('{"k":"v"}'));
    }

    public function test_normalize_switches_between_whole_and_each(): void
    {
        $this->assertSame(['A', 'B'], $this->normalizer->normalize(['A', 'B'], 'each'));
        $this->assertSame(['A', 'B'], $this->normalizer->normalize(['A', 'B'], 'whole'));
        $this->assertSame(['x'], $this->normalizer->normalize('x', 'each'));
        $this->assertSame('x', $this->normalizer->normalize('x', 'whole'));
    }

    public function test_canonical_json_is_deterministic_for_associative_keys(): void
    {
        $a = ['b' => 1, 'a' => 2];
        $b = ['a' => 2, 'b' => 1];

        $this->assertSame($this->normalizer->canonicalJson($a), $this->normalizer->canonicalJson($b));
    }

    public function test_canonical_json_sorts_nested_keys(): void
    {
        $a = ['outer' => ['z' => 1, 'a' => 2], 'list' => [3, 2, 1]];
        $b = ['list' => [3, 2, 1], 'outer' => ['a' => 2, 'z' => 1]];

        $this->assertSame($this->normalizer->canonicalJson($a), $this->normalizer->canonicalJson($b));
    }

    public function test_canonical_json_preserves_list_order(): void
    {
        $this->assertNotSame(
            $this->normalizer->canonicalJson([2, 1]),
            $this->normalizer->canonicalJson([1, 2])
        );
    }

    public function test_hash_is_sha256_and_deterministic(): void
    {
        $first = $this->normalizer->hash(['b' => 1, 'a' => 2]);
        $second = $this->normalizer->hash(['a' => 2, 'b' => 1]);

        $this->assertSame($first, $second);
        $this->assertSame(64, strlen($first));
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $first);
    }

    public function test_data_uri_is_not_a_safe_snapshot(): void
    {
        $this->assertNull($this->normalizer->safeSnapshot('data:application/pdf;base64,JVBERi0xLjQK'));
        $this->assertFalse($this->normalizer->isSafeSnapshot('data:application/pdf;base64,JVBERi0xLjQK'));
    }

    public function test_long_base64_is_not_a_safe_snapshot(): void
    {
        $base64 = str_repeat('QUJDREVGRw==', 40);

        $this->assertNull($this->normalizer->safeSnapshot($base64));
    }

    public function test_normal_short_value_is_a_safe_snapshot(): void
    {
        $this->assertSame('FILE-001', $this->normalizer->safeSnapshot('FILE-001'));
        $this->assertTrue($this->normalizer->isSafeSnapshot('FILE-001'));
    }

    public function test_oversized_value_is_not_a_safe_snapshot(): void
    {
        $this->assertNull($this->normalizer->safeSnapshot(str_repeat('a', 4001)));
    }

    public function test_array_with_unsafe_nested_value_is_not_a_safe_snapshot(): void
    {
        $this->assertNull($this->normalizer->safeSnapshot(['ok', 'data:text/plain;base64,QUJD']));
    }

    public function test_normal_array_snapshot_is_canonical_json(): void
    {
        $this->assertSame(
            '["FILE-001","FILE-002"]',
            $this->normalizer->safeSnapshot(['FILE-001', 'FILE-002'])
        );
    }
}
