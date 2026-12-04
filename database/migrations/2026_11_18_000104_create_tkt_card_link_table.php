<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('sqlsrv_kanban')->create('tkt_card_link', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tktt_id')->unique();
            $table->unsignedBigInteger('kbc_id')->unique();
            $table->unsignedBigInteger('kbp_id');
            $table->string('tktcl_link_type', 30)->default('created_from_ticket');
            $table->string('created_by', 100)->nullable();
            $table->timestamps();

            $table->foreign('tktt_id')->references('id')->on('tkt_ticket_mstr');
            $table->foreign('kbc_id')->references('id')->on('kb_card_mstr');
            $table->foreign('kbp_id')->references('id')->on('kb_project_mstr');
        });
    }

    public function down(): void
    {
        Schema::connection('sqlsrv_kanban')->dropIfExists('tkt_card_link');
    }
};
