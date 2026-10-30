<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Tracks a BOM sync run so the notification email is sent only after the
     * last queued item job finishes. The run id is also used as the grouping
     * key in bom_sync_failed_items (batch_id column).
     */
    public function up(): void
    {
        if (Schema::hasTable('bom_sync_runs')) {
            return;
        }

        Schema::create('bom_sync_runs', function (Blueprint $table) {
            $table->string('id', 64)->primary();
            $table->integer('total_jobs');
            $table->integer('pending_jobs');
            $table->longText('payload')->nullable();
            $table->longText('mail_to')->nullable();
            $table->longText('mail_cc')->nullable();
            $table->longText('prep_failed')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bom_sync_runs');
    }
};
