<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Tracks the hash of the last fully successful BOM sync so repeated runs
     * with unchanged source data can be skipped (and not resend the email),
     * plus the per-run hash used to record that success.
     */
    public function up(): void
    {
        if (Schema::hasTable('bom_sync_runs') && !Schema::hasColumn('bom_sync_runs', 'payload_hash')) {
            Schema::table('bom_sync_runs', function (Blueprint $table) {
                $table->string('payload_hash', 64)->nullable();
            });
        }

        if (!Schema::hasTable('bom_sync_state')) {
            Schema::create('bom_sync_state', function (Blueprint $table) {
                $table->string('id', 64)->primary();
                $table->string('last_hash', 64)->nullable();
                $table->timestamp('last_success_at')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('bom_sync_state')) {
            Schema::dropIfExists('bom_sync_state');
        }

        if (Schema::hasTable('bom_sync_runs') && Schema::hasColumn('bom_sync_runs', 'payload_hash')) {
            Schema::table('bom_sync_runs', function (Blueprint $table) {
                $table->dropColumn('payload_hash');
            });
        }
    }
};
