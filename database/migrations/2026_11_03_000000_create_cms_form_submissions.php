<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('sqlsrv_cms')->create('cms_form_submissions', function (Blueprint $table) {
            $table->id();
            $table->char('submission_key', 26)->unique();
            $table->char('submission_identity_key', 64)->unique();
            $table->integer('cfm_id');
            $table->integer('cfaud_batch');
            $table->string('username', 255)->nullable();
            $table->string('user_id', 255)->nullable();
            $table->string('status', 20)->default('pending');
            $table->string('submit_mode', 20)->default('queue');
            $table->integer('total_items')->default(0);
            $table->integer('completed_items')->default(0);
            $table->integer('failed_items')->default(0);
            $table->timestamp('started_at', 3)->nullable();
            $table->timestamp('completed_at', 3)->nullable();
            $table->string('last_error', 1000)->nullable();
            $table->timestamps();

            $table->index(['cfm_id', 'cfaud_batch']);
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::connection('sqlsrv_cms')->dropIfExists('cms_form_submissions');
    }
};
