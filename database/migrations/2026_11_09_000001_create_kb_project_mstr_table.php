<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('sqlsrv_kanban')->create('kb_project_mstr', function (Blueprint $table) {
            $table->id();
            $table->string('kbp_code', 20)->unique();
            $table->string('kbp_name', 150);
            $table->text('kbp_desc')->nullable();
            $table->string('kbp_mode', 20)->default('kanban');
            $table->string('kbp_owner', 100);
            $table->string('kbp_visibility', 20)->default('private');
            $table->boolean('kbp_is_active')->default(true);
            $table->text('kbp_settings')->nullable();
            $table->string('created_by', 100)->nullable();
            $table->string('updated_by', 100)->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->index('kbp_owner');
            $table->index('kbp_is_active');
        });
    }

    public function down(): void
    {
        Schema::connection('sqlsrv_kanban')->dropIfExists('kb_project_mstr');
    }
};
