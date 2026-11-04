<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('sqlsrv_cms')->create('cms_form_submission_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('submission_id')->constrained('cms_form_submissions')->onDelete('cascade');
            $table->string('action_key', 100);
            $table->string('action_type', 20);
            $table->string('source_field', 50)->nullable();
            $table->string('iteration_mode', 10)->default('whole');
            $table->integer('item_index')->default(0);
            $table->integer('item_count')->default(1);
            $table->string('item_reference', 255)->nullable();
            $table->string('value_snapshot', 4000)->nullable();
            $table->char('value_hash', 64);
            $table->char('idempotency_key', 64)->unique();
            $table->string('status', 20)->default('pending');
            $table->integer('attempts')->default(0);
            $table->timestamp('available_at', 3)->nullable();
            $table->timestamp('locked_at', 3)->nullable();
            $table->string('locked_by', 100)->nullable();
            $table->timestamp('dispatched_at', 3)->nullable();
            $table->timestamp('started_at', 3)->nullable();
            $table->timestamp('completed_at', 3)->nullable();
            $table->text('result')->nullable();
            $table->string('last_error', 1000)->nullable();
            $table->timestamps();

            $table->index(['submission_id', 'status']);
            $table->index(['status', 'available_at']);
            $table->index(['status', 'locked_at']);
        });
    }

    public function down(): void
    {
        Schema::connection('sqlsrv_cms')->dropIfExists('cms_form_submission_items');
    }
};
