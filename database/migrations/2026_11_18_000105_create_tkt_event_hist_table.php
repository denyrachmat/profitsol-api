<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('sqlsrv_kanban')->create('tkt_event_hist', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tktt_id');
            $table->string('tkte_actor', 100);
            $table->string('tkte_action', 60);
            $table->text('tkte_before')->nullable();
            $table->text('tkte_after')->nullable();
            $table->text('tkte_meta')->nullable();
            $table->timestamps();

            $table->index(['tktt_id', 'created_at']);
            $table->foreign('tktt_id')->references('id')->on('tkt_ticket_mstr');
        });
    }

    public function down(): void
    {
        Schema::connection('sqlsrv_kanban')->dropIfExists('tkt_event_hist');
    }
};
