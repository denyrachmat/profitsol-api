<?php

namespace App\Jobs\PORTAl;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class notifSentQueue implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    // Bounded retries: idempotency markers make retries safe (they skip
    // channels that were already delivered).
    public $tries = 3;
    public $backoff = [10, 30, 60];
    public $timeout = 60;

    protected $from;
    protected $to;
    protected $title;
    protected $message;
    protected $link;
    protected $icon;
    protected $hashIdLocation;
    protected $startDate;
    protected $endDate;
    protected $type;
    protected $loc;
    protected $graph;
    protected $preview;
    protected $idempotencyBase;

    /**
     * Create a new job instance.
     */
    public function __construct($from, $to, $title, $message, $startDate, $endDate, $type, $loc, $link = '', $icon = '', $hashIdLocation = '', $graph = null, $preview = '', $idempotencyBase = '')
    {
        $this->from = $from;
        $this->to = $to;
        $this->title = $title;
        $this->message = $message;
        $this->startDate = $startDate;
        $this->endDate = $endDate;
        $this->type = $type;
        $this->loc = $loc;
        $this->link = $link;
        $this->icon = $icon;
        $this->hashIdLocation = $hashIdLocation;
        $this->graph = $graph;
        $this->preview = $preview;
        // Persisted in the job payload, so retries reuse the same identity.
        $this->idempotencyBase = $idempotencyBase !== ''
            ? $idempotencyBase
            : (string) Str::uuid();
    }

    /**
     * Prevent the same recipient being processed concurrently (e.g. when a
     * slow attempt is re-popped after retry_after).
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping(
                'notif:' . $this->idempotencyBase . ':' . strtolower((string) $this->to)
            ))->releaseAfter(10)->expireAfter(180),
        ];
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        $notifController = app(\App\Http\Controllers\API\PORTAL\NotifController::class);
        $notifController->store(new Request([
            'pnm_from_users' => $this->from,
            'pnm_to_users' => $this->to,
            'pnm_title' => $this->title,
            'pnm_message' => $this->message,
            'pnm_link' => $this->link,
            'pnm_icon' => $this->icon,
            'pnm_hash_id_location' => $this->hashIdLocation,
            'pnm_start_date' => $this->startDate,
            'pnm_end_date' => $this->endDate,
            'pnm_notif_loc' => $this->loc,
            'pnm_type' => $this->type,
            'graph' => $this->graph,
            'pnm_preview' => $this->preview,
            '_idempotency_base' => $this->idempotencyBase,
        ]));
    }
}
