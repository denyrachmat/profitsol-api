<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('sqlsrv_kanban')->create('kb_comment_det', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('kbc_id');
            $table->unsignedBigInteger('kbp_id');
            $table->string('kbc_comment_author', 100);
            $table->text('kbc_comment_body');
            $table->timestamps();
            $table->softDeletes();
            $table->index(['kbc_id', 'created_at']);
            $table->index('kbp_id');
            $table->foreign('kbc_id')->references('id')->on('kb_card_mstr');
            $table->foreign('kbp_id')->references('id')->on('kb_project_mstr');
        });
    }

    public function down(): void
    {
        Schema::connection('sqlsrv_kanban')->dropIfExists('kb_comment_det');
    }
};
