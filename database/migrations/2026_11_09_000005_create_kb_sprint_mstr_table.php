<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('sqlsrv_kanban')->create('kb_sprint_mstr', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('kbp_id');
            $table->string('kbspr_name', 100);
            $table->text('kbspr_goal')->nullable();
            $table->dateTime('kbspr_start_date')->nullable();
            $table->dateTime('kbspr_end_date')->nullable();
            $table->string('kbspr_status', 20)->default('planned');
            $table->integer('kbspr_capacity')->nullable();
            $table->string('created_by', 100)->nullable();
            $table->string('updated_by', 100)->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['kbp_id', 'kbspr_status']);
            $table->foreign('kbp_id')->references('id')->on('kb_project_mstr');
        });
    }

    public function down(): void
    {
        Schema::connection('sqlsrv_kanban')->dropIfExists('kb_sprint_mstr');
    }
};
