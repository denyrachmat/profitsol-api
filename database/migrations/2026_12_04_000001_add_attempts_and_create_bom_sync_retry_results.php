<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Records items that failed at least once but succeeded after a queue
     * re-submit, and how many attempts a final failure took, so the single
     * per-run notification can report the re-submit result.
     */
    public function up(): void
    {
        if (Schema::hasTable('bom_sync_failed_items') && !Schema::hasColumn('bom_sync_failed_items', 'attempts')) {
            Schema::table('bom_sync_failed_items', function (Blueprint $table) {
                $table->integer('attempts')->nullable();
            });
        }

        if (!Schema::hasTable('bom_sync_retry_results')) {
            Schema::create('bom_sync_retry_results', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('batch_id', 64)->index();
                $table->string('model_code', 50)->nullable();
                $table->string('model_desc', 255)->nullable();
                $table->string('part_code', 50)->nullable();
                $table->string('revision', 20)->nullable();
                $table->integer('attempts')->default(0);
                $table->string('message', 1000)->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('bom_sync_retry_results')) {
            Schema::dropIfExists('bom_sync_retry_results');
        }

        if (Schema::hasTable('bom_sync_failed_items') && Schema::hasColumn('bom_sync_failed_items', 'attempts')) {
            Schema::table('bom_sync_failed_items', function (Blueprint $table) {
                $table->dropColumn('attempts');
            });
        }
    }
};
