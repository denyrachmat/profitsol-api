<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('sqlsrv_kanban')->create('tkt_queue_mstr', function (Blueprint $table) {
            $table->id();
            $table->string('tktq_code', 30)->unique();
            $table->string('tktq_name', 100);
            $table->string('tktq_desc', 500)->nullable();
            $table->boolean('tktq_is_active')->default(true);
            $table->string('created_by', 100)->nullable();
            $table->string('updated_by', 100)->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::connection('sqlsrv_kanban')->dropIfExists('tkt_queue_mstr');
    }
};
