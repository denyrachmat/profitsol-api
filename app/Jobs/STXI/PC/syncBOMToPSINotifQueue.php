<?php

namespace App\Jobs\STXI\PC;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Mail;

use App\Mail\STXI\PC\BOMSyncToPSI;
class syncBOMToPSINotifQueue implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $tries = 3;
    public $backoff = [30, 60];
    public $timeout = 120;

    /**
     * Create a new job instance.
     */
    public $data, $to, $cc, $failed, $retries;
    public function __construct($data, $to, $cc, $failed = [], $retries = [])
    {
        $this->data = $data;
        $this->to = $to;
        $this->cc = $cc;
        $this->failed = $failed;
        $this->retries = $retries;
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        Mail::to($this->to)
            ->cc($this->cc)
            ->send(new BOMSyncToPSI($this->data, $this->failed, $this->retries));
    }
}
