<?php

namespace Tests\Unit\PROMASYS;

use App\Services\PROMASYS\KbRankService;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class KbRankServiceTest extends TestCase
{
    private KbRankService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new KbRankService();
    }

    public function test_append_from_empty(): void
    {
        $this->assertSame('000000001000', $this->service->rankForAppend(null));
        $this->assertSame('000000001000', $this->service->rankForAppend(''));
    }

    public function test_append_after_existing(): void
    {
        $this->assertSame('000000002000', $this->service->rankForAppend('000000001000'));
    }

    public function test_between_two_ranks(): void
    {
        $this->assertSame('000000001500', $this->service->rankBetween('000000001000', '000000002000'));
    }

    public function test_between_null_before(): void
    {
        $this->assertSame('000000000500', $this->service->rankBetween(null, '000000001000'));
    }

    public function test_between_null_after(): void
    {
        $this->assertSame('000000002000', $this->service->rankBetween('000000001000', null));
    }

    public function test_between_exhausted_throws(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('RANK_SPACE_EXHAUSTED');
        $this->service->rankBetween('000000001000', '000000001001');
    }

    public function test_between_invalid_order_throws(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('RANK_ORDER_INVALID');
        $this->service->rankBetween('000000002000', '000000001000');
    }

    public function test_rebalance_spacing(): void
    {
        $this->assertSame(
            ['000000001000', '000000002000', '000000003000'],
            $this->service->rebalance(3)
        );
    }

    public function test_ranks_sort_lexicographically(): void
    {
        $this->assertLessThan(0, strcmp('000000001000', '000000002000'));
        $this->assertLessThan(0, strcmp('000000001000', '000000001500'));
    }

    public function test_parse_rejects_non_digits(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->service->parse('abc');
    }

    public function test_format_rejects_negative(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->service->format(-1);
    }
}
