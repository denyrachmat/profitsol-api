<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('sqlsrv_kanban')->create('kb_card_label_map', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('kbc_id');
            $table->unsignedBigInteger('kbl_id');
            $table->string('created_by', 100)->nullable();
            $table->timestamps();
            $table->unique(['kbc_id', 'kbl_id']);
            $table->index('kbl_id');
            $table->foreign('kbc_id')->references('id')->on('kb_card_mstr');
            $table->foreign('kbl_id')->references('id')->on('kb_label_mstr');
        });
    }

    public function down(): void
    {
        Schema::connection('sqlsrv_kanban')->dropIfExists('kb_card_label_map');
    }
};
