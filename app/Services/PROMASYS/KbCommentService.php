<?php

namespace App\Services\PROMASYS;

use App\Models\PROMASYS\KbCard;
use App\Models\PROMASYS\KbComment;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class KbCommentService
{
    public function __construct(
        protected KbActivityService $activity,
        protected KbNotificationService $notifications
    ) {
    }

    public function listComments(KbCard $card): Collection
    {
        return KbComment::where('kbc_id', $card->id)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();
    }

    public function addComment(KbCard $card, string $actor, string $body): KbComment
    {
        $comment = DB::connection('sqlsrv_kanban')->transaction(function () use ($card, $actor, $body) {
            $comment = KbComment::create([
                'kbc_id' => $card->id,
                'kbp_id' => $card->kbp_id,
                'kbc_comment_author' => $actor,
                'kbc_comment_body' => trim($body),
            ]);

            $this->activity->record([
                'kbp_id' => $card->kbp_id,
                'kbc_id' => $card->id,
                'actor_username' => $actor,
                'actor_type' => KbActorResolver::TYPE_USER,
                'action' => KbActivityService::ACTION_COMMENTED,
                'meta' => [
                    'comment_id' => (int) $comment->id,
                ],
            ]);

            return $comment->refresh();
        });

        try {
            $this->notifications->notifyComment(
                $card,
                $actor,
                (int) $comment->id,
                (string) $comment->kbc_comment_body,
                [(string) $card->kbc_assignee, (string) $card->kbc_reporter]
            );
        } catch (\Throwable $e) {
            Log::error('Promasys comment notification failed', [
                'card_id' => (int) $card->id,
                'comment_id' => (int) $comment->id,
                'error' => $e->getMessage(),
            ]);
        }

        return $comment;
    }
}
