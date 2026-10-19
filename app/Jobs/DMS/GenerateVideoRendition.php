<?php

namespace App\Jobs\DMS;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use App\Http\Controllers\API\DMS\DocumentController;

class GenerateVideoRendition implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Re-encoding a large video can take a few minutes; give it room and do not
     * retry (a retry would just burn the queue on the same broken input).
     */
    public $timeout = 3600;
    public $tries = 1;

    protected $docId;
    protected $label;
    protected $height;

    public function __construct($docId, $label, $height)
    {
        $this->docId = $docId;
        $this->label = $label;
        $this->height = (int) $height;
    }

    public function handle(): void
    {
        // The heavy lifting lives on the controller so it can reuse the DMS
        // trait helpers (disk resolution, paths) exactly like the stream route.
        app(DocumentController::class)->generateVideoRendition(
            $this->docId,
            $this->label,
            $this->height
        );
    }
}
