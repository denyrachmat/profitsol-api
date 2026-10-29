<?php

namespace App\Jobs\PORTAL;

use App\Models\User;
use App\Notifications\PORTAL\PortalEmailNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Notification;

/**
 * Queue the portal email/web-push notification for a list of usernames.
 *
 * Kept as a job (instead of sending inline) so a slow/again-failing SMTP relay
 * never blocks the request that triggered it (e.g. posting a comment).
 */
class SendPortalNotificationQueue implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $usernames, $title, $message, $link;

    public function __construct(array $usernames, $title, $message, $link)
    {
        $this->usernames = array_values(array_unique(array_filter($usernames)));
        $this->title = $title;
        $this->message = $message;
        $this->link = $link;
    }

    public function handle(): void
    {
        if (empty($this->usernames)) {
            return;
        }

        $users = User::whereIn('username', $this->usernames)->get();

        if ($users->isEmpty()) {
            logger()->warning('SendPortalNotificationQueue: no matching users', [
                'usernames' => $this->usernames,
                'title' => $this->title,
            ]);

            return;
        }

        Notification::send($users, new PortalEmailNotification(
            $this->title,
            $this->message,
            config('app.name'),
            $this->link,
            null,
            ['email', 'webpush']
        ));

        logger()->info('SendPortalNotificationQueue sent', [
            'to' => $this->usernames,
            'title' => $this->title,
        ]);
    }
}
