<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('sqlsrv_kanban')->create('kb_label_mstr', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('kbp_id');
            $table->string('kbl_name', 60);
            $table->string('kbl_color', 20)->nullable();
            $table->string('created_by', 100)->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['kbp_id', 'kbl_name']);
            $table->foreign('kbp_id')->references('id')->on('kb_project_mstr');
        });
    }

    public function down(): void
    {
        Schema::connection('sqlsrv_kanban')->dropIfExists('kb_label_mstr');
    }
};
