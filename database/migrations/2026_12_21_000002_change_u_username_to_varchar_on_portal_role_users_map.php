<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * portal_role_users_map.u_username was created as integer but usernames are
     * strings (users.username). Widen it to varchar so role maps can be stored.
     */
    public function up(): void
    {
        // Schema::getColumnType() returns the raw SQL type name on MySQL
        // ('varchar', 'int', ...), not the Laravel type ('string', 'integer').
        if (in_array(strtolower((string) Schema::getColumnType('portal_role_users_map', 'u_username')), ['string', 'varchar', 'char'], true)) {
            return;
        }

        Schema::table('portal_role_users_map', function (Blueprint $table) {
            $table->string('u_username', 255)->change();
        });
    }

    /**
     * Narrowing back to int is only possible while no non-numeric username is
     * stored; refuse loudly instead of letting MySQL truncate silently.
     */
    public function down(): void
    {
        if (in_array(strtolower((string) Schema::getColumnType('portal_role_users_map', 'u_username')), ['int', 'integer', 'bigint', 'smallint', 'tinyint', 'mediumint'], true)) {
            return;
        }

        $bad = DB::table('portal_role_users_map')
            ->whereRaw("u_username NOT REGEXP '^[0-9]+$'")
            ->count();

        if ($bad > 0) {
            throw new RuntimeException(
                "Cannot roll back: portal_role_users_map has {$bad} row(s) with a non-numeric u_username. Delete or convert them first."
            );
        }

        Schema::table('portal_role_users_map', function (Blueprint $table) {
            $table->integer('u_username')->change();
        });
    }
};
