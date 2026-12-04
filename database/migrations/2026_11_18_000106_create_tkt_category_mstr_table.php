<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('sqlsrv_kanban')->create('tkt_category_mstr', function (Blueprint $table) {
            $table->id();
            $table->string('tktc_code', 50)->unique();
            $table->string('tktc_name', 100);
            $table->string('tktc_desc', 500)->nullable();
            $table->boolean('tktc_is_active')->default(true);
            $table->unsignedBigInteger('tktq_id')->nullable();
            $table->string('tktc_default_assignee', 100)->nullable();
            $table->unsignedBigInteger('tktc_web_amsm_id')->nullable();
            $table->unsignedBigInteger('tktc_phone_amsm_id')->nullable();
            $table->unsignedBigInteger('tktc_kbp_id')->nullable();
            $table->unsignedBigInteger('tktc_kbs_id')->nullable();
            $table->string('created_by', 100)->nullable();
            $table->string('updated_by', 100)->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index('tktc_is_active');
            $table->index('tktc_default_assignee');
            $table->foreign('tktq_id')->references('id')->on('tkt_queue_mstr');
            $table->foreign('tktc_kbp_id')->references('id')->on('kb_project_mstr');
            $table->foreign('tktc_kbs_id')->references('id')->on('kb_stage_mstr');
        });
    }

    public function down(): void
    {
        Schema::connection('sqlsrv_kanban')->dropIfExists('tkt_category_mstr');
    }
};
