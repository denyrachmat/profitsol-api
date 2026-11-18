<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('sqlsrv_kanban')->create('kb_member_map', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('kbp_id');
            $table->string('kbm_username', 100);
            $table->string('kbm_role', 20)->default('member');
            $table->string('created_by', 100)->nullable();
            $table->string('updated_by', 100)->nullable();
            $table->timestamps();
            $table->unique(['kbp_id', 'kbm_username']);
            $table->index(['kbm_username', 'kbm_role']);
            $table->foreign('kbp_id')->references('id')->on('kb_project_mstr');
        });
    }

    public function down(): void
    {
        Schema::connection('sqlsrv_kanban')->dropIfExists('kb_member_map');
    }
};
