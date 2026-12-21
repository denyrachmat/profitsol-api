<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * portal_role_app_map was recreated with the wrong shape (am_app_id int,
 * am_app_parent_id int) while the application stores app CODES
 * (e.g. FP_CONF_MENU) and filters on am_app_parent. Restore the
 * pre-reset production shape. Table is empty, so the ALTER is safe.
 */
return new class extends Migration
{
    public function up()
    {
        $columns = collect(Schema::getColumns('portal_role_app_map'))->keyBy('name');

        if ($columns->has('am_app_parent_id')) {
            Schema::table('portal_role_app_map', function (Blueprint $table) {
                $table->dropColumn('am_app_parent_id');
            });
        }

        if (!$columns->has('am_app_parent')) {
            Schema::table('portal_role_app_map', function (Blueprint $table) {
                $table->string('am_app_parent')->nullable();
            });
        }

        // am_app_id holds app codes (strings); u_username must be nullable.
        if (($columns['am_app_id']['type_name'] ?? null) !== 'varchar'
            || $columns['am_app_id']['nullable'] === false) {
            Schema::table('portal_role_app_map', function (Blueprint $table) {
                $table->string('am_app_id')->nullable()->change();
            });
        }

        if ($columns['u_username']['nullable'] === false) {
            Schema::table('portal_role_app_map', function (Blueprint $table) {
                $table->string('u_username')->nullable()->change();
            });
        }
    }

    public function down()
    {
        $columns = collect(Schema::getColumns('portal_role_app_map'))->keyBy('name');

        if (!$columns->has('am_app_parent_id')) {
            Schema::table('portal_role_app_map', function (Blueprint $table) {
                $table->integer('am_app_parent_id')->nullable();
            });
        }

        if ($columns->has('am_app_parent')) {
            Schema::table('portal_role_app_map', function (Blueprint $table) {
                $table->dropColumn('am_app_parent');
            });
        }

        Schema::table('portal_role_app_map', function (Blueprint $table) {
            $table->integer('am_app_id')->change();
            $table->string('u_username')->nullable(false)->change();
        });
    }
};
