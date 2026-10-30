<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Failed BOMSTX sync parts, grouped per batch so the notification email can
     * list them by model/part after all queued jobs finish.
     */
    public function up(): void
    {
        if (Schema::hasTable('bom_sync_failed_items')) {
            return;
        }

        Schema::create('bom_sync_failed_items', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('batch_id', 64)->index();
            $table->string('model_code', 50)->nullable();
            $table->string('model_desc', 255)->nullable();
            $table->string('part_code', 50)->nullable();
            $table->string('revision', 20)->nullable();
            $table->string('message', 1000)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bom_sync_failed_items');
    }
};
