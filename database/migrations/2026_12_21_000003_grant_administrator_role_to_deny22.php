<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Backfill the portal Administrator role for the existing user `deny22`.
     *
     * InstallController::execute only assigns the role to a user it creates
     * itself (first install), so users created before that code existed have no
     * portal_role_mstr / portal_role_users_map rows and fail portal.admin.
     * Idempotent: re-running leaves the rows untouched.
     */
    public function up(): void
    {
        $username = 'deny22';

        if (! DB::table('users')->where('username', $username)->exists()) {
            return;
        }

        $roleId = DB::table('portal_role_mstr')
            ->where('u_username', $username)
            ->where('rm_role_name', 'Administrator')
            ->value('id');

        if ($roleId === null) {
            $roleId = DB::table('portal_role_mstr')->insertGetId([
                'u_username' => $username,
                'rm_role_name' => 'Administrator',
                'rm_role_desc' => 'Portal administrator',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $mapped = DB::table('portal_role_users_map')
            ->where('u_username', $username)
            ->where('rm_role_id', $roleId)
            ->exists();

        if (! $mapped) {
            DB::table('portal_role_users_map')->insert([
                'u_username' => $username,
                'rm_role_id' => $roleId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    /**
     * Only remove the rows this migration owns; other roles stay intact.
     */
    public function down(): void
    {
        $username = 'deny22';

        $roleIds = DB::table('portal_role_mstr')
            ->where('u_username', $username)
            ->where('rm_role_name', 'Administrator')
            ->pluck('id');

        if ($roleIds->isNotEmpty()) {
            DB::table('portal_role_users_map')
                ->where('u_username', $username)
                ->whereIn('rm_role_id', $roleIds)
                ->delete();
            DB::table('portal_role_mstr')->whereIn('id', $roleIds)->delete();
        }
    }
};
