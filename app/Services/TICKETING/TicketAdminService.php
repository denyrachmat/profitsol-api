<?php

namespace App\Services\TICKETING;

use App\Models\TICKETING\TicketAdmin;

class TicketAdminService
{
    public function isAdmin(string $username): bool
    {
        $username = trim($username);

        if ($username === '') {
            return false;
        }

        if (in_array($username, $this->envAdmins(), true)) {
            return true;
        }

        return TicketAdmin::where('username', $username)->exists();
    }

    public function list(): array
    {
        return [
            'env' => $this->envAdmins(),
            'db' => TicketAdmin::orderBy('username')
                ->get()
                ->map(fn (TicketAdmin $admin) => [
                    'id' => (int) $admin->id,
                    'username' => $admin->username,
                    'created_at' => $admin->created_at,
                ])->values(),
        ];
    }

    public function add(string $username, string $actor): TicketAdmin
    {
        $username = trim($username);

        if ($username === '') {
            abort(422, 'Username is required.');
        }

        if (in_array($username, $this->envAdmins(), true)) {
            abort(422, 'User is already a bootstrap Ticketing admin.');
        }

        if (TicketAdmin::where('username', $username)->exists()) {
            abort(422, 'User is already a Ticketing admin.');
        }

        return TicketAdmin::create([
            'username' => $username,
            'created_by' => $actor,
            'updated_by' => $actor,
        ]);
    }

    public function remove(string $username): void
    {
        $username = trim($username);

        if (in_array($username, $this->envAdmins(), true)) {
            abort(422, 'Bootstrap admins must be removed from TICKETING_ADMIN_USERNAMES.');
        }

        $admin = TicketAdmin::where('username', $username)->first();

        if (!$admin) {
            abort(404, 'Ticketing admin not found.');
        }

        $admin->delete();
    }

    public function envAdmins(): array
    {
        return array_values(array_unique(array_filter(array_map(
            'trim',
            config('ticketing.admin_usernames', [])
        ))));
    }
}
