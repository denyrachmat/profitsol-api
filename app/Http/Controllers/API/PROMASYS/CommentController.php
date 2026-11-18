<?php

namespace App\Http\Controllers\API\PROMASYS;

use App\Http\Controllers\API\PORTAL\BaseController;
use App\Http\Requests\PROMASYS\StoreCommentRequest;
use App\Models\PROMASYS\KbCard;
use App\Models\PROMASYS\KbComment;
use App\Services\PROMASYS\KbActorResolver;
use App\Services\PROMASYS\KbCommentService;
use App\Services\PROMASYS\KbPermissionService;
use Illuminate\Http\Request;

class CommentController extends BaseController
{
    public function __construct(
        protected KbPermissionService $permissions,
        protected KbCommentService $comments,
        protected KbActorResolver $actors
    ) {
    }

    public function index(Request $request, KbCard $card)
    {
        $actor = $this->actor($request);

        if (!$this->permissions->can($card->kbp_id, $actor, KbPermissionService::ABILITY_VIEW)) {
            return $this->handleError('Forbidden.', [], 403);
        }

        $comments = $this->comments->listComments($card);

        return $this->handleResponse(
            $comments->map(fn (KbComment $comment) => $this->commentPayload($comment))->values(),
            'Data Found !'
        );
    }

    public function store(StoreCommentRequest $request, KbCard $card)
    {
        $actor = $this->actor($request);

        if (!$this->permissions->can($card->kbp_id, $actor, KbPermissionService::ABILITY_COMMENT)) {
            return $this->handleError('Forbidden.', [], 403);
        }

        $comment = $this->comments->addComment($card, $actor, (string) $request->input('body'));

        return $this->handleResponse($this->commentPayload($comment), 'Comment added.');
    }

    protected function actor(Request $request): string
    {
        return $this->actors->fromRequest($request)['username'];
    }

    protected function commentPayload(KbComment $comment): array
    {
        return [
            'id' => (int) $comment->id,
            'card_id' => (int) $comment->kbc_id,
            'author' => $comment->kbc_comment_author,
            'body' => $comment->kbc_comment_body,
            'created_at' => $comment->created_at,
            'updated_at' => $comment->updated_at,
        ];
    }
}
