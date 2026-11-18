<?php

namespace Tests\Unit\PROMASYS;

use App\Services\PROMASYS\KbCardCodeService;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class KbCardCodeServiceTest extends TestCase
{
    private KbCardCodeService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new KbCardCodeService();
    }

    public function test_formats_code(): void
    {
        $this->assertSame('PROMA-000001', $this->service->formatCode('PROMA', 1));
        $this->assertSame('PROMA-000042', $this->service->formatCode('PROMA', 42));
    }

    public function test_uppercases_and_trims_key(): void
    {
        $this->assertSame('IT-000001', $this->service->formatCode('  it  ', 1));
    }

    public function test_rejects_invalid_key(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->service->formatCode('PRO MA', 1);
    }

    public function test_rejects_non_positive_number(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->service->formatCode('PROMA', 0);
    }
}
