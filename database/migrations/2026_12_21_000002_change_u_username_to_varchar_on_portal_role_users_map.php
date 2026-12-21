<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * portal_role_users_map.u_username was created as integer but usernames are
     * strings (users.username). Widen it to varchar so role maps can be stored.
     */
    public function up(): void
    {
        if (Schema::getColumnType('portal_role_users_map', 'u_username') === 'string') {
            return;
        }

        Schema::table('portal_role_users_map', function (Blueprint $table) {
            $table->string('u_username', 255)->change();
        });
    }

    public function down(): void
    {
        if (Schema::getColumnType('portal_role_users_map', 'u_username') === 'integer') {
            return;
        }

        Schema::table('portal_role_users_map', function (Blueprint $table) {
            $table->integer('u_username')->change();
        });
    }
};
