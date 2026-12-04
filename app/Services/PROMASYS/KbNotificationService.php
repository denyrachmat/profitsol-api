<?php

namespace App\Services\PROMASYS;

use App\Models\PROMASYS\KbCard;

class KbNotificationService
{
    public function __construct(
        protected PromasysNotificationStore $store,
        protected PromasysNotificationMailer $mailer
    ) {
    }

    public function notifyAssigned(KbCard $card, string $actor, string $assignee): bool
    {
        $assignee = trim($assignee);

        if ($assignee === '' || $assignee === $actor) {
            return false;
        }

        $subject = 'Promasys: Card assigned';
        $content = $card->kbc_code . ' — ' . $card->kbc_title . "\nAssigned by: " . $actor;
        $link = $this->cardLink($card);

        $this->store->create($this->payload($actor, $assignee, $subject, $content, $link));
        $this->mailer->send(
            $assignee,
            $subject,
            $content,
            $link,
            'promasys-assigned-' . $card->id . '-' . $card->kbc_version . '-' . $assignee
        );

        return true;
    }

    public function notifyComment(
        KbCard $card,
        string $actor,
        int $commentId,
        string $body,
        array $recipients
    ): int {
        $recipients = array_values(array_unique(array_filter(
            array_map(fn ($recipient) => trim((string) $recipient), $recipients),
            fn ($recipient) => $recipient !== '' && $recipient !== $actor
        )));

        if ($recipients === []) {
            return 0;
        }

        $subject = 'Promasys: New comment on ' . $card->kbc_code;
        $preview = mb_substr(trim($body), 0, 500);
        $content = $actor . ' commented on ' . $card->kbc_code . ' — ' . $card->kbc_title
            . "\n\n" . $preview;
        $link = $this->cardLink($card);

        foreach ($recipients as $recipient) {
            $this->store->create($this->payload($actor, $recipient, $subject, $content, $link));
            $this->mailer->send(
                $recipient,
                $subject,
                $content,
                $link,
                'promasys-comment-' . $commentId . '-' . $recipient
            );
        }

        return count($recipients);
    }

    public function notifyDue(
        KbCard $card,
        string $actor,
        string $recipient,
        bool $overdue,
        string $dedupeKey
    ): bool {
        $recipient = trim($recipient);

        if ($recipient === '') {
            return false;
        }

        $dueText = $card->kbc_due_date?->toDateTimeString() ?? '-';
        $subject = $overdue
            ? 'Promasys: Card overdue - ' . $card->kbc_code
            : 'Promasys: Card due soon - ' . $card->kbc_code;
        $state = $overdue
            ? 'This card is overdue (due ' . $dueText . ').'
            : 'This card is due on ' . $dueText . '.';
        $content = $card->kbc_code . ' - ' . $card->kbc_title . "\n" . $state;
        $link = $this->cardLink($card);

        $this->store->create(
            $this->payload($actor, $recipient, $subject, $content, $link, $dedupeKey)
        );
        $this->mailer->send(
            $recipient,
            $subject,
            $content,
            $link,
            $dedupeKey
        );

        return true;
    }

    protected function payload(
        string $actor,
        string $recipient,
        string $subject,
        string $content,
        string $link,
        ?string $hashKey = null
    ): array {
        return [
            'p_u_username' => $actor,
            'pnm_to_users' => $recipient,
            'pnm_title' => $subject,
            'pnm_content' => $content,
            'pnm_action_url' => $link,
            'pnm_hash_id_location' => $hashKey,
            'pnm_start_date' => now(),
            'pnm_end_date' => null,
            'pnm_notif_loc' => 'portal',
        ];
    }

    protected function cardLink(KbCard $card): string
    {
        return 'Promasys/indexPromasys?project=' . (int) $card->kbp_id
            . '&card=' . (int) $card->id;
    }
}
