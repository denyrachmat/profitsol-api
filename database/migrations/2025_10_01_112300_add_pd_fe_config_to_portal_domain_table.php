<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the per-domain runtime configuration consumed by the
     * portal frontend (auth endpoints, socket server, branding...).
     */
    public function up(): void
    {
        if (Schema::hasTable('portal_domain') && !Schema::hasColumn('portal_domain', 'pd_fe_config')) {
            Schema::table('portal_domain', function (Blueprint $table) {
                $table->text('pd_fe_config')->nullable();
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasTable('portal_domain') && Schema::hasColumn('portal_domain', 'pd_fe_config')) {
            Schema::table('portal_domain', function (Blueprint $table) {
                $table->dropColumn('pd_fe_config');
            });
        }
    }
};
