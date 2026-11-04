<?php

namespace Tests\Unit\CMS;

use App\Services\CMS\FormSubmissionProgressPublisher;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class FormSubmissionProgressPublisherTest extends TestCase
{
    private array $captured = [];

    private function publisher(): FormSubmissionProgressPublisher
    {
        $this->captured = [];

        return new FormSubmissionProgressPublisher(function (array $payload) {
            $this->captured[] = $payload;
        });
    }

    private function submission(string $status, int $total, int $completed, int $failed): array
    {
        return [
            'submission_key' => (string) \Illuminate\Support\Str::ulid(),
            'cfaud_batch' => 7,
            'status' => $status,
            'total_items' => $total,
            'completed_items' => $completed,
            'failed_items' => $failed,
        ];
    }

    public function test_payload_contract_for_all_statuses(): void
    {
        $publisher = $this->publisher();
        $publisher->publish($this->submission('pending', 3, 0, 0));
        $publisher->publish($this->submission('processing', 3, 1, 0));
        $publisher->publish($this->submission('success', 3, 3, 0));
        $publisher->publish($this->submission('partial', 3, 2, 1));
        $publisher->publish($this->submission('failed', 3, 0, 3));

        $this->assertCount(5, $this->captured);

        $types = ['pending' => 'info', 'processing' => 'info', 'success' => 'success', 'partial' => 'warning', 'failed' => 'error'];

        foreach ($this->captured as $index => $payload) {
            $this->assertSame(['app', 'message', 'type', 'status', 'data'], array_keys($payload));
            $this->assertSame('cms_submission', $payload['app']);
            $this->assertSame(array_keys($types)[$index], $payload['status']);
            $this->assertSame($types[$payload['status']], $payload['type']);
            $this->assertMatchesRegularExpression('/^\d+\/\d+ processed$/', $payload['message']);

            $this->assertSame(['event_version', 'event_id', 'submission_key', 'batch_id', 'status', 'total_items', 'completed_items', 'failed_items', 'updated_at'], array_keys($payload['data']));
            $this->assertSame(1, $payload['data']['event_version']);
            $this->assertSame(7, $payload['data']['batch_id']);
            $this->assertSame($payload['status'], $payload['data']['status']);
            $this->assertSame(26, strlen($payload['data']['event_id']));
            $this->assertNotSame('rpa', $payload['app']);
            $this->assertIsString($payload['data']['updated_at']);
        }
    }

    public function test_event_ids_are_unique(): void
    {
        $publisher = $this->publisher();
        $publisher->publish($this->submission('pending', 3, 0, 0));
        $publisher->publish($this->submission('pending', 3, 0, 0));

        $ids = array_map(fn ($payload) => $payload['data']['event_id'], $this->captured);

        $this->assertCount(2, array_unique($ids));
    }

    public function test_no_sensitive_fields_are_published(): void
    {
        $publisher = $this->publisher();
        $publisher->publish($this->submission('success', 3, 3, 0) + [
            'username' => 'secret-user',
            'user_id' => 'secret-user',
            'last_error' => 'stack trace',
            'items' => [['value_snapshot' => 'FILE-A']],
            'idempotency_key' => 'secret-key',
            'result' => '{"api":"body"}',
            'submission_identity_key' => 'identity',
        ]);

        $payload = $this->captured[0];
        $flat = json_encode($payload);

        foreach (['secret-user', 'stack trace', 'FILE-A', 'secret-key', '{"api":"body"}', 'identity', 'username', 'user_id', 'last_error', 'idempotency_key', 'value_snapshot', 'result'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $flat);
        }

        $this->assertArrayNotHasKey('items', $payload);
        $this->assertArrayNotHasKey('items', $payload['data']);
    }

    public function test_transport_failure_is_swallowed(): void
    {
        $publisher = new FormSubmissionProgressPublisher(function () {
            throw new RuntimeException('redis down');
        });

        $publisher->publish($this->submission('success', 3, 3, 0));

        $this->assertTrue(true);
    }

    public function test_missing_submission_key_is_skipped(): void
    {
        $publisher = $this->publisher();
        $publisher->publish(['status' => 'success', 'total_items' => 1]);

        $this->assertSame([], $this->captured);
    }

    public function test_accepts_batch_id_fallback(): void
    {
        $publisher = $this->publisher();
        $publisher->publish([
            'submission_key' => (string) \Illuminate\Support\Str::ulid(),
            'batch_id' => 9,
            'status' => 'pending',
            'total_items' => 1,
            'completed_items' => 0,
            'failed_items' => 0,
        ]);

        $this->assertSame(9, $this->captured[0]['data']['batch_id']);
    }
}
