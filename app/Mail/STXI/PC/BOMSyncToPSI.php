<?php

namespace App\Mail\STXI\PC;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class BOMSyncToPSI extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * Create a new message instance.
     */
    public $data;
    public $failed;
    public $retries;
    public function __construct($data, $failed = [], $retries = [])
    {
        $this->data = $data;
        $this->failed = $failed;
        $this->retries = $retries;
    }

    /**
     * Get the message envelope.
     */
    public function envelope(): Envelope
    {
        return new Envelope(
            subject: empty($this->failed)
                ? "STX-I Server Notification - BOM STX-I Updated"
                : "STX-I Server Notification - BOM STX-I Sync Failed",
        );
    }

    /**
     * Get the message content definition.
     */
    public function content(): Content
    {
        return new Content(
            view: 'STXI.PC.bomSyncPSI',
            with: ['data' => $this->data, 'failed' => $this->failed, 'retries' => $this->retries]
        );
    }

    /**
     * Get the attachments for the message.
     *
     * @return array<int, \Illuminate\Mail\Mailables\Attachment>
     */
    public function attachments(): array
    {
        return [];
    }
}
