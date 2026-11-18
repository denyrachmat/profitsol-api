<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('sqlsrv_kanban')->create('kb_card_link_det', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('kbc_id');
            $table->unsignedBigInteger('kbp_id');
            $table->string('kbc_link_module', 20);
            $table->string('kbc_link_ref_type', 50)->nullable();
            $table->string('kbc_link_ref_id', 100)->nullable();
            $table->string('kbc_link_ref_url', 500)->nullable();
            $table->text('kbc_link_meta')->nullable();
            $table->string('created_by', 100)->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->index('kbc_id');
            $table->index(['kbc_link_module', 'kbc_link_ref_id']);
            $table->index('kbp_id');
            $table->foreign('kbc_id')->references('id')->on('kb_card_mstr');
            $table->foreign('kbp_id')->references('id')->on('kb_project_mstr');
        });
    }

    public function down(): void
    {
        Schema::connection('sqlsrv_kanban')->dropIfExists('kb_card_link_det');
    }
};
