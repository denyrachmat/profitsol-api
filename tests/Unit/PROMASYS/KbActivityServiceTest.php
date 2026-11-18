<?php

namespace Tests\Unit\PROMASYS;

use App\Services\PROMASYS\KbActivityService;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class KbActivityServiceTest extends TestCase
{
    private KbActivityService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new KbActivityService();
    }

    public function test_builds_minimal_payload(): void
    {
        $payload = $this->service->buildPayload([
            'kbp_id' => 1,
            'actor_username' => 'deny',
            'action' => KbActivityService::ACTION_CARD_CREATED,
        ]);

        $this->assertSame(1, $payload['kbp_id']);
        $this->assertNull($payload['kbc_id']);
        $this->assertSame('deny', $payload['kba_actor_username']);
        $this->assertSame('user', $payload['kba_actor_type']);
        $this->assertSame('card_created', $payload['kba_action']);
        $this->assertNotEmpty($payload['kba_correlation_id']);
        $this->assertNull($payload['kba_before']);
        $this->assertNull($payload['kba_after']);
        $this->assertNull($payload['kba_meta']);
    }

    public function test_preserves_structured_values(): void
    {
        $payload = $this->service->buildPayload([
            'kbp_id' => 1,
            'kbc_id' => 10,
            'actor_username' => 'deny',
            'action' => KbActivityService::ACTION_CARD_MOVED,
            'before' => ['stage' => 'Todo'],
            'after' => ['stage' => 'Doing'],
            'meta' => ['stage_code' => 'DOING'],
            'correlation_id' => 'corr-1',
        ]);

        $this->assertSame(['stage' => 'Todo'], $payload['kba_before']);
        $this->assertSame(['stage' => 'Doing'], $payload['kba_after']);
        $this->assertSame(['stage_code' => 'DOING'], $payload['kba_meta']);
        $this->assertSame('corr-1', $payload['kba_correlation_id']);
    }

    public function test_preserves_scalar_values(): void
    {
        $payload = $this->service->buildPayload([
            'kbp_id' => 1,
            'actor_username' => 'deny',
            'action' => KbActivityService::ACTION_DUE_DATE_CHANGED,
            'before' => '2026-11-10',
            'after' => '2026-11-15',
        ]);

        $this->assertSame('2026-11-10', $payload['kba_before']);
        $this->assertSame('2026-11-15', $payload['kba_after']);
    }

    public function test_rejects_unknown_action(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->service->buildPayload([
            'kbp_id' => 1,
            'actor_username' => 'deny',
            'action' => 'exploded',
        ]);
    }

    public function test_rejects_unknown_actor_type(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->service->buildPayload([
            'kbp_id' => 1,
            'actor_username' => 'deny',
            'actor_type' => 'robot',
            'action' => KbActivityService::ACTION_CARD_CREATED,
        ]);
    }

    public function test_rejects_missing_actor(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->service->buildPayload([
            'kbp_id' => 1,
            'action' => KbActivityService::ACTION_CARD_CREATED,
        ]);
    }

    public function test_rejects_missing_project(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->service->buildPayload([
            'actor_username' => 'deny',
            'action' => KbActivityService::ACTION_CARD_CREATED,
        ]);
    }
}
