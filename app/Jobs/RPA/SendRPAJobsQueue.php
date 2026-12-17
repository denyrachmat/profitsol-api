<?php

namespace App\Jobs\RPA;

use App\Models\PORTAL\PortalRPAHist;
use App\Models\PORTAL\PortalRPAMaster;
use App\Services\RPA\RpaBridgeClient;
use App\Services\RPA\RpaHistoryService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class SendRPAJobsQueue implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $id;
    public $tries;
    public $timeout;

    public function __construct($id = '')
    {
        $this->id = $id;
        $this->tries = max(1, (int) config('rpa.max_attempts', 3));
        $this->timeout = max(1, (int) config('rpa.timeout', 60)) + 15;
    }

    /**
     * Exponential-ish backoff between bridge attempts (seconds).
     */
    public function backoff(): array
    {
        $backoff = config('rpa.backoff', [10, 60, 300]);

        return is_array($backoff) && $backoff !== [] ? array_values($backoff) : [10];
    }

    public function handle(RpaBridgeClient $client, RpaHistoryService $history): void
    {
        $getHist = PortalRPAHist::find($this->id);

        if (!$getHist) {
            Log::warning('RPA job history not found', ['id' => $this->id]);
            return;
        }

        $master = PortalRPAMaster::find($getHist->prh_prmid);

        if (!$master) {
            $history->markFailed($getHist, 'RPA master not found.');
            return;
        }

        if (!$master->prm_isactive) {
            $history->markFailed($getHist, 'RPA master is inactive.');
            return;
        }

        if ($master->prm_type !== 'api') {
            $history->markFailed($getHist, 'Unsupported RPA type: ' . $master->prm_type);
            return;
        }

        if (!$this->claimJob()) {
            $history->publish(
                $getHist->fresh() ?? $getHist,
                'RPA Job ID ' . $this->id . ' : Already processed.',
                'yellow',
                'warning'
            );
            return;
        }

        $getHist->refresh();
        $history->publish($getHist, 'RPA Job ID ' . $this->id . ' : Process starting.', 'yellow', 'warning');

        $attempt = max(1, (int) ($getHist->prh_attempts ?? 1));

        try {
            $response = $client->send($getHist, $master, $attempt);
        } catch (Throwable $e) {
            Log::error('RPA bridge request failed', [
                'id' => $this->id,
                'attempt' => $attempt,
                'error' => $e->getMessage(),
            ]);

            $isSyncQueue = config('queue.default') === 'sync' || $this->job === null;
            $isFinalAttempt = $this->attempts() >= $this->tries;

            if ($isSyncQueue) {
                // Sync queue cannot retry; record the failure without breaking the caller.
                $history->markFailed($getHist, 'RPA bridge request failed: ' . $e->getMessage());
                return;
            }

            if ($isFinalAttempt) {
                // Queue worker will invoke failed() after this exception.
                PortalRPAHist::where('id', $this->id)
                    ->where('prh_flag', PortalRPAHist::FLAG_RUNNING)
                    ->update([
                        'prh_flag' => PortalRPAHist::FLAG_FAILED,
                        'prh_error' => substr('RPA bridge request failed: ' . $e->getMessage(), 0, 1000),
                        'prh_finished_at' => now(),
                    ]);

                throw $e;
            }

            // Release the row back to pending so the queued retry can claim it.
            PortalRPAHist::where('id', $this->id)
                ->where('prh_flag', PortalRPAHist::FLAG_RUNNING)
                ->update([
                    'prh_flag' => PortalRPAHist::FLAG_PENDING,
                    'prh_error' => substr($e->getMessage(), 0, 1000),
                ]);

            $history->publish(
                $getHist->fresh() ?? $getHist,
                'RPA Job ID ' . $this->id . ' : Request failed, will retry.',
                'yellow',
                'warning'
            );

            throw $e;
        }

        $interpreted = $client->interpret($response);
        $getHist->refresh();

        // A fast callback may already have settled the row while we waited.
        if ((int) $getHist->prh_flag !== PortalRPAHist::FLAG_RUNNING) {
            return;
        }

        $updates = [
            'prh_response' => $response['raw'] ?? null,
            'prh_error' => null,
        ];

        if (!empty($interpreted['run_id'])) {
            $updates['prh_run_id'] = $interpreted['run_id'];
        }

        if ($interpreted['flag'] === PortalRPAHist::FLAG_SUCCESS) {
            $updates['prh_flag'] = PortalRPAHist::FLAG_SUCCESS;
            $updates['prh_finished_at'] = now();
            $updates['prh_result'] = $interpreted['result'] ?? $getHist->prh_result ?? 'Processed successfully.';
        } elseif ($interpreted['flag'] === PortalRPAHist::FLAG_FAILED) {
            $updates['prh_flag'] = PortalRPAHist::FLAG_FAILED;
            $updates['prh_finished_at'] = now();
            $updates['prh_error'] = $interpreted['result'] ?? $getHist->prh_error ?? 'RPA bridge reported failure.';
            $updates['prh_result'] = $interpreted['result'] ?? $getHist->prh_result;
        } elseif (!empty($interpreted['result'])) {
            $updates['prh_result'] = $interpreted['result'];
        }

        $getHist->fill($updates)->save();
        $history->publishForFlag($getHist->fresh() ?? $getHist, $interpreted['flag']);
    }

    /**
     * Atomically move a pending/failed (or stale running) row to running.
     */
    private function claimJob(): bool
    {
        $staleBefore = now()->subSeconds(max(1, (int) config('rpa.stale_after', 300)));

        $claimed = PortalRPAHist::where('id', $this->id)
            ->where(function ($query) use ($staleBefore) {
                $query->whereIn('prh_flag', [
                    PortalRPAHist::FLAG_PENDING,
                    PortalRPAHist::FLAG_FAILED,
                ])->orWhere(function ($stale) use ($staleBefore) {
                    $stale->where('prh_flag', PortalRPAHist::FLAG_RUNNING)
                        ->where(function ($started) use ($staleBefore) {
                            $started->whereNull('prh_started_at')
                                ->orWhere('prh_started_at', '<', $staleBefore);
                        });
                });
            })
            ->update([
                'prh_flag' => PortalRPAHist::FLAG_RUNNING,
                'prh_started_at' => now(),
                'prh_finished_at' => null,
                'prh_error' => null,
                'prh_attempts' => DB::raw('COALESCE(prh_attempts, 0) + 1'),
            ]);

        return $claimed === 1;
    }

    /**
     * Called by the queue worker when all attempts are exhausted.
     */
    public function failed(?Throwable $e): void
    {
        $getHist = PortalRPAHist::find($this->id);

        if (!$getHist) {
            return;
        }

        if (in_array((int) $getHist->prh_flag, [
            PortalRPAHist::FLAG_SUCCESS,
            PortalRPAHist::FLAG_CANCELLED,
        ], true)) {
            return;
        }

        app(RpaHistoryService::class)->markFailed(
            $getHist,
            'RPA job failed: ' . ($e?->getMessage() ?? 'unknown error')
        );
    }
}
