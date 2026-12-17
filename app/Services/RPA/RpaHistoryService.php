<?php

namespace App\Services\RPA;

use App\Models\PORTAL\PortalRPAHist;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use InvalidArgumentException;
use Throwable;

class RpaHistoryService
{
    public function publish(PortalRPAHist $hist, string $message, string $type = 'yellow', string $status = 'warning', array $extra = []): void
    {
        try {
            Redis::publish('portalv2', json_encode(array_merge([
                'app' => 'rpa',
                'message' => $message,
                'type' => $type,
                'status' => $status,
                'data' => $hist,
            ], $extra)));
        } catch (Throwable $e) {
            Log::warning('RPA Redis publish failed', [
                'history_id' => $hist->id ?? null,
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function publishForFlag(PortalRPAHist $hist, ?int $flag = null): void
    {
        $flag = $flag ?? (int) $hist->prh_flag;

        [$type, $status, $suffix] = match ($flag) {
            PortalRPAHist::FLAG_SUCCESS => ['green', 'success', 'Processed successfully.'],
            PortalRPAHist::FLAG_FAILED => ['red', 'error', 'Process failed.'],
            PortalRPAHist::FLAG_CANCELLED => ['red', 'error', 'Cancelled.'],
            PortalRPAHist::FLAG_RUNNING => ['yellow', 'warning', 'Process starting.'],
            default => ['yellow', 'warning', 'Waiting for process.'],
        };

        $this->publish($hist, 'RPA Job ID ' . $hist->id . ' : ' . $suffix, $type, $status);
    }

    public function markFailed(PortalRPAHist $hist, string $message): PortalRPAHist
    {
        $hist->fill([
            'prh_flag' => PortalRPAHist::FLAG_FAILED,
            'prh_error' => $message,
            'prh_result' => $hist->prh_result ?: $message,
            'prh_finished_at' => now(),
        ])->save();

        $fresh = $hist->fresh() ?? $hist;
        $this->publish($fresh, 'RPA Job ID ' . $fresh->id . ' : Process failed.', 'red', 'error');

        return $fresh;
    }

    public function resolveFlag(array $data): ?int
    {
        if (array_key_exists('prh_flag', $data) && $data['prh_flag'] !== '' && $data['prh_flag'] !== null) {
            if (!is_numeric($data['prh_flag'])) {
                throw new InvalidArgumentException('Invalid prh_flag value.');
            }
            return $this->assertValidFlag((int) $data['prh_flag']);
        }

        $status = strtolower(trim((string) ($data['status'] ?? '')));

        if ($status === '') {
            return null;
        }

        return match ($status) {
            'pending', 'queued', '0' => PortalRPAHist::FLAG_PENDING,
            'running', 'processing', 'started', 'in_progress', '1' => PortalRPAHist::FLAG_RUNNING,
            'success', 'succeeded', 'completed', 'complete', 'done', 'ok', '2' => PortalRPAHist::FLAG_SUCCESS,
            'failed', 'failure', 'error', 'errored', '3' => PortalRPAHist::FLAG_FAILED,
            'cancelled', 'canceled', '4' => PortalRPAHist::FLAG_CANCELLED,
            default => throw new InvalidArgumentException('Invalid RPA status: ' . $status),
        };
    }

    /**
     * Apply a callback/status update to a history row and publish the matching event.
     */
    public function applyResult(PortalRPAHist $hist, array $data): PortalRPAHist
    {
        $flag = $this->resolveFlag($data);
        $updates = [];

        if ($flag !== null) {
            $updates['prh_flag'] = $flag;
        }

        if (array_key_exists('prh_result', $data)) {
            $updates['prh_result'] = $this->stringify($data['prh_result']);
        }
        if (array_key_exists('result', $data)) {
            $updates['prh_result'] = $this->stringify($data['result']);
        }

        if (array_key_exists('prh_response', $data)) {
            $updates['prh_response'] = $this->stringify($data['prh_response']);
        }
        if (array_key_exists('response', $data)) {
            $updates['prh_response'] = $this->stringify($data['response']);
        }

        if (array_key_exists('prh_error', $data)) {
            $updates['prh_error'] = $this->stringify($data['prh_error']);
        }
        if (array_key_exists('error', $data)) {
            $updates['prh_error'] = $this->stringify($data['error']);
        }

        if (array_key_exists('prh_run_id', $data)) {
            $updates['prh_run_id'] = $this->stringify($data['prh_run_id']);
        }
        if (array_key_exists('run_id', $data)) {
            $updates['prh_run_id'] = $this->stringify($data['run_id']);
        }

        if (array_key_exists('prh_attempts', $data) && is_numeric($data['prh_attempts'])) {
            $updates['prh_attempts'] = (int) $data['prh_attempts'];
        }
        if (array_key_exists('attempt', $data) && is_numeric($data['attempt'])) {
            $updates['prh_attempts'] = (int) $data['attempt'];
        }

        if ($flag !== null) {
            $updates['prh_finished_at'] = in_array($flag, [
                PortalRPAHist::FLAG_SUCCESS,
                PortalRPAHist::FLAG_FAILED,
                PortalRPAHist::FLAG_CANCELLED,
            ], true) ? now() : null;

            if (in_array($flag, [PortalRPAHist::FLAG_RUNNING, PortalRPAHist::FLAG_PENDING], true)) {
                $updates['prh_error'] = null;
            }
            if ($flag === PortalRPAHist::FLAG_SUCCESS) {
                $updates['prh_error'] = null;
            }
        }

        $hist->fill($updates)->save();
        $fresh = $hist->fresh() ?? $hist;
        $this->publishForFlag($fresh, $flag ?? (int) $fresh->prh_flag);

        return $fresh;
    }

    private function assertValidFlag(int $flag): int
    {
        $valid = [
            PortalRPAHist::FLAG_PENDING,
            PortalRPAHist::FLAG_RUNNING,
            PortalRPAHist::FLAG_SUCCESS,
            PortalRPAHist::FLAG_FAILED,
            PortalRPAHist::FLAG_CANCELLED,
        ];

        if (!in_array($flag, $valid, true)) {
            throw new InvalidArgumentException('Invalid prh_flag value: ' . $flag);
        }

        return $flag;
    }

    private function stringify(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (is_string($value)) {
            return $value;
        }

        if (is_scalar($value)) {
            return (string) $value;
        }

        return json_encode($value);
    }
}
