<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('sqlsrv_kanban')->create('kb_stage_mstr', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('kbp_id');
            $table->string('kbs_code', 30);
            $table->string('kbs_name', 100);
            $table->string('kbs_color', 20)->nullable();
            $table->integer('kbs_order')->default(0);
            $table->string('kbs_type', 20)->default('todo');
            $table->integer('kbs_wip_limit')->nullable();
            $table->boolean('kbs_is_active')->default(true);
            $table->string('created_by', 100)->nullable();
            $table->string('updated_by', 100)->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['kbp_id', 'kbs_code']);
            $table->index(['kbp_id', 'kbs_order']);
            $table->foreign('kbp_id')->references('id')->on('kb_project_mstr');
        });
    }

    public function down(): void
    {
        Schema::connection('sqlsrv_kanban')->dropIfExists('kb_stage_mstr');
    }
};
