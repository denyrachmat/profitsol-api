<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('sqlsrv_kanban')->create('tkt_priority_mstr', function (Blueprint $table) {
            $table->id();
            $table->string('tktp_code', 30)->unique();
            $table->string('tktp_name', 100);
            $table->integer('tktp_order')->default(0);
            $table->boolean('tktp_is_active')->default(true);
            $table->boolean('tktp_is_default')->default(false);
            $table->unsignedInteger('tktp_response_hours')->nullable();
            $table->unsignedInteger('tktp_resolution_hours')->nullable();
            $table->string('tktp_color', 30)->nullable();
            $table->string('created_by', 100)->nullable();
            $table->string('updated_by', 100)->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['tktp_is_active', 'tktp_order']);
        });
    }

    public function down(): void
    {
        Schema::connection('sqlsrv_kanban')->dropIfExists('tkt_priority_mstr');
    }
};
