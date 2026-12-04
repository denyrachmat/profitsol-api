<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('sqlsrv_kanban')->create('tkt_message_det', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tktt_id');
            $table->string('tktm_author', 100);
            $table->string('tktm_author_type', 20)->default('agent');
            $table->string('tktm_visibility', 20)->default('public');
            $table->string('tktm_channel', 20)->default('web');
            $table->text('tktm_body');
            $table->string('tktm_external_message_id', 255)->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['tktt_id', 'created_at']);
            $table->foreign('tktt_id')->references('id')->on('tkt_ticket_mstr');
        });
    }

    public function down(): void
    {
        Schema::connection('sqlsrv_kanban')->dropIfExists('tkt_message_det');
    }
};
