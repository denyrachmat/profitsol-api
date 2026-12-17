<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Throwable;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('portal_rpa_cmd_det')) {
            return;
        }

        if (!Schema::hasColumn('portal_rpa_cmd_det', 'prcd_parentsid')) {
            Schema::table('portal_rpa_cmd_det', function (Blueprint $table) {
                $table->unsignedBigInteger('prcd_parentsid')->nullable()->index();
            });
        }

        // The controller/model treat prcd_prpdid as the RPA master id, but the
        // original migration pointed it at portal_rpa_param_det. Fix the FK.
        try {
            Schema::table('portal_rpa_cmd_det', function (Blueprint $table) {
                $table->dropForeign(['prcd_prpdid']);
            });
        } catch (Throwable $e) {
            // Constraint may already be absent or named differently.
        }

        try {
            Schema::table('portal_rpa_cmd_det', function (Blueprint $table) {
                $table->foreign('prcd_prpdid')->references('id')->on('portal_rpa_mstr')->cascadeOnDelete();
            });
        } catch (Throwable $e) {
            // Constraint may already exist.
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('portal_rpa_cmd_det')) {
            return;
        }

        try {
            Schema::table('portal_rpa_cmd_det', function (Blueprint $table) {
                $table->dropForeign(['prcd_prpdid']);
            });
        } catch (Throwable $e) {
        }

        try {
            Schema::table('portal_rpa_cmd_det', function (Blueprint $table) {
                $table->foreign('prcd_prpdid')->references('id')->on('portal_rpa_param_det')->cascadeOnDelete();
            });
        } catch (Throwable $e) {
        }

        if (Schema::hasColumn('portal_rpa_cmd_det', 'prcd_parentsid')) {
            Schema::table('portal_rpa_cmd_det', function (Blueprint $table) {
                $table->dropColumn('prcd_parentsid');
            });
        }
    }
};
