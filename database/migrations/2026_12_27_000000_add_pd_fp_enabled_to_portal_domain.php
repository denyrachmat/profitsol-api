<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Frontpage status per domain. New installs start OFF (column default 0);
 * existing domains are backfilled ON so nothing that already serves the
 * frontpage at "/" changes behaviour.
 */
return new class extends Migration
{
    public function up()
    {
        if (!Schema::hasTable('portal_domain')) {
            return;
        }

        if (!Schema::hasColumn('portal_domain', 'pd_fp_enabled')) {
            Schema::table('portal_domain', function (Blueprint $table) {
                $table->tinyInteger('pd_fp_enabled')->default(0)->after('pd_is_cms');
            });

            DB::table('portal_domain')->update(['pd_fp_enabled' => 1]);
        }
    }

    public function down()
    {
        if (Schema::hasTable('portal_domain') && Schema::hasColumn('portal_domain', 'pd_fp_enabled')) {
            Schema::table('portal_domain', function (Blueprint $table) {
                $table->dropColumn('pd_fp_enabled');
            });
        }
    }
};
