<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('sqlsrv_cms')->create('cms_form_submission_artifacts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('submission_id')->constrained('cms_form_submissions')->onDelete('cascade');
            $table->string('action_key', 100);
            $table->string('format', 10)->default('xlsx');
            $table->string('status', 20)->default('pending');
            $table->string('file_name', 255)->nullable();
            $table->string('file_path', 1000)->nullable();
            $table->integer('item_count')->default(0);
            $table->string('error', 1000)->nullable();
            $table->timestamps();

            $table->unique(['submission_id', 'action_key']);
            $table->index(['status']);
        });
    }

    public function down(): void
    {
        Schema::connection('sqlsrv_cms')->dropIfExists('cms_form_submission_artifacts');
    }
};
