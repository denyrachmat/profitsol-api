<?php

namespace Tests\Unit\CMS;

use App\Services\CMS\FormSubmissionItemState;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

class FormSubmissionItemStateTest extends TestCase
{
    private FormSubmissionItemState $state;

    protected function setUp(): void
    {
        parent::setUp();
        $this->state = new FormSubmissionItemState();
    }

    public function test_pending_is_claimable(): void
    {
        $this->assertTrue($this->state->isClaimable(['status' => 'pending']));
    }

    public function test_retrying_is_claimable(): void
    {
        $this->assertTrue($this->state->isClaimable(['status' => 'retrying']));
    }

    public function test_success_is_not_claimable(): void
    {
        $this->assertFalse($this->state->isClaimable(['status' => 'success']));
    }

    public function test_failed_is_not_claimable(): void
    {
        $this->assertFalse($this->state->isClaimable(['status' => 'failed']));
    }

    public function test_fresh_processing_is_not_claimable(): void
    {
        $now = new DateTimeImmutable('2026-11-04 10:00:00');

        $this->assertFalse($this->state->isClaimable([
            'status' => 'processing',
            'locked_at' => $now->modify('-60 seconds'),
        ], $now));
    }

    public function test_stale_processing_is_claimable(): void
    {
        $now = new DateTimeImmutable('2026-11-04 10:00:00');

        $this->assertTrue($this->state->isClaimable([
            'status' => 'processing',
            'locked_at' => $now->modify('-181 seconds'),
        ], $now));
    }

    public function test_processing_without_lock_is_claimable(): void
    {
        $this->assertTrue($this->state->isClaimable([
            'status' => 'processing',
            'locked_at' => null,
        ]));
    }

    public function test_should_retry_until_tries_exhausted(): void
    {
        $this->assertTrue($this->state->shouldRetry(1, 5, true));
        $this->assertTrue($this->state->shouldRetry(4, 5, true));
        $this->assertFalse($this->state->shouldRetry(5, 5, true));
        $this->assertFalse($this->state->shouldRetry(1, 5, false));
    }

    public function test_backoff_sequence(): void
    {
        $this->assertSame(10, $this->state->backoffForAttempt(1));
        $this->assertSame(30, $this->state->backoffForAttempt(2));
        $this->assertSame(60, $this->state->backoffForAttempt(3));
        $this->assertSame(120, $this->state->backoffForAttempt(4));
        $this->assertSame(300, $this->state->backoffForAttempt(5));
        $this->assertSame(300, $this->state->backoffForAttempt(6));
    }

    public function test_parent_status_zero_items_is_success(): void
    {
        $this->assertSame([
            'status' => 'success',
            'total_items' => 0,
            'completed_items' => 0,
            'failed_items' => 0,
        ], $this->state->parentStatus([]));
    }

    public function test_parent_status_all_success(): void
    {
        $this->assertSame([
            'status' => 'success',
            'total_items' => 2,
            'completed_items' => 2,
            'failed_items' => 0,
        ], $this->state->parentStatus(['success', 'success']));
    }

    public function test_parent_status_all_failed(): void
    {
        $this->assertSame([
            'status' => 'failed',
            'total_items' => 2,
            'completed_items' => 0,
            'failed_items' => 2,
        ], $this->state->parentStatus(['failed', 'failed']));
    }

    public function test_parent_status_mixed_success_and_failed_is_partial(): void
    {
        $this->assertSame([
            'status' => 'partial',
            'total_items' => 2,
            'completed_items' => 1,
            'failed_items' => 1,
        ], $this->state->parentStatus(['success', 'failed']));
    }

    public function test_parent_status_active_is_processing(): void
    {
        $this->assertSame([
            'status' => 'processing',
            'total_items' => 2,
            'completed_items' => 1,
            'failed_items' => 0,
        ], $this->state->parentStatus(['success', 'pending']));

        $this->assertSame('processing', $this->state->parentStatus(['retrying'])['status']);
        $this->assertSame('processing', $this->state->parentStatus(['processing'])['status']);
    }

    public function test_failed_parent_remains_failed(): void
    {
        $this->assertSame([
            'status' => 'failed',
            'total_items' => 2,
            'completed_items' => 1,
            'failed_items' => 0,
        ], $this->state->parentStatus(['success', 'pending'], 'failed'));
    }
}
