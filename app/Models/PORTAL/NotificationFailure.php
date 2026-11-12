<?php

namespace App\Models\PORTAL;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class NotificationFailure extends Model
{
    protected $connection = 'sqlsrv';

    protected $table = 'notification_failures';

    protected $fillable = [
        'idempotency_base',
        'recipient',
        'job_uuid',
        'payload',
        'error',
        'failed_at',
        'resubmitted_at',
    ];

    protected $casts = [
        'payload' => 'array',
        'failed_at' => 'datetime',
        'resubmitted_at' => 'datetime',
    ];

    /**
     * Emails of users holding a role whose name contains "admin" — the same
     * rule used by the portal.admin middleware.
     *
     * @return array<int, string>
     */
    public static function adminEmails(): array
    {
        $usernames = PortalRoleUserMap::query()
            ->whereHas('role', function ($query) {
                $query->whereRaw('LOWER(rm_role_name) LIKE ?', ['%admin%']);
            })
            ->pluck('u_username');

        return User::query()
            ->whereIn('username', $usernames)
            ->whereNotNull('email')
            ->where('email', '<>', '')
            ->pluck('email')
            ->unique()
            ->values()
            ->all();
    }
}
