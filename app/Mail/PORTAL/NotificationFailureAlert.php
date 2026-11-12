<?php

namespace App\Mail\PORTAL;

use App\Models\PORTAL\NotificationFailure;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class NotificationFailureAlert extends Mailable
{
    use Queueable, SerializesModels;

    public NotificationFailure $failure;

    public string $resubmitUrl;

    public function __construct(NotificationFailure $failure, string $resubmitUrl)
    {
        $this->failure = $failure;
        $this->resubmitUrl = $resubmitUrl;
    }

    public function build()
    {
        $title = data_get($this->failure->payload, 'title', 'notification');

        return $this->subject('Notification delivery failed - ' . $title)
            ->view('PORTAL.notificationFailureAlert');
    }
}
