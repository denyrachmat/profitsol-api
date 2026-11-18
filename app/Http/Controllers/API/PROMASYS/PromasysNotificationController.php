<?php

namespace App\Http\Controllers\API\PROMASYS;

use App\Http\Controllers\API\PORTAL\BaseController;
use App\Models\PORTAL\PortalNotif;
use App\Services\PROMASYS\KbActorResolver;
use App\Services\PROMASYS\KbPermissionService;
use Illuminate\Http\Request;

class PromasysNotificationController extends BaseController
{
    public function __construct(
        protected KbPermissionService $permissions,
        protected KbActorResolver $actors
    ) {
    }

    public function index(Request $request)
    {
        $actor = $this->actor($request);

        if (!$this->permissions->portalHasAppAccess($actor)) {
            return $this->handleError('Forbidden.', [], 403);
        }

        $query = $this->query($actor);
        $notifications = (clone $query)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(100)
            ->get();

        return $this->handleResponse([
            'notifications' => $notifications->map(fn (PortalNotif $notification) => [
                'id' => (int) $notification->id,
                'title' => $notification->pnm_title,
                'content' => $notification->pnm_content,
                'action_url' => $notification->pnm_action_url,
                'is_read' => (bool) $notification->pnm_is_read,
                'created_at' => $notification->created_at,
            ])->values(),
            'unread_count' => (int) (clone $query)->where('pnm_is_read', 0)->count(),
        ], 'Data Found !');
    }

    public function markRead(Request $request, int $notification)
    {
        $actor = $this->actor($request);

        if (!$this->permissions->portalHasAppAccess($actor)) {
            return $this->handleError('Forbidden.', [], 403);
        }

        $updated = $this->query($actor)
            ->where('id', $notification)
            ->update(['pnm_is_read' => 1]);

        if ($updated === 0) {
            return $this->handleError('Notification not found.', [], 404);
        }

        return $this->handleResponse([], 'Notification read.');
    }

    public function markAllRead(Request $request)
    {
        $actor = $this->actor($request);

        if (!$this->permissions->portalHasAppAccess($actor)) {
            return $this->handleError('Forbidden.', [], 403);
        }

        $updated = $this->query($actor)
            ->where('pnm_is_read', 0)
            ->update(['pnm_is_read' => 1]);

        return $this->handleResponse(['updated' => $updated], 'Notifications read.');
    }

    protected function query(string $actor)
    {
        return PortalNotif::where('pnm_to_users', $actor)
            ->where('pnm_notif_loc', 'portal')
            ->where('pnm_action_url', 'like', 'Promasys/%');
    }

    protected function actor(Request $request): string
    {
        return $this->actors->fromRequest($request)['username'];
    }
}
