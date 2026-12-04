<?php

namespace App\Http\Controllers\API\TICKETING;

use App\Http\Controllers\API\PORTAL\BaseController;
use App\Models\PORTAL\PortalNotif;
use Illuminate\Http\Request;

class TicketNotificationController extends BaseController
{
    public function index(Request $request)
    {
        $query = $this->query((string) $request->user()->username);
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
                'action_url' => $this->normalizeActionUrl($notification->pnm_action_url),
                'is_read' => (bool) $notification->pnm_is_read,
                'created_at' => $notification->created_at,
            ])->values(),
            'unread_count' => (int) (clone $query)->where('pnm_is_read', 0)->count(),
        ], 'Data Found !');
    }

    public function markRead(Request $request, int $notification)
    {
        $updated = $this->query((string) $request->user()->username)
            ->where('id', $notification)
            ->update(['pnm_is_read' => 1]);

        if ($updated === 0) {
            return $this->handleError('Notification not found.', [], 404);
        }

        return $this->handleResponse([], 'Notification read.');
    }

    public function markAllRead(Request $request)
    {
        $updated = $this->query((string) $request->user()->username)
            ->where('pnm_is_read', 0)
            ->update(['pnm_is_read' => 1]);

        return $this->handleResponse(['updated' => $updated], 'Notifications read.');
    }

    protected function query(string $actor)
    {
        return PortalNotif::where('pnm_to_users', $actor)
            ->where('pnm_notif_loc', 'portal')
            ->where(function ($query) {
                $query->where('pnm_action_url', 'like', 'Ticketing/%')
                    ->orWhere('pnm_action_url', 'like', 'ticketing%');
            });
    }

    protected function normalizeActionUrl(?string $actionUrl): string
    {
        $actionUrl = trim((string) $actionUrl);

        if ($actionUrl === 'ticketing' || str_starts_with($actionUrl, 'ticketing?')) {
            return 'Ticketing/indexTicketing' . substr($actionUrl, strlen('ticketing'));
        }

        return $actionUrl;
    }
}
