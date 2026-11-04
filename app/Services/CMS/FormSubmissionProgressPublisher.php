<?php

namespace App\Services\CMS;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;

final class FormSubmissionProgressPublisher
{
    private $transport;

    public function __construct(?callable $transport = null)
    {
        $this->transport = $transport;
    }

    public function publish(array $submission): void
    {
        $submissionKey = (string) ($submission['submission_key'] ?? '');
        if ($submissionKey === '') {
            return;
        }

        try {
            $status = (string) ($submission['status'] ?? 'pending');
            $total = (int) ($submission['total_items'] ?? 0);
            $completed = (int) ($submission['completed_items'] ?? 0);
            $failed = (int) ($submission['failed_items'] ?? 0);
            $batchId = (int) ($submission['cfaud_batch'] ?? $submission['batch_id'] ?? 0);

            $payload = [
                'app' => 'cms_submission',
                'message' => $completed . '/' . $total . ' processed',
                'type' => $this->typeFor($status),
                'status' => $status,
                'data' => [
                    'event_version' => 1,
                    'event_id' => (string) Str::ulid(),
                    'submission_key' => $submissionKey,
                    'batch_id' => $batchId,
                    'status' => $status,
                    'total_items' => $total,
                    'completed_items' => $completed,
                    'failed_items' => $failed,
                    'updated_at' => now()->toIso8601String(),
                ],
            ];

            if ($this->transport !== null) {
                call_user_func($this->transport, $payload);

                return;
            }

            Redis::publish('portalv2', json_encode($payload));
        } catch (\Throwable $e) {
            try {
                if (\Illuminate\Support\Facades\Facade::getFacadeApplication() !== null) {
                    Log::warning('CMS progress publish failed.', ['exception' => get_class($e)]);
                }
            } catch (\Throwable $loggingFailure) {
            }
        }
    }

    private function typeFor(string $status): string
    {
        return match ($status) {
            'success' => 'success',
            'partial' => 'warning',
            'failed' => 'error',
            default => 'info',
        };
    }
}
