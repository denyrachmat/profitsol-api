<?php

namespace App\Services\PROMASYS;

interface PromasysNotificationMailer
{
    public function send(
        string $recipient,
        string $subject,
        string $content,
        string $link,
        string $idempotencyBase = ''
    ): void;
}
