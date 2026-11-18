<?php

namespace App\Http\Controllers\API\PROMASYS;

use App\Http\Controllers\API\PORTAL\BaseController;
use App\Http\Requests\PROMASYS\CardActivityRequest;
use App\Models\PROMASYS\KbActivity;
use App\Models\PROMASYS\KbCard;
use App\Services\PROMASYS\KbActorResolver;
use App\Services\PROMASYS\KbPermissionService;

class ActivityController extends BaseController
{
    public function __construct(
        protected KbPermissionService $permissions,
        protected KbActorResolver $actors
    ) {
    }

    public function index(CardActivityRequest $request, KbCard $card)
    {
        $actor = $this->actors->fromRequest($request)['username'];

        if (!$this->permissions->can($card->kbp_id, $actor, KbPermissionService::ABILITY_VIEW)) {
            return $this->handleError('Forbidden.', [], 403);
        }

        $perPage = (int) $request->input('per_page', 20);
        $perPage = $perPage < 1 ? 20 : min($perPage, 100);
        $page = max(1, (int) $request->input('page', 1));

        $items = KbActivity::where('kbc_id', $card->id)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage, ['*'], 'page', $page);

        $data = $items->getCollection()->map(fn (KbActivity $activity) => [
            'id' => (int) $activity->id,
            'action' => $activity->kba_action,
            'actor' => [
                'username' => $activity->kba_actor_username,
                'type' => $activity->kba_actor_type,
            ],
            'field' => $activity->kba_field,
            'before' => $activity->kba_before,
            'after' => $activity->kba_after,
            'meta' => $activity->kba_meta,
            'created_at' => $activity->created_at,
        ])->values();

        return $this->handleResponse([
            'data' => $data,
            'pagination' => [
                'current_page' => $items->currentPage(),
                'last_page' => $items->lastPage(),
                'per_page' => $items->perPage(),
                'total' => $items->total(),
                'from' => $items->firstItem(),
                'to' => $items->lastItem(),
            ],
        ], 'Data Found !');
    }
}
