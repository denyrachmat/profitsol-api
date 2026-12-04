<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('sqlsrv_kanban')->create('tkt_ticket_seq', function (Blueprint $table) {
            $table->id();
            $table->integer('tktseq_year')->unique();
            $table->unsignedBigInteger('tktseq_last')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::connection('sqlsrv_kanban')->dropIfExists('tkt_ticket_seq');
    }
};
