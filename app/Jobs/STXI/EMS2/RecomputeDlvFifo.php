<?php

namespace App\Jobs\STXI\EMS2;

use App\Http\Controllers\STXI\EMS2\deliveryMethodToPSIController;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class RecomputeDlvFifo implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 1200;

    public function __construct(
        public string $date,
        public array $models
    ) {
        $this->onQueue('default');
    }

    public function handle(): void
    {
        set_time_limit(1200);

        $models = array_values(array_unique($this->models));
        $start = microtime(true);

        Log::info('DLV FIFO recompute started', [
            'date' => $this->date,
            'models' => count($models),
        ]);

        app(deliveryMethodToPSIController::class)
            ->fifoUpdateDLV($this->date, $models, true, false);

        Log::info('DLV FIFO recompute finished', [
            'date' => $this->date,
            'models' => count($models),
            'seconds' => round(microtime(true) - $start, 2),
        ]);
    }

    public function failed(\Throwable $e): void
    {
        Log::error('DLV FIFO recompute failed', [
            'date' => $this->date,
            'models' => array_values(array_unique($this->models)),
            'message' => $e->getMessage(),
        ]);
    }
}
