<?php

namespace App\Jobs\DMS;

use App\Http\Controllers\API\DMS\DocumentController;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Queue\Middleware\WithoutOverlapping;

/**
 * Warm the thumbnail cache for an uploaded image so the first folder view
 * doesn't have to convert every photo on the request path.
 */
class GenerateDocumentThumbnail implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $timeout = 120;
    public $tries = 2;

    protected $docId;
    protected $width;

    public function __construct($docId, $width = 320)
    {
        $this->docId = $docId;
        $this->width = max(80, min(640, (int) $width));
        $this->onQueue(config('dms.thumbnail_queue', 'thumbnails'));
    }

    public function middleware()
    {
        return [
            (new WithoutOverlapping('dms-thumb-' . $this->docId))->dontRelease(),
        ];
    }

    public function handle(): void
    {
        // The heavy lifting lives on the controller so it reuses the DMS trait
        // helpers (disk resolution, paths) exactly like the thumb route.
        app(DocumentController::class)->thumbnailPath($this->docId, $this->width);
    }
}
