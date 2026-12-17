<?php

namespace Tests\Unit\RPA;

use App\Models\PORTAL\PortalRPAHist;
use App\Services\RPA\RpaHistoryService;
use InvalidArgumentException;
use Tests\TestCase;

class RpaHistoryStatusTest extends TestCase
{
    public function test_resolve_flag_from_numeric_flag_and_status_strings(): void
    {
        $service = new RpaHistoryService();

        $this->assertSame(PortalRPAHist::FLAG_SUCCESS, $service->resolveFlag(['prh_flag' => 2]));
        $this->assertSame(PortalRPAHist::FLAG_FAILED, $service->resolveFlag(['status' => 'error']));
        $this->assertSame(PortalRPAHist::FLAG_RUNNING, $service->resolveFlag(['status' => 'processing']));
        $this->assertSame(PortalRPAHist::FLAG_CANCELLED, $service->resolveFlag(['status' => 'canceled']));
        $this->assertNull($service->resolveFlag([]));
    }

    public function test_resolve_flag_rejects_unknown_values(): void
    {
        $service = new RpaHistoryService();

        $this->expectException(InvalidArgumentException::class);
        $service->resolveFlag(['status' => 'weird']);
    }

    public function test_resolve_flag_rejects_out_of_range_numeric_flag(): void
    {
        $service = new RpaHistoryService();

        $this->expectException(InvalidArgumentException::class);
        $service->resolveFlag(['prh_flag' => 99]);
    }
}
