<?php

namespace App\Jobs\DMS;

use App\Http\Controllers\API\DMS\DocumentController;
use App\Models\DMS\DMSFolderMstr;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Queue\Middleware\WithoutOverlapping;

/**
 * Generate the missing thumbnails of every image directly inside a folder.
 *
 * Dispatching this when a folder is listed means the static thumbnails are
 * ready shortly after the first visitor opens it, so later visitors (and the
 * same visitor's next visit) never need the on-demand fallback.
 */
class WarmFolderThumbnails implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    protected const IMAGE_EXTS = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp'];

    public $timeout = 1800;
    public $tries = 1;

    protected $folderId;
    protected $width;

    public function __construct($folderId, $width = 320)
    {
        $this->folderId = (int) $folderId;
        $this->width = max(80, min(640, (int) $width));
        $this->onQueue(config('dms.thumbnail_queue', 'thumbnails'));
    }

    public function middleware()
    {
        return [
            (new WithoutOverlapping('dms-thumb-folder-' . $this->folderId))->dontRelease(),
        ];
    }

    public function handle(): void
    {
        $folder = DMSFolderMstr::find($this->folderId);
        if (!$folder) {
            return;
        }

        $controller = app(DocumentController::class);

        $docs = $folder->doc()->get(['id', 'ddm_doc_real_name', 'ddm_doc_name']);
        foreach ($docs as $doc) {
            $name = $doc->ddm_doc_real_name ?: $doc->ddm_doc_name;
            $ext = strtolower(pathinfo((string) $name, PATHINFO_EXTENSION));
            if (!in_array($ext, self::IMAGE_EXTS, true)) {
                continue;
            }

            $controller->thumbnailPath($doc->id, $this->width);
        }
    }
}
