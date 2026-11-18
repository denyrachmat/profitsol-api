<?php

namespace App\Services\PROMASYS;

use App\Models\User;
use App\Notifications\PORTAL\PortalEmailNotification;
use Illuminate\Support\Facades\Log;

class PortalPromasysNotificationMailer implements PromasysNotificationMailer
{
    public function send(
        string $recipient,
        string $subject,
        string $content,
        string $link,
        string $idempotencyBase = ''
    ): void {
        $user = User::where('username', $recipient)->with('det')->first();

        if (!$user || empty($user->email)) {
            return;
        }

        try {
            $user->notify(new PortalEmailNotification(
                $subject,
                $content,
                'STX-I Intranet Notification',
                $this->mailLink($link),
                $user,
                ['email', 'webpush']
            ));
        } catch (\Throwable $e) {
            Log::error('Promasys notification email failed', [
                'recipient' => $recipient,
                'subject' => $subject,
                'idempotency_base' => $idempotencyBase,
                'error' => $e->getMessage(),
            ]);
        }
    }

    protected function mailLink(string $link): string
    {
        if (str_starts_with($link, 'http://') || str_starts_with($link, 'https://')) {
            return $link;
        }

        $base = rtrim((string) config('app.fe_url'), '/');

        return $base . '/#/' . ltrim($link, '/');
    }
}
